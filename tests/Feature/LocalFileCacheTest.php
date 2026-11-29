<?php

declare(strict_types=1);

use Elegantly\Media\Database\Factories\MediaFactory;
use Elegantly\Media\Facades\LocalFileCache;
use Elegantly\Media\Models\Media;
use Elegantly\Media\Tests\Models\TestConversions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('caches a local copy of a stored file until the scope closes', function () {
    /** @var Media $media */
    $media = MediaFactory::new()->make();

    Storage::fake('media');

    $copy = LocalFileCache::scope(function () use ($media) {
        $media->storeFile(
            file: UploadedFile::fake()->image('foo.jpg', width: 16, height: 9),
            disk: 'media'
        );

        $copy = LocalFileCache::get($media);

        expect($copy)->toBeFile();
        expect(filesize($copy))->toBe($media->size);

        return $copy;
    });

    expect($copy)->not->toBeFile();
    expect(LocalFileCache::get($media))->toBeNull();
});

it('does not cache a file stored outside of a scope', function () {
    /** @var Media $media */
    $media = MediaFactory::new()->make();

    Storage::fake('media');

    $media->storeFile(
        file: UploadedFile::fake()->image('foo.jpg', width: 16, height: 9),
        disk: 'media'
    );

    expect(LocalFileCache::get($media))->toBeNull();
});

it('copies a file from its local copy instead of its disk', function () {
    /** @var Media $media */
    $media = MediaFactory::new()->make();

    Storage::fake('media');
    Storage::fake('media-copy');

    LocalFileCache::scope(function () use ($media) {
        $media->storeFile(
            file: UploadedFile::fake()->image('foo.jpg', width: 16, height: 9),
            disk: 'media'
        );

        Storage::disk('media')->delete($media->path);

        $copy = $media->copyFileTo(
            disk: 'media-copy',
            path: $media->path
        );

        expect($copy)->toBe($media->path);

        Storage::disk('media-copy')->assertExists($copy);
    });
});

it('falls back to the disk when the local copy is missing', function () {
    /** @var Media $media */
    $media = MediaFactory::new()->make();

    Storage::fake('media');
    Storage::fake('media-copy');

    LocalFileCache::scope(function () use ($media) {
        $media->storeFile(
            file: UploadedFile::fake()->image('foo.jpg', width: 16, height: 9),
            disk: 'media'
        );

        unlink(LocalFileCache::get($media));

        expect(LocalFileCache::get($media))->toBeNull();

        $copy = $media->copyFileTo(
            disk: 'media-copy',
            path: $media->path
        );

        expect($copy)->toBe($media->path);

        Storage::disk('media-copy')->assertExists($copy);
    });
});

it('executes immediate conversions without reading from the disk', function () {
    $disk = Mockery::mock(Storage::fake('media'));

    Storage::set('media', $disk);

    $model = new TestConversions;
    $model->save();

    $media = $model->addMedia(
        file: $this->getTestFile('images/1.jpg'),
        collectionName: 'immediate-nested-immediate',
        disk: 'media'
    );

    expect($media->conversions->pluck('conversion_name')->all())->toBe(['small', 'small.smaller']);

    $disk->shouldNotHaveReceived('readStream');
});
