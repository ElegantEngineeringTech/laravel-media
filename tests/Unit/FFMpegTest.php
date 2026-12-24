<?php

declare(strict_types=1);

use Elegantly\Media\FFMpeg\FFMpeg;
use Elegantly\Media\FFMpeg\ValueObjects\Stream;
use Elegantly\Media\FFMpeg\Video;
use Elegantly\Media\Helpers\VideoRendition;
use Elegantly\Media\Helpers\VideoRenditionCollection;
use Elegantly\Media\TemporaryDirectory;

it('detects audio and video stream in a mp4.', function () {

    $file = $this->getTestFile('videos/horizontal.mp4');

    $hasVideo = FFMpeg::make()->hasVideo($file);
    $hasAudio = FFMpeg::make()->hasAudio($file);
    $hasArtwork = FFMpeg::make()->hasArtwork($file);

    expect($hasVideo)->toBe(true);
    expect($hasAudio)->toBe(true);
    expect($hasArtwork)->toBe(false);

});

it('detects audio and video stream in a webm.', function () {

    $file = $this->getTestFile('videos/horizontal.webm');

    $hasVideo = FFMpeg::make()->hasVideo($file);
    $hasAudio = FFMpeg::make()->hasAudio($file);
    $hasArtwork = FFMpeg::make()->hasArtwork($file);

    expect($hasVideo)->toBe(true);
    expect($hasAudio)->toBe(true);
    expect($hasArtwork)->toBe(false);

});

it('detects audio stream in a mp3.', function () {

    $file = $this->getTestFile('audios/bipbip.mp3');

    $hasVideo = FFMpeg::make()->hasVideo($file);
    $hasAudio = FFMpeg::make()->hasAudio($file);
    $hasArtwork = FFMpeg::make()->hasArtwork($file);

    expect($hasVideo)->toBe(false);
    expect($hasAudio)->toBe(true);
    expect($hasArtwork)->toBe(false);

});

it('detects artwork stream in an mp3.', function () {

    $file = $this->getTestFile('audios/artwork.mp3');

    $hasVideo = FFMpeg::make()->hasVideo($file);
    $hasAudio = FFMpeg::make()->hasAudio($file);
    $hasArtwork = FFMpeg::make()->hasArtwork($file);

    expect($hasVideo)->toBe(false);
    expect($hasAudio)->toBe(true);
    expect($hasArtwork)->toBe(true);

});

it('generates m3u8 hls renditions supported by the source resolution', function () {
    $file = $this->getTestFile('videos/horizontal.mp4');

    $temporaryDirectory = (new TemporaryDirectory)
        ->location(storage_path('media-tmp'))
        ->deleteWhenDestroyed()
        ->create();

    $filesystem = $temporaryDirectory->toFilesystem();

    $output = $temporaryDirectory->path();
    $playlist = 'master.m3u8';

    Video::make()->hls($file, $output, $playlist);

    $filesystem->assertExists($playlist);

    foreach (['720p', '480p', '360p', '240p'] as $rendition) {
        $filesystem->assertExists("{$rendition}_playlist.m3u8");
        $filesystem->assertExists("{$rendition}_init.mp4");
        $filesystem->assertExists("{$rendition}_segment_00000.m4s");
    }

    $filesystem->assertMissing('1080p_playlist.m3u8');
    $filesystem->assertMissing('1440p_playlist.m3u8');
    $filesystem->assertMissing('2160p_playlist.m3u8');

});

it('generates m3u8 hls renditions for a portrait video', function () {
    $file = $this->getTestFile('videos/portrait-rotated.mp4');

    $temporaryDirectory = (new TemporaryDirectory)
        ->location(storage_path('media-tmp'))
        ->deleteWhenDestroyed()
        ->create();

    $filesystem = $temporaryDirectory->toFilesystem();

    $output = $temporaryDirectory->path();
    $playlist = 'master.m3u8';

    Video::make()->hls($file, $output, $playlist);

    $filesystem->assertMissing('1440p_playlist.m3u8');
    $filesystem->assertMissing('2160p_playlist.m3u8');

    $filesystem->assertExists('1080p_playlist.m3u8');
    $filesystem->assertExists('720p_playlist.m3u8');
    $filesystem->assertExists('240p_playlist.m3u8');

    expect(
        Video::make()
            ->dimension($filesystem->path('1080p_playlist.m3u8'))
            ->toArray()
    )->toBe([
        'width' => 1080,
        'height' => 1920,
    ]);

    expect(
        Video::make()
            ->dimension($filesystem->path('720p_playlist.m3u8'))
            ->toArray()
    )->toBe([
        'width' => 720,
        'height' => 1280,
    ]);

});

