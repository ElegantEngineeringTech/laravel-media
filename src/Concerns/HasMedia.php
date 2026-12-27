<?php

declare(strict_types=1);

namespace Elegantly\Media\Concerns;

use Elegantly\Media\Enums\MediaConversionState;
use Elegantly\Media\Events\MediaAddedEvent;
use Elegantly\Media\Events\MediaFileStoredEvent;
use Elegantly\Media\Exceptions\InvalidMimeTypeException;
use Elegantly\Media\Facades\LocalFileCache;
use Elegantly\Media\Helpers\File as HelpersFile;
use Elegantly\Media\MediaCollection;
use Elegantly\Media\MediaServiceProvider;
use Elegantly\Media\Models\Media;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Throwable;

/**
 * @mixin Model
 *
 * @template TMedia of Media
 *
 * @property Collection<int, TMedia> $media
 */
trait HasMedia
{
    public static function bootHasMedia()
    {
        static::deleted(function (Model $model) {

            if (! config('media.delete_media_with_model')) {
                return true;
            }

            $isSoftDeleting = method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting();

            if (
                $isSoftDeleting &&
                ! config('media.delete_media_with_trashed_model')
            ) {
                return true;
            }

            if ($isSoftDeleting) {

                $model->media()->get()->each(function ($medium) {
                    $medium->delete();
                });

            } else {

                $model->media()->withoutGlobalScope(SoftDeletingScope::class)->get()->each(function ($medium) {
                    $medium->forceDelete();
                });

            }

        });
    }

    /**
     * @return MorphMany<TMedia>
     */
    public function media(): MorphMany
    {
        return $this
            ->morphMany(MediaServiceProvider::getMediaModel(), 'model')
            ->chaperone()
            ->orderByRaw('-order_column DESC')
            ->orderBy('id', 'asc');
    }

    /**
     * @return Arrayable<array-key, MediaCollection>|iterable<MediaCollection>|null
     */
    public function registerMediaCollections(): Arrayable|iterable|null
    {
        return [];
    }

    public function getMediaCollection(string $collectionName): ?MediaCollection
    {
        return collect($this->registerMediaCollections())->firstWhere('name', $collectionName);
    }

    /**
     * @return Collection<int, TMedia>
     */
    public function getMedia(
        ?string $collectionName = null,
        ?string $collectionGroup = null
    ): Collection {
        return $this->media
            ->when($collectionName, fn ($collection) => $collection->where('collection_name', $collectionName))
            ->when($collectionGroup, fn ($collection) => $collection->where('collection_group', $collectionGroup))
            ->values();
    }

    public function hasMedia(
        ?string $collectionName = null,
        ?string $collectionGroup = null
    ): bool {
        return $this->getMedia($collectionName, $collectionGroup)->isNotEmpty();
    }

    /**
     * @return TMedia
     */
    public function getFirstMedia(
        ?string $collectionName = null,
        ?string $collectionGroup = null
    ): ?Media {
        return $this->getMedia($collectionName, $collectionGroup)->first();
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    public function getFirstMediaUrl(
        ?string $collectionName = null,
        ?string $collectionGroup = null,
        ?string $conversion = null,
        ?array $parameters = null,
    ): ?string {
        $media = $this->getFirstMedia($collectionName, $collectionGroup);

        if ($url = $media?->getUrl(
            conversion: $conversion,
            parameters: $parameters
        )) {
            return $url;
        }

        if (
            $collectionName &&
            $collection = $this->getMediaCollection($collectionName)
        ) {
            return value($collection->fallback);
        }

        return null;
    }

    /**
     * @param  string|resource|UploadedFile|File  $file
     * @param  array<array-key, mixed>  $metadata
     * @param  array<array-key, mixed>  $attributes
     * @param  array<array-key, string|resource|UploadedFile|File>  $additionalFiles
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
        array $additionalFiles = [],
    ): Media {
        $collectionName ??= config('media.default_collection_name');
        $collection = $collectionName ? $this->getMediaCollection($collectionName) : null;
        $disk ??= $collection?->disk;

        /** @var class-string<TMedia> */
        $model = MediaServiceProvider::getMediaModel();

        $media = new $model([
            ...$attributes,
            'collection_name' => $collectionName,
            'collection_group' => $collectionGroup,
            'order_column' => $order,
            'metadata' => $metadata,
        ]);

        $media->model()->associate($this);

        /**
         * The stored files are cached locally until the media is added,
         * so the conversions executed right away don't download them again.
         */
        LocalFileCache::scope(function () use ($media, $file, $name, $disk, $collection, $collectionName, $additionalFiles) {

            /**
             * All files are stored before the model is saved,
             * so a partial upload can never be saved.
             */
            try {
                $media->storeFile(
                    file: $file,
                    name: $name,
                    disk: $disk,
                    before: function ($file, $temporaryDirectory) use ($collection) {
                        if ($acceptedMimeTypes = $collection?->acceptedMimeTypes) {
                            $mime = HelpersFile::mimeType($file);

                            if (! in_array($mime, $acceptedMimeTypes)) {
                                throw InvalidMimeTypeException::notAccepted($mime, $acceptedMimeTypes);
                            }
                        }

                        if ($transform = $collection?->transform) {
                            return $transform($file, $temporaryDirectory);
                        }

                        return $file;
                    },
                );

                foreach ($additionalFiles as $additionalFile) {
                    $media->storeAdditionalFile($additionalFile);
                }

                $media->save();
            } catch (Throwable $th) {
                /**
                 * An exception can be thrown after the save (ex: by a saved event listener),
                 * in which case the files belong to a saved media and must be kept.
                 */
                if (! $media->exists) {
                    rescue(fn () => $media->deleteFile());
                    rescue(fn () => $media->deleteAdditionalFiles());
                }

                throw $th;
            }

            event(new MediaFileStoredEvent($media));

            if ($this->relationLoaded('media')) {
                $this->media->push($media);
            }

            if ($collection?->single) {
                $this->clearMediaCollection(
                    collectionName: $collectionName,
                    except: [$media->id]
                );
            }

            $media->generateConversions(
                filter: fn ($definition) => $definition->immediate,
                force: true,
                withChildren: true,
                withForceChildren: true,
            );

            if ($onAdded = $collection?->onAdded) {
                $onAdded($media);
            }

            event(new MediaAddedEvent($media));

        });

        return $media;
    }

