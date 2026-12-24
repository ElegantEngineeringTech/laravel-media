<?php

declare(strict_types=1);

namespace Elegantly\Media\FFMpeg;

use Elegantly\Media\Enums\VideoIssue;
use Elegantly\Media\FFMpeg\Exceptions\FFMpegException;
use Elegantly\Media\FFMpeg\Exceptions\VideoStreamNotFoundException;
use Elegantly\Media\FFMpeg\ValueObjects\Stream;
use Elegantly\Media\Helpers\Bitrate;
use Elegantly\Media\Helpers\Dimension;
use Elegantly\Media\Helpers\Hls;
use Elegantly\Media\Helpers\HlsVariant;
use Elegantly\Media\Helpers\Spritesheet;
use Elegantly\Media\Helpers\VideoRenditionCollection;
use Elegantly\Media\MediaServiceProvider;
use Elegantly\Media\TemporaryDirectory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

class Video extends FFMpeg
{
    /**
     * The default video stream, ignoring embedded cover art.
     */
    public function videoStream(string $input): Stream
    {
        $stream = $this->metadata($input)->streams()->defaultVideo();

        if (! $stream) {
            throw VideoStreamNotFoundException::atPath($input);
        }

        return $stream;
    }

    /**
     * Check that the file is a readable video, from its ffprobe metadata only.
     *
     * Notes:
     * - Frames are not decoded, so corrupted data past the header is not detected.
     * - Throws when the check itself fails (missing file, misconfigured binary, timeout),
     *   so that a server problem is never reported as an issue with the file.
     *
     * @return null|VideoIssue null when no issue is found
     */
    public function issue(string $input): ?VideoIssue
    {
        try {
            $metadata = $this->metadata($input);
        } catch (FFMpegException $exception) {
            if ($exception->isInvalidData()) {
                return VideoIssue::Unreadable;
            }

            throw $exception;
        }

        if (! $metadata->streams()->hasVideo()) {
            return VideoIssue::NoVideoStream;
        }

        return null;
    }

    public function dimension(string $input, bool $rotate = true): Dimension
    {
        return $this->videoStream($input)->dimension($rotate);
    }

    public function rotation(string $input): int
    {
        return $this->videoStream($input)->rotation();
    }

    public function isHdr(string $input): bool
    {
        return $this->videoStream($input)->isHdr();
    }

    /**
     * @param  int|float|string  $timecode  in seconds (SS.xxx) or formatted (HH:MM:SS.xx)
     * @param  bool  $upscale  Whether the frame can be larger than the source.
     * @param  string[]  $filters  Additional ffmpeg filters
     * @param  bool  $stripMetadata  Remove the source metadata (e.g. location, device, dates) from the output.
     */
    public function frame(
        string $input,
        string $output,
        int|float|string $timecode = '00:00:00',
        ?int $width = null,
        ?int $height = null,
        bool $upscale = true,
        array $filters = [],
        bool $stripMetadata = true,
    ): string {

        $video = $this->videoStream($input);

        $filters = implode(',', [
            ...$filters,
            $this->sdrFilter($video),
            $this->scaleFilter($width, $height, $upscale),
            // Hand RGB to the image encoder, so JPEG and WebP get the BT.601 YCbCr their decoders always assume.
            // YCbCr frames would be written with the source matrix (e.g. BT.709), shifting colors,
            // and RGB frames still tagged with it would be converted back with it.
            'format=rgb24',
            'setparams=colorspace=gbr',
        ]);

        return $this->ffmpeg([
            '-ss', (string) $timecode,
            ...$this->colorOptions($video),
            '-i', $input,
            '-frames:v', '1',
            '-vf', $filters,
            ...($stripMetadata ? ['-map_metadata', '-1'] : []),
            $output,
        ]);
    }

    /**
     * Extract a representative thumbnail using FFmpeg's thumbnail filter.
     *
     * @param  int  $frames  Number of frames to analyze per batch
     * @param  bool  $upscale  Whether the thumbnail can be larger than the source.
     * @param  string[]  $filters  Additional ffmpeg filters
     * @param  bool  $stripMetadata  Remove the source metadata (e.g. location, device, dates) from the output.
     */
    public function thumbnail(
        string $input,
        string $output,
        int $frames = 90,
        int|float|string $timecode = '00:00:00',
        ?int $width = null,
        ?int $height = null,
        bool $upscale = true,
        array $filters = [],
        bool $stripMetadata = true,
    ): string {
        return $this->frame(
            input: $input,
            output: $output,
            timecode: $timecode,
            width: $width,
            height: $height,
            upscale: $upscale,
            filters: [
                "thumbnail={$frames}",
                ...$filters,
            ],
            stripMetadata: $stripMetadata,
        );
    }

