<?php

declare(strict_types=1);

namespace Elegantly\Media\Facades;

use Closure;
use Elegantly\Media\Models\Media;
use Elegantly\Media\Models\MediaConversion;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void put(Media|MediaConversion $file, string $path)
 * @method static ?string get(Media|MediaConversion $file)
 *
 * @see \Elegantly\Media\LocalFileCache
 */
class LocalFileCache extends Facade
{
    /**
     * @template TValue
     *
     * @param  Closure():TValue  $callback
     * @return TValue
     */
    public static function scope(Closure $callback): mixed
    {
        /** @var \Elegantly\Media\LocalFileCache $instance */
        $instance = static::getFacadeRoot();

        return $instance->scope($callback);
    }

    protected static function getFacadeAccessor()
    {
        return \Elegantly\Media\LocalFileCache::class;
    }
}