it('muxes the audio into every rendition at the rendition audio bitrate', function () {
    $file = $this->getTestFile('videos/horizontal.mp4');

    $temporaryDirectory = (new TemporaryDirectory)
        ->location(storage_path('media-tmp'))
        ->deleteWhenDestroyed()
        ->create();

    $filesystem = $temporaryDirectory->toFilesystem();

    $output = $temporaryDirectory->path();
    $playlist = 'master.m3u8';

    $renditions = new VideoRenditionCollection([
        new VideoRendition(['size' => 720, 'maxrate' => '2996k', 'bufsize' => '4200k', 'audioBitrate' => '64k']),
        new VideoRendition(['size' => 480, 'maxrate' => '1498k', 'bufsize' => '2100k', 'audioBitrate' => '64k']),
        new VideoRendition(['size' => 240, 'maxrate' => '642k', 'bufsize' => '900k', 'audioBitrate' => '48k']),
    ]);

    Video::make()->hls($file, $output, $playlist, renditions: $renditions);

    $audioBitrate = fn (string $rendition) => Video::make()
        ->metadata($filesystem->path("{$rendition}_playlist.m3u8"))
        ->streams()
        ->defaultAudio()
        ?->bitrate()
        ?->value;

    expect($audioBitrate('720p'))->toEqualWithDelta(64_000, 6_400);
    expect($audioBitrate('480p'))->toEqualWithDelta(64_000, 6_400);
    expect($audioBitrate('240p'))->toEqualWithDelta(48_000, 4_800);

});

it('replaces only the invalid color tags of a video', function (string $file, array $colors) {
    $temporaryDirectory = (new TemporaryDirectory)
        ->location(storage_path('media-tmp'))
        ->deleteWhenDestroyed()
        ->create();

    $output = $temporaryDirectory->path('output.webm');

    Video::make()->webm($this->getTestFile("videos/{$file}"), $output, cpuUsed: 8);

    $stream = Video::make()->videoStream($output);

    expect([
        $stream->colorSpace(),
        $stream->colorTransfer(),
        $stream->colorPrimaries(),
    ])->toBe($colors);

})->with([
    'reserved transfer and primaries' => ['invalid-colors.mp4', ['bt709', 'bt709', 'bt709']],
    'reserved matrix' => ['invalid-matrix.mp4', ['bt709', 'bt709', 'bt709']],
    'gbr matrix on a YCbCr video' => ['invalid-gbr-matrix.mp4', ['bt709', null, null]],
    'reserved primaries on an HDR video' => ['invalid-hdr-primaries.mp4', ['bt709', 'bt709', 'bt709']],
    'valid tags in the bitstream' => ['invalid-colors-bt601-bitstream.mp4', ['smpte170m', 'smpte170m', 'smpte170m']],
]);

it('converts a video with invalid color tags to every output', function (string $method, string $output, array $options = []) {
    $temporaryDirectory = (new TemporaryDirectory)
        ->location(storage_path('media-tmp'))
        ->deleteWhenDestroyed()
        ->create();

    $path = $temporaryDirectory->path($output);

    $result = Video::make()->{$method}($this->getTestFile('videos/invalid-colors.mp4'), $path, ...$options);

    expect($result)->not->toBeFalse();
    expect(file_exists($path))->toBeTrue();

})->with([
    ['frame', 'frame.jpg'],
    ['thumbnail', 'thumbnail.jpg'],
    ['spritesheet', 'sprites.vtt'],
    // Resized, as ffmpeg accepts the invalid tags otherwise
    ['mp4', 'video.mp4', ['width' => 320]],
    ['webm', 'video.webm'],
    ['av1', 'av1.mp4'],
    ['hls', 'hls'],
]);

it('keeps the gbr matrix of RGB videos', function () {
    $stream = new Stream(['pix_fmt' => 'gbrp', 'color_space' => 'gbr']);

    expect($stream->invalidColorTags())->toBe([]);
    expect($stream->colorSpace())->toBe('gbr');
});