    /**
     * Tile frames taken at a regular interval into sprite sheets, along with a WebVTT file mapping
     * each time range to its frame, as used by video players for timeline previews.
     *
     * Frame n is the one displayed at n × interval seconds: the fps filter keeps the last frame starting at or before
     * each multiple of the interval, and repeats the first frame when the video starts after the audio.
     * Frames are extracted first, so their exact number is known, then tiled row by row into sheets.
     *
     * Like an HLS playlist, the WebVTT file is written at $output and references the sheets by their file name.
     * The sheets are written next to it, named after it with their index (e.g. sprites_0.jpg, sprites_1.jpg for sprites.vtt).
     * The grid shrinks to the frames when they don't fill a single sheet.
     *
     * Every frame has the same even size, as the sheets need equal tiles. Videos changing resolution midway
     * are stretched to it, rather than resetting the filters, which would put the frames out of sync with the timeline.
     *
     * @param  string  $input  The absolute path to the source video file.
     * @param  string  $output  The absolute path of the WebVTT file. Use a .vtt extension.
     * @param  string  $format  The image format of the sheets: jpg, webp or png.
     * @param  int|float|null  $interval  The time between two frames in seconds, e.g. 2 for a frame every 2 seconds.
     *                                    null spreads the frames evenly over the whole video.
     *                                    Never shorter than the time between two frames of the video.
     * @param  int|null  $frames  The maximum number of frames, the interval being widened on long videos to stay under it.
     *                            Defaults to a single sheet (columns × rows) without interval, and to no limit otherwise.
     * @param  int|null  $width  The maximum width of a frame in pixels, keeping the aspect ratio.
     * @param  int|null  $height  The maximum height of a frame in pixels, keeping the aspect ratio.
     * @param  bool  $upscale  Whether the frames can be larger than the source.
     * @param  int  $columns  The number of frames per row.
     * @param  int  $rows  The maximum number of rows of a sheet, the following frames going to a new sheet.
     * @return false|Spritesheet false when no frame can be extracted
     */
    public function spritesheet(
        string $input,
        string $output,
        string $format = 'jpg',
        int|float|null $interval = null,
        ?int $frames = null,
        ?int $width = 160,
        ?int $height = null,
        bool $upscale = true,
        int $columns = 10,
        int $rows = 10,
    ): false|Spritesheet {

        $directory = dirname($output);
        $name = pathinfo($output, PATHINFO_FILENAME);
        $format = mb_strtolower($format);

        $encoder = match ($format) {
            'jpg', 'jpeg' => 'mjpeg',
            'png' => 'png',
            // The default WebP encoder makes a single animated image of all the sheets
            'webp' => 'libwebp',
            default => throw new InvalidArgumentException("Sprite sheets can't be written as {$format} files, use jpg, webp or png."),
        };

        $metadata = $this->metadata($input);

        $video = $metadata->streams()->decodable($this->decodableCodecs())->defaultVideo();

        if (! $video) {
            throw VideoStreamNotFoundException::atPath($input);
        }

        $duration = $this->duration($input) / 1_000;

        if ($interval === null) {
            $frames ??= $columns * $rows;
            $interval = $duration / $frames;
        } elseif ($frames) {
            $interval = max($interval, $duration / $frames);
        }

        // Sampling faster than the video would only repeat its frames
        if ($frameRate = $video->frameRate()) {
            $interval = max($interval, 1 / $frameRate);
        }

        $dimension = $video->dimension()->scale($width, $height, $upscale);

        // Even sizes keep each frame on its own chroma samples in 4:2:0 sheets
        $dimension = new Dimension(
            max(2, $dimension->width - $dimension->width % 2),
            max(2, $dimension->height - $dimension->height % 2),
        );

        return TemporaryDirectory::callback(function ($temporaryDirectory) use (
            $input, $output, $format, $video, $duration, $interval, $frames, $dimension, $columns, $rows, $directory, $name, $encoder
        ) {
            $path = $temporaryDirectory->path();

            $filters = implode(',', [
                'fps='.implode(':', [
                    "fps=1/{$interval}",
                    'round=up',
                    'start_time=0',
                ]),
                $this->sdrFilter($video),
                'scale='.implode(':', [
                    "w={$dimension->width}",
                    "h={$dimension->height}",
                    'reset_sar=1',
                    'flags=lanczos',
                ]),
            ]);

            $this->ffmpeg([
                // Keep the fps filter state when the resolution changes
                '-reinit_filter', '0',
                ...$this->colorOptions($video),
                '-i', $input,
                '-map', "0:{$video->index()}",
                '-vf', $filters,
                '-fps_mode', 'passthrough',
                ...($frames ? ['-frames:v', (string) $frames] : []),
                '-map_metadata', '-1',
                '-start_number', '0',
                "{$path}/%06d.png",
            ]);

            $count = count(File::files($path));

            if ($count === 0) {
                return false;
            }

            $columns = min($columns, $count);
            $rows = min($rows, (int) ceil($count / $columns));

            $this->ffmpeg([
                '-start_number', '0',
                '-i', "{$path}/%06d.png",
                '-vf', "tile={$columns}x{$rows}",
                '-fps_mode', 'passthrough',
                '-c:v', $encoder,
                // One file per sheet
                '-f', 'image2',
                '-start_number', '0',
                "{$directory}/{$name}_%d.{$format}",
            ]);

            $spritesheet = new Spritesheet(
                sheets: array_map(
                    fn ($index) => "{$name}_{$index}.{$format}",
                    range(0, (int) ceil($count / ($columns * $rows)) - 1),
                ),
                frames: $count,
                interval: (float) $interval,
                columns: $columns,
                rows: $rows,
                dimension: $dimension,
            );

            File::put($output, $spritesheet->toVtt($duration ?: null));

            return $spritesheet;
        });
    }

