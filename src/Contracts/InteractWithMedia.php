<?php

declare(strict_types=1);

namespace Elegantly\Media\Contracts;

use Elegantly\Media\Enums\MediaConversionState;
use Elegantly\Media\MediaCollection;
use Elegantly\Media\Models\Media;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;

/**
 * @mixin Model
 *
 * @template TMedia of Media
 *
 * @property Collection<int, TMedia> $media
 */
interface InteractWithMedia
{
    /**
     * @return MorphMany<TMedia, Model>
     */
    public function media(): MorphMany;

    /**
     * @return Arrayable<array-key, MediaCollection>|iterable<MediaCollection>|null
     */
    public function registerMediaCollections(): Arrayable|iterable|null;

    public function getMediaCollection(string $collectionName): ?MediaCollection;

    /**
     * @return Collection<int, TMedia>
     */
    public function getMedia(
        ?string $collectionName = null,
        ?string $collectionGroup = null
    ): Collection;

    public function hasMedia(
        ?string $collectionName = null,
        ?string $collectionGroup = null
    ): bool;

    /**
     * @return ?TMedia
     */
    public function getFirstMedia(
        ?string $collectionName = null,
        ?string $collectionGroup = null
    ): ?Media;

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function getFirstMediaUrl(
        ?string $collectionName = null,
        ?string $collectionGroup = null,
        ?string $conversion = null,
        ?array $parameters = null,
    ): ?string;

    /**
     * @param  string|resource|UploadedFile|File  $file
     * @param  array<array-key, mixed>  $metadata
     * @param  array<array-key, mixed>  $attributes
     * @return TMedia
     */
    public function addMedia(
        mixed $file,
        ?string $collectionName = null,
        ?string $collectionGroup = null,
        ?string $name = null,
        ?string $disk = null,
        ?int $order = null,
        ?array $metadata = null,
        array $attributes = [],
    ): Media;

    /**
     * @return $this
     */
    public function deleteMedia(Media|int $media): static;

    /**
     * @param  array<array-key, string|int>  $except
     * @return $this
     */
    public function clearMediaCollection(
        string $collectionName,
        ?string $collectionGroup = null,
        array $except = [],
    ): static;

    /**
     * @return \Illuminate\Support\Collection<int, PendingDispatch>
     */
    public function dispatchMediaConversion(
        string $conversionName,
        bool $force = true,
        ?string $collectionName = null,
        ?string $collectionGroup = null,
    ): \Illuminate\Support\Collection;

    /**
     * @return Collection<int, TMedia>
     */
    public function deleteMediaConversion(
        string $conversionName,
        ?string $collectionName = null,
        ?string $collectionGroup = null,
    ): Collection;

    /**
     * @param  string|string[]  $collections
     * @param  string|string[]  $conversions
     * @param  string|MediaConversionState|(string|MediaConversionState)[]  $conversionsStates
     * @return $this
     */
    public function loadMedia(
        string|array $collections = [],
        string|array $conversions = [],
        string|MediaConversionState|array $conversionsStates = [],
    ): static;

    /**
     * @param  string|string[]  $collections
     * @param  string|string[]  $conversions
     * @param  string|MediaConversionState|(string|MediaConversionState)[]  $conversionsStates
     * @return $this
     */
    public function loadMissingMedia(
        string|array $collections = [],
        string|array $conversions = [],
        string|MediaConversionState|array $conversionsStates = [],
    ): static;
}