    /**
     * @return $this
     */
    public function deleteMedia(Media|int $media): static
    {
        $mediaId = $media instanceof Media ? $media->id : $media;

        $this->media->find($mediaId)?->delete();

        $this->setRelation(
            'media',
            $this->media->except([$mediaId])
        );

        return $this;
    }

    /**
     * @return $this
     */
    public function clearMediaCollection(
        string $collectionName,
        ?string $collectionGroup = null,
        array $except = [],
    ): static {

        $media = $this->getMedia($collectionName, $collectionGroup)
            ->except($except)
            ->loadMissing(['conversions'])
            ->each(fn ($media) => $media->delete());

        $this->setRelation(
            'media',
            $this->media->except($media->modelKeys())
        );

        return $this;
    }

    /**
     * @return \Illuminate\Support\Collection<int, PendingDispatch>
     */
    public function dispatchMediaConversion(
        string $conversionName,
        bool $force = true,
        ?string $collectionName = null,
        ?string $collectionGroup = null,
        bool $withChildren = false,
        bool $withForceChildren = false,
    ): \Illuminate\Support\Collection {

        return $this
            ->getMedia($collectionName, $collectionGroup)
            ->toBase()
            ->map(function ($media) use ($conversionName, $force, $withChildren, $withForceChildren) {
                return $media->dispatchConversion(
                    conversion: $conversionName,
                    force: $force,
                    withChildren: $withChildren,
                    withForceChildren: $withForceChildren
                );
            })
            ->filter();

    }

    /**
     * @return Collection<int, TMedia>
     */
    public function deleteMediaConversion(
        string $conversionName,
        ?string $collectionName = null,
        ?string $collectionGroup = null,
    ): Collection {
        return $this
            ->getMedia($collectionName, $collectionGroup)
            ->each(function ($media) use ($conversionName) {
                return $media->deleteConversion($conversionName);
            });
    }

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
    ): static {
        $collections = Arr::wrap($collections);
        $conversions = Arr::wrap($conversions);
        $conversionsStates = Arr::wrap($conversionsStates);

        return $this->load([
            'media' => fn ($query) => $query
                ->when(
                    $collections,
                    fn ($query) => $query->whereIn('collection_name', $collections)
                )
                ->when(
                    $conversions,
                    fn ($query) => $query->with([
                        'conversions' => fn ($query) => $query
                            ->whereIn('conversion_name', $conversions)
                            ->when(
                                $conversionsStates,
                                fn ($query) => $query->whereIn('state', $conversionsStates)
                            ),
                    ])
                ),
        ]);
    }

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
    ): static {
        $collections = Arr::wrap($collections);
        $conversions = Arr::wrap($conversions);
        $conversionsStates = Arr::wrap($conversionsStates);

        return $this->loadMissing([
            'media' => fn ($query) => $query
                ->when(
                    $collections,
                    fn ($query) => $query->whereIn('collection_name', $collections)
                )
                ->when(
                    $conversions,
                    fn ($query) => $query->with([
                        'conversions' => fn ($query) => $query
                            ->whereIn('conversion_name', $conversions)
                            ->when(
                                $conversionsStates,
                                fn ($query) => $query->whereIn('state', $conversionsStates)
                            ),
                    ])
                ),
        ]);
    }

    /**
     * @param  string|string[]  $collections
     * @param  string|string[]  $conversions
     * @param  string|MediaConversionState|(string|MediaConversionState)[]  $conversionsStates
     */
    #[Scope]
    protected function withMedia(
        Builder $query,
        string|array $collections = [],
        string|array $conversions = [],
        string|MediaConversionState|array $conversionsStates = [],
    ): Builder {
        $collections = Arr::wrap($collections);
        $conversions = Arr::wrap($conversions);
        $conversionsStates = Arr::wrap($conversionsStates);

        return $query->with([
            'media' => fn ($query) => $query
                ->when(
                    $collections,
                    fn ($query) => $query->whereIn('collection_name', $collections)
                )
                ->when(
                    $conversions,
                    fn ($query) => $query->with([
                        'conversions' => fn ($query) => $query
                            ->whereIn('conversion_name', $conversions)
                            ->when(
                                $conversionsStates,
                                fn ($query) => $query->whereIn('state', $conversionsStates)
                            ),
                    ])
                ),
        ]);

    }
}