    /**
     * Transcodes a video file to MP4 (H.264/AAC) using FFmpeg.
     * This method optimizes the video for web playback by applying a YUV420p pixel format and the +faststart flag.
     *
     * The video is encoded in capped CRF: x264 targets a constant quality, spending fewer bits on simple scenes,
     * while complex ones are capped to the maxrate and bufsize of the mp4 video rendition closest in size (and to the source bitrate),
     * so the file can be played progressively without buffering.
     *
     * @param  string  $input  The absolute path to the source video file.
     * @param  string  $output  The absolute path where the output MP4 should be saved.
     * @param  int|null  $width  The maximum width in pixels, keeping the aspect ratio.
     * @param  int|null  $height  The maximum height in pixels, keeping the aspect ratio.
     * @param  bool  $upscale  Whether the video can be larger than the source.
     * @param  int|null  $fps  Maximum frame rate, never raising the source frame rate.
     * @param  int|float|null  $duration  Maximum duration in seconds, keeping the start of the video. null keeps the whole video.
     * @param  int|float  $keyframeInterval  Time between keyframes in seconds.
     * @param  int  $crf  The x264 Constant Rate Factor (0–51), the targeted quality.
     *                    Lower is higher quality; 23 is the x264 default and a common choice for the web.
     * @param  string  $preset  The compression speed (e.g., 'ultrafast', 'medium', 'veryslow').
     *                          Slower presets result in better compression/smaller files.
     * @param  bool  $stripMetadata  Remove the source metadata (e.g. location, device, dates) from the output.
     */
    public function mp4(
        string $input,
        string $output,
        ?int $width = null,
        ?int $height = null,
        bool $upscale = true,
        ?int $fps = null,
        int|float|null $duration = null,
        int|float $keyframeInterval = 2,
        int $crf = 23,
        string $preset = 'slow',
        bool $stripMetadata = true,
    ): string {

        $streams = $this->decodableStreams($input);

        $video = $streams->defaultVideo();

        if (! $video) {
            throw VideoStreamNotFoundException::atPath($input);
        }

        $audio = $streams->defaultAudio();

        $dimension = $video->dimension()->scale($width, $height, $upscale);

        $rendition = MediaServiceProvider::getVideoRenditions('mp4')
            ->getClosestBy($dimension)
            ?->setMaxBitrate($video->bitrate())
            ->setMaxAudioBitrate($audio?->bitrate());

        $filters = implode(',', [
            $this->sdrFilter($video),
            $this->fpsFilter($fps),
            $this->scaleFilter($width, $height, $upscale, even: true),
        ]);

        return $this->ffmpeg([
            ...($duration ? ['-t', (string) $duration] : []),
            ...$this->colorOptions($video),
            '-i', $input,
            '-map', "0:{$video->index()}",
            ...($audio ? [
                '-map', "0:{$audio->index()}",
            ] : []),
            '-vf', $filters,
            '-c:v', 'libx264',
            '-crf', (string) $crf,
            '-force_key_frames', "expr:gte(t,n_forced*{$keyframeInterval})",
            ...($rendition ? [
                '-maxrate', $rendition->maxrate->format(),
                '-bufsize', $rendition->bufsize->format(),
                '-b:a', $rendition->audioBitrate->format(),
            ] : [
                '-b:a', '128k',
            ]),
            '-preset', $preset,
            '-c:a', 'aac',
            '-ac', '2', // Stereo
            '-ar', '48000', // Standard rate for video
            '-movflags', '+faststart',
            ...($stripMetadata ? ['-map_metadata', '-1'] : []),
            $output,
        ]);
    }

    /**
     * Transcodes a video file to WebM (VP9/Opus) using FFmpeg.
     *
     * This method uses the libvpx-vp9 encoder in Constrained Quality mode: the crf sets the targeted quality,
     * while the average bitrate is capped to the maxrate of the webm video rendition closest in size (and to the source bitrate).
     * It enables multi-threading and modern audio compression (Opus) for superior web performance.
     *
     * @param  string  $input  The absolute path to the source video file.
     * @param  string  $output  The absolute path for the output .webm file.
     * @param  int|null  $width  The maximum width in pixels, keeping the aspect ratio.
     * @param  int|null  $height  The maximum height in pixels, keeping the aspect ratio.
     * @param  bool  $upscale  Whether the video can be larger than the source.
     * @param  int|null  $fps  Maximum frame rate, never raising the source frame rate.
     * @param  int|float|null  $duration  Maximum duration in seconds, keeping the start of the video. null keeps the whole video.
     * @param  int|float  $keyframeInterval  Time between keyframes in seconds.
     * @param  int  $crf  Constant Rate Factor (0–63).
     *                    Lower is higher quality.
     *                    31–34 is recommended for 1080p;
     *                    15-18 for high-quality archiving.
     * @param  string  $deadline  The quality/speed tradeoff: 'realtime', 'good', or 'best'.
     *                            'good' is the recommended balance.
     * @param  int  $cpuUsed  Encoding efficiency (0–8). Higher values speed up encoding at a slight cost to quality.
     * @param  bool  $stripMetadata  Remove the source metadata (e.g. location, device, dates) from the output.
     */
    public function webm(
        string $input,
        string $output,
        ?int $width = null,
        ?int $height = null,
        bool $upscale = true,
        ?int $fps = null,
        int|float|null $duration = null,
        int|float $keyframeInterval = 2,
        int $crf = 32,
        string $deadline = 'good',
        int $cpuUsed = 3,
        bool $stripMetadata = true,
    ): string {

        $streams = $this->decodableStreams($input);

        $video = $streams->defaultVideo();

        if (! $video) {
            throw VideoStreamNotFoundException::atPath($input);
        }

        $audio = $streams->defaultAudio();

        $dimension = $video->dimension()->scale($width, $height, $upscale);

        $rendition = MediaServiceProvider::getVideoRenditions('webm')
            ->getClosestBy($dimension)
            ?->setMaxBitrate($video->bitrate())
            ->setMaxAudioBitrate($audio?->bitrate());

        $filters = implode(',', [
            $this->sdrFilter($video),
            $this->fpsFilter($fps),
            $this->scaleFilter($width, $height, $upscale),
        ]);

        return $this->ffmpeg([
            ...($duration ? ['-t', (string) $duration] : []),
            ...$this->colorOptions($video),
            '-i', $input,
            '-map', "0:{$video->index()}",
            ...($audio ? [
                '-map', "0:{$audio->index()}",
            ] : []),
            '-vf', $filters,
            '-c:v', 'libvpx-vp9',
            '-crf', (string) $crf,
            ...($rendition ? [
                '-b:v', $rendition->maxrate->format(),
                '-b:a', $rendition->audioBitrate->format(),
            ] : [
                '-b:v', '0',
                '-b:a', '96k',
            ]),
            '-force_key_frames', "expr:gte(t,n_forced*{$keyframeInterval})",
            '-row-mt', '1',
            '-deadline', $deadline,
            '-cpu-used', (string) $cpuUsed,
            '-c:a', 'libopus',
            '-ac', '2', // Stereo
            '-cues_to_front', '1', // Seek index at the start, for faster playback start and seeking
            ...($stripMetadata ? ['-map_metadata', '-1'] : []),
            $output,
        ]);
    }

    /**
     * Transcodes a video file to AV1/Opus using FFmpeg, in an MP4 or WebM container depending on the output extension.
     *
     * The video is encoded with SVT-AV1 in capped CRF: the crf sets the targeted quality,
     * while complex scenes are capped to the maxrate of the av1 video rendition closest in size (and to the source bitrate).
     * The seek index is written at the start of the file, so it can be played progressively.
     *
     * @param  string  $input  The absolute path to the source video file.
     * @param  string  $output  The absolute path for the output .mp4 or .webm file.
     * @param  int|null  $width  The maximum width in pixels, keeping the aspect ratio.
     * @param  int|null  $height  The maximum height in pixels, keeping the aspect ratio.
     * @param  bool  $upscale  Whether the video can be larger than the source.
     * @param  int|null  $fps  Maximum frame rate, never raising the source frame rate.
     * @param  int|float|null  $duration  Maximum duration in seconds, keeping the start of the video. null keeps the whole video.
     * @param  int|float  $keyframeInterval  Time between keyframes in seconds.
     * @param  int  $crf  The SVT-AV1 Constant Rate Factor (0–63), the targeted quality.
     *                    Lower is higher quality; 35 is the SVT-AV1 default.
     * @param  int  $preset  The compression speed (0–13).
     *                       Lower presets result in better compression/smaller files but are much slower.
     *                       6 is a good balance for video on demand, 8 and above for faster encodes.
     * @param  bool  $stripMetadata  Remove the source metadata (e.g. location, device, dates) from the output.
     */
    public function av1(
        string $input,
        string $output,
        ?int $width = null,
        ?int $height = null,
        bool $upscale = true,
        ?int $fps = null,
        int|float|null $duration = null,
        int|float $keyframeInterval = 2,
        int $crf = 35,
        int $preset = 6,
        bool $stripMetadata = true,
    ): string {

        $streams = $this->decodableStreams($input);

        $video = $streams->defaultVideo();

        if (! $video) {
            throw VideoStreamNotFoundException::atPath($input);
        }

        $audio = $streams->defaultAudio();

        $dimension = $video->dimension()->scale($width, $height, $upscale);

        $rendition = MediaServiceProvider::getVideoRenditions('av1')
            ->getClosestBy($dimension)
            ?->setMaxBitrate($video->bitrate())
            ->setMaxAudioBitrate($audio?->bitrate());

        $filters = implode(',', [
            $this->sdrFilter($video),
            $this->fpsFilter($fps),
            $this->scaleFilter($width, $height, $upscale),
        ]);

        $extension = mb_strtolower(pathinfo($output, PATHINFO_EXTENSION));

        $isWebm = $extension === 'webm';

        return $this->ffmpeg([
            ...($duration ? ['-t', (string) $duration] : []),
            ...$this->colorOptions($video),
            '-i', $input,
            '-map', "0:{$video->index()}",
            ...($audio ? [
                '-map', "0:{$audio->index()}",
            ] : []),
            '-vf', $filters,
            '-c:v', 'libsvtav1',
            '-crf', (string) $crf,
            '-preset', (string) $preset,
            '-force_key_frames', "expr:gte(t,n_forced*{$keyframeInterval})",
            ...($rendition ? [
                '-maxrate', $rendition->maxrate->format(),
                '-bufsize', $rendition->bufsize->format(),
                '-b:a', $rendition->audioBitrate->format(),
            ] : [
                '-b:a', '96k',
            ]),
            '-c:a', 'libopus',
            '-ac', '2', // Stereo
            // Seek index at the start, for faster playback start and seeking
            ...($isWebm ? [
                '-cues_to_front', '1',
            ] : [
                '-movflags', '+faststart',
            ]),
            ...($stripMetadata ? ['-map_metadata', '-1'] : []),
            $output,
        ]);
    }

    /**
     * Generate a production-ready HLS VOD playlist with adaptive m3u8 variants.
     *
     * The output directory will contain a master playlist and one media playlist per generated resolution.
     * ffmpeg writes the media playlists and their segments, while the master playlist is written from the returned Hls:
     * ffmpeg leaves out the FRAME-RATE Apple devices require, and can't measure the bandwidth of sources shorter than ~0.5s.
     * When the source has audio, it is muxed into every rendition at the rendition audio bitrate,
     * so the bandwidth measured for each variant includes it.
     *
     * Each rendition describes a 16:9 bounding box (e.g. 1080p is 1920x1080, or 1080x1920 for portrait sources).
     * The video is scaled to fit inside the box while keeping its aspect ratio, and a rendition is only generated
     * when the source fills at least one side of the box, so the video is never upscaled.
     * Sources smaller than every rendition (e.g. 320x180) get the smallest one, at their own size.
     *
     * Renditions are encoded in capped CRF: x264 targets a constant quality, spending fewer bits on simple scenes,
     * while the rendition maxrate and bufsize cap the bitrate of complex ones so each rendition stays within its bandwidth.
     *
     * @param  string  $input  The absolute path to the source video file.
     * @param  string  $output  The directory where HLS playlists and segments should be written.
     * @param  string  $playlist  The master playlist filename.
     * @param  int|null  $fps  Maximum frame rate of every rendition, never raising the source frame rate.
     *                         Renditions share the same frame rate so their keyframes, and segments, stay aligned.
     * @param  int|float|null  $duration  Maximum duration in seconds, keeping the start of the video. null keeps the whole video.
     * @param  int  $segmentLength  HLS segment length in seconds.
     * @param  int  $crf  The x264 Constant Rate Factor (0–51), the quality targeted by every rendition.
     *                    Lower is higher quality; 23 is the x264 default and a common choice for streaming.
     *                    The rendition maxrate still caps the bitrate.
     * @param  string  $preset  The x264 compression speed preset.
     * @param  VideoRenditionCollection|null  $renditions  The renditions to generate, among those the source supports.
     *                                                     Their maxrate and audio bitrate are capped to the source bitrates.
     * @param  int  $startingRendition  Size of the rendition listed first in the master playlist (e.g. 720 for 720p).
     *                                  Apple players start playback on it, so a mid-quality one gives a fast startup.
     * @param  int|float  $keyframeInterval  Maximum time between keyframes in seconds (Apple recommends 2).
     *                                       Shorter intervals make seeking faster at a small bitrate cost.
     *                                       Keyframes always land on segment boundaries.
     * @param  bool  $stripMetadata  Remove the source metadata (e.g. location, device, dates) from the output.
     * @return false|Hls The variants written, or false when no rendition is given or no segment could be written.
     */
    public function hls(
        string $input,
        string $output,
        string $playlist = 'master.m3u8',
        ?int $fps = null,
        int|float|null $duration = null,
        int $segmentLength = 6,
        int $crf = 23,
        string $preset = 'slow',
        ?VideoRenditionCollection $renditions = null,
        int $startingRendition = 720,
        int|float $keyframeInterval = 2,
        bool $stripMetadata = true,
    ): false|Hls {
        $output = mb_rtrim(mb_rtrim($output), DIRECTORY_SEPARATOR);
        $renditions ??= MediaServiceProvider::getVideoHlsRenditions();

        $streams = $this->decodableStreams($input);

        $videoStream = $streams->defaultVideo();

        if (! $videoStream) {
            throw VideoStreamNotFoundException::atPath($input);
        }

        $sourceDimension = $videoStream->dimension(rotate: true);

        if ($renditions->isEmpty()) {
            return false;
        }

        // Sources smaller than every rendition get the smallest one, scaled down to their own size
        $renditions = $renditions->supportedBy($sourceDimension)->whenEmpty(
            fn () => $renditions->sortBy('size')->take(1)->values()
        );

        $audioStream = $streams->defaultAudio();

        $renditions = $renditions
            ->setMaxBitrate($videoStream->bitrate())
            ->setMaxAudioBitrate($audioStream?->bitrate());

        // Apple players start playback on the first variant of the master playlist.
        $startingRenditionKey = $renditions->getClosestToKey($startingRendition) ?? 0;

        // Keyframes at most every $keyframeInterval seconds for faster seeking,
        // always landing on segment boundaries so renditions stay aligned.
        $keyframesPerSegment = (int) ceil($segmentLength / $keyframeInterval);

        $arguments = [
            '-c:v', 'libx264',
            '-preset', $preset,
            '-crf', (string) $crf,
            '-sc_threshold', '0',
            '-force_key_frames', "expr:gte(t,n_forced*{$segmentLength}/{$keyframesPerSegment})",
            '-forced-idr', '1',
            // Prevent x264 from inserting its own keyframes (every 250 frames by default)
            '-x264-params', 'keyint=infinite',
        ];

        if ($audioStream) {
            array_push(
                $arguments,
                '-c:a', 'aac',
                '-ac', '2', // Stereo
                '-ar', '48000', // Standard rate for video
            );
        } else {
            array_push(
                $arguments,
                '-an'
            );
        }

        $splitLabels = [];
        $filters = [];
        $variantStreamMap = [];

        // Options apply to the whole output, only the order of the -map options defines the output stream indexes.
        foreach ($renditions as $index => $rendition) {

            $renditionDimension = $rendition->dimension(
                portrait: $sourceDimension->isPortrait()
            );

            // Supported renditions never upscale, this only clamps the fallback rendition to the source size
            $scaleFilter = $this->scaleFilter(
                width: $renditionDimension->width,
                height: $renditionDimension->height,
                upscale: false,
                even: true
            );

            $splitLabels[] = "[v{$index}]";
            $filters[] = "[v{$index}]{$scaleFilter}[v{$index}out]";

            array_push(
                $arguments,
                '-map', "[v{$index}out]",
                "-maxrate:v:{$index}", $rendition->maxrate->format(),
                "-bufsize:v:{$index}", $rendition->bufsize->format(),
            );

            // Each rendition gets its own copy of the audio, so the bandwidth measured from its segments includes it.
            if ($audioStream) {
                array_push(
                    $arguments,
                    '-map', "0:{$audioStream->index()}",
                    "-b:a:{$index}", $rendition->audioBitrate->format(),
                );
            }

            $variantStreamMap[$index] = implode(',', array_filter([
                "v:{$index}",
                $audioStream ? "a:{$index}" : null,
                "name:{$rendition->size}p",
            ]));

        }

        // The source is converted to SDR and to the frame rate once, before being split into renditions.
        // Every rendition then has the same frames, so the forced keyframes, and segments, are aligned.
        $filterComplex = "[0:{$videoStream->index()}]".implode(';', [
            implode(',', [
                $this->sdrFilter($videoStream),
                $this->fpsFilter($fps),
                'split='.count($splitLabels).implode('', $splitLabels),
            ]),
            ...$filters,
        ]);

        File::ensureDirectoryExists($output);

        $this->ffmpeg([
            ...($duration ? ['-t', (string) $duration] : []),
            ...$this->colorOptions($videoStream),
            '-i', $input,
            '-filter_complex', $filterComplex,
            ...$arguments,
            '-f', 'hls',
            '-hls_time', (string) $segmentLength,
            '-hls_playlist_type', 'vod',
            '-hls_flags', 'independent_segments',
            '-hls_segment_type', 'fmp4',
            // Written next to the media playlists.
            // ffmpeg only expands %v in the init filename when there are several variants.
            '-hls_fmp4_init_filename', $renditions->count() > 1 ? '%v_init.mp4' : "{$renditions->sole()->size}p_init.mp4",
            '-start_number', '0',
            '-var_stream_map', implode(' ', $variantStreamMap),
            ...($stripMetadata ? [
                '-map_metadata', '-1',
            ] : []),
            '-hls_segment_filename', "{$output}/%v_segment_%05d.m4s",
            "{$output}/%v_playlist.m3u8",
        ]);

        $variants = array_map(
            fn ($rendition) => $this->hlsVariant(
                directory: $output,
                name: "{$rendition->size}p"
            ),
            $renditions->all()
        );

        foreach ($variants as $variant) {
            if (! $variant->segments) {
                return false;
            }
        }

        $hls = new Hls([
            $variants[$startingRenditionKey],
            ...Arr::except($variants, $startingRenditionKey),
        ]);

        File::put("{$output}/{$playlist}", $hls->toM3u8());

        return $hls;
    }

    /**
     * Describe a variant from the media playlist, initialization segment and segments written by the hls muxer.
     */
    protected function hlsVariant(string $directory, string $name): HlsVariant
    {
        $playlist = "{$name}_playlist.m3u8";
        $init = "{$name}_init.mp4";

        $content = File::get("{$directory}/{$playlist}");

        preg_match('/^#EXT-X-TARGETDURATION:(?<seconds>\d+)/m', $content, $targetDuration);

        // Each segment is listed right after its duration
        preg_match_all('/^#EXTINF:(?<duration>[\d.]+),.*\R(?<file>.+)$/m', $content, $segments, PREG_SET_ORDER);

        $streams = $this->metadata("{$directory}/{$playlist}", ['-show_data'])->streams();

        $video = $streams->defaultVideo();

        if (! $video) {
            throw VideoStreamNotFoundException::atPath("{$directory}/{$playlist}");
        }

        return new HlsVariant(
            name: $name,
            playlist: $playlist,
            init: $init,
            segments: array_map(fn ($segment) => [
                'file' => $segment['file'],
                'duration' => (float) $segment['duration'],
                'size' => File::size("{$directory}/{$segment['file']}"),
            ], $segments),
            targetDuration: (int) ($targetDuration['seconds'] ?? 0),
            dimension: $video->dimension(),
            frameRate: $video->frameRate(),
            codecs: array_values(array_filter([
                $video->codecString(),
                $streams->defaultAudio()?->codecString(),
            ])),
        );
    }

    /**
     * Input options replacing the invalid color tags of a video stream with BT.709, to place before its -i option.
     *
     * Some files are tagged with reserved values (e.g. "yuv420p(tv, gbr/reserved/reserved)"), which make ffmpeg fail:
     * scale rejects reserved primaries and transfers ("Unsupported input"), and the filter graph can't even be created
     * with a reserved matrix ("Invalid color space"), so filters are too late to fix it.
     *
     * These are options of the decoder, which only uses them as defaults: valid tags written in the bitstream
     * still take precedence over the invalid ones of the container.
     *
     * @return string[]
     */
    protected function colorOptions(Stream $stream): array
    {
        $options = [
            'color_space' => '-colorspace',
            'color_transfer' => '-color_trc',
            'color_primaries' => '-color_primaries',
        ];

        return Arr::flatten(array_map(
            fn (string $tag) => [$options[$tag], 'bt709'],
            $stream->invalidColorTags(),
        ));
    }

    /**
     * Filters converting a video stream to 8-bit SDR BT.709 (yuv420p), the format every browser and device can decode.
     *
     * HDR (PQ or HLG) and wide gamut (BT.2020) videos go through zscale, which reads the source transfer,
     * primaries and matrix from the frame metadata, converts them to BT.709 primaries in linear light,
     * then encodes them back to BT.709.
     *
     * HLG is scene-referred: its signal encodes the light of the scene, the display deciding how bright its peak is.
     * It is rendered as on an SDR display, its peak becoming SDR white, see hlgFilters().
     *
     * PQ is display-referred: its signal encodes absolute luminance, linearized with 1.0 = 100 nits, the SDR reference
     * white expected by tonemap. HDR highlights are then compressed with the Möbius curve, which keeps SDR-range
     * content almost unchanged. Its peak is read from the frame metadata (content light level or mastering display),
     * defaulting to 1000 nits, the usual HDR10 mastering peak.
     *
     * zscale cannot convert from an unspecified matrix, primaries or transfer ("no path between colorspaces"),
     * and it reads them from the decoded frames, not from the stream. Both can differ: when they are only declared
     * by the container (e.g. the "colr" atom of Samsung HLG recordings), ffprobe reports them on the stream
     * while the decoder leaves the frames untagged. The frames are thus always tagged beforehand with the ones
     * of the stream, the ones missing from it (e.g. "yuv420p(tv, unknown/bt2020/arib-std-b67)") defaulting to
     * BT.2020 primaries (required by BT.2100 for HDR), the BT.709 transfer (also used by BT.2020 SDR)
     * and the matrix derived from the primaries (BT.2020 non-constant luminance or BT.709).
     *
     * The 8-bit conversion is dithered, as rounding 10-bit or float values leaves visible bands in smooth gradients (e.g. skies).
     *
     * The HDR metadata of the frames (mastering display, content light level, HDR10+, Dolby Vision, ambient viewing environment)
     * describes the source signal: it is removed, as encoders would otherwise write it to the SDR output.
     *
     * Other SDR videos are only converted to 8-bit 4:2:0, keeping their colors untouched.
     */
    protected function sdrFilter(Stream $stream): string
    {
        if (
            ! $stream->isHdr() &&
            ! $stream->isWideGamut()
        ) {
            return 'format=yuv420p';
        }

        $colorTransfer = $stream->colorTransfer();

        return implode(',', array_filter([
            implode(':', [
                'setparams=colorspace='.($stream->colorSpace() ?? 'chroma-derived-nc'),
                'color_primaries='.($stream->colorPrimaries() ?? 'bt2020'),
                'color_trc='.($colorTransfer ?? 'bt709'),
            ]),
            ...($colorTransfer === 'arib-std-b67' ? $this->hlgFilters() : [
                implode(':', [
                    'zscale=transfer=linear',
                    'npl=100',
                ]),
                'format=gbrpf32le',
                'zscale=primaries=bt709',
                $stream->isHdr() ? implode(':', ['tonemap=tonemap=mobius', 'desat=0']) : null,
            ]),
            implode(':', [
                'zscale=primaries=bt709',
                'transfer=bt709',
                'matrix=bt709',
                'range=tv',
                'dither=error_diffusion',
            ]),
            'format=yuv420p',
            // Removed last, tonemap reading its peak from it
            ...array_map(fn (string $type) => implode(':', ['sidedata=mode=delete', "type={$type}"]), [
                'MASTERING_DISPLAY_METADATA',
                'CONTENT_LIGHT_LEVEL',
                'DYNAMIC_HDR_PLUS',
                'DYNAMIC_HDR_VIVID',
                'DOVI_RPU_BUFFER',
                'DOVI_METADATA',
                'AMBIENT_VIEWING_ENVIRONMENT',
            ]),
        ]));
    }

    /**
     * Filters rendering HLG as on an SDR display, the way Apple devices show iPhone HDR videos on SDR screens.
     *
     * HLG peaks at 1000 nits on its reference display. Treating it as absolute luminance and mapping 100 or 203 nits
     * (the BT.2408 HDR reference white) to SDR white leaves no room for the upper part of the signal, where most
     * of a well-exposed phone video sits: it gets compressed against white and the video looks too bright and washed out.
     *
     * Instead, each display maps the HLG peak to its own peak (BT.2100), with a system gamma decreasing with the display
     * brightness, from 1.2 at 1000 nits to about 1.0 for dim displays. The light of the scene, decoded by
     * the HLG inverse OETF, is shown as is: its peak becomes SDR white and it goes through the BT.1886 EOTF (2.4 gamma).
     * This matches the SDR rendering of iPhone videos by AVFoundation.
     *
     * zscale only decodes HLG for its 1000 nits reference display (system gamma 1.2), so the inverse OETF is applied
     * by lutrgb on 16-bit RGB. The scene light is stored with the 2.4 gamma, keeping precision in the shadows,
     * so the values are BT.709 encoded and zscale only has to convert their primaries.
     *
     * @return string[]
     */
    protected function hlgFilters(): array
    {
        // BT.2100 HLG inverse OETF, the signal and scene light being normalized to [0, 1]
        $signal = 'val/maxval';
        $sceneLight = "if(lte({$signal}\\,0.5)\\,pow({$signal}\\,2)/3\\,(exp(({$signal}-0.55991073)/0.17883277)+0.28466892)/12)";
        $expression = "maxval*pow({$sceneLight}\\,1/2.4)";

        return [
            'zscale',
            'format=gbrp16le',
            implode(':', [
                "lutrgb=r={$expression}",
                "g={$expression}",
                "b={$expression}",
            ]),
            'setparams=color_trc=bt709',
        ];
    }

    /**
     * Fit the video inside the given width and/or height, keeping its aspect ratio.
     *
     * The output always has square pixels: anamorphic videos (e.g. 720x480 DVDs displayed at 16:9) are scaled
     * to their display size, widening them rather than losing resolution (720x480 becomes 853x480),
     * so players and HLS RESOLUTION attributes see the real size.
     * Without a width nor a height, the video is only scaled when its pixels are not square.
     *
     * @param  bool  $upscale  Whether the video can be larger than the source display size.
     * @param  bool  $even  Round the dimensions to even numbers, as required by libx264 for 4:2:0 video (e.g. for odd sized GIFs).
     */
    protected function scaleFilter(
        ?int $width = null,
        ?int $height = null,
        bool $upscale = true,
        bool $even = false,
    ): string {
        // The display size, see Stream::dimension()
        $displayWidth = 'max(iw*sar\,iw)';
        $displayHeight = 'max(ih/sar\,ih)';

        // Without upscaling, the box is clamped to the display size
        $boxWidth = $width && ! $upscale ? "min({$width}\\,{$displayWidth})" : $width;
        $boxHeight = $height && ! $upscale ? "min({$height}\\,{$displayHeight})" : $height;

        return 'scale='.implode(':', [
            'w='.($boxWidth ?? ($height ? -1 : $displayWidth)),
            'h='.($boxHeight ?? ($width ? -1 : $displayHeight)),
            'force_original_aspect_ratio=decrease',
            'force_divisible_by='.($even ? 2 : 1),
            'reset_sar=1',
            'flags=lanczos',
        ]);
    }

    /**
     * Cap the frame rate without judder, never raising the source frame rate.
     *
     * Dropping frames evenly requires an integer fraction of the source rate (e.g. 50 → 25, 59.94 → 29.97, 120 → 30),
     * while capping 50fps to exactly 30fps keeps 3 frames out of 5 and makes motion stutter.
     * The largest fraction under the cap is used, unless it falls below 75% of the cap (e.g. 30 → 15 for a 24fps cap),
     * in which case the cap itself is used.
     */
    protected function fpsFilter(?int $fps): string
    {
        if (! $fps) {
            return 'null';
        }

        $fraction = "source_fps/ceil(source_fps/{$fps})";

        return "fps=fps=min(source_fps\,if(gte({$fraction}\,{$fps}*0.75)\,{$fraction}\,{$fps}))";
    }
}
