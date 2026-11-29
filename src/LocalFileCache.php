<?php

declare(strict_types=1);

namespace Elegantly\Media;

use Closure;
use Elegantly\Media\Models\Media;
use Elegantly\Media\Models\MediaConversion;

/**
 * Caches a local copy of the files stored within a scope,
 * so they can be read again without being downloaded from their disk.
 */
class LocalFileCache
{
    protected int $depth = 0;

    protected ?TemporaryDirectory $directory = null;

    /**
     * @var array<string, string> Local copies keyed by "disk:path"
     */
    protected array $copies = [];

    /**
     * Scopes can be nested, the copies are deleted when the outermost one closes.
     *
     * @template TValue
     *
     * @param  Closure():TValue  $callback
     * @return TValue
     */
    public function scope(Closure $callback): mixed
    {
        $this->depth++;

        try {
            return $callback();
        } finally {
            $this->depth--;

            if ($this->depth === 0) {
                $this->flush();
            }
        }
    }

    /**
     * Cache a copy of the local file holding the exact content of the stored file.
     */
    public function put(Media|MediaConversion $file, string $path): void
    {
        $key = $this->key($file);

        if ($this->depth === 0 || $key === null) {
            return;
        }

        $this->directory ??= TemporaryDirectory::make();

        $copy = $this->directory->path().DIRECTORY_SEPARATOR.hash('xxh128', $key);

        unset($this->copies[$key]);

        if (is_file($copy)) {
            unlink($copy);
        }

        /**
         * A hard link is a free copy, but it can't be created on another device
         */
        if (@link($path, $copy) || @copy($path, $copy)) {
            $this->copies[$key] = $copy;
        }
    }

    /**
     * @return ?string The path of the local copy of the stored file, when there is one
     */
    public function get(Media|MediaConversion $file): ?string
    {
        $key = $this->key($file);

        $copy = $key ? ($this->copies[$key] ?? null) : null;

        return $copy && is_file($copy) ? $copy : null;
    }

    protected function key(Media|MediaConversion $file): ?string
    {
        if ($file->disk && $file->path) {
            return "{$file->disk}:{$file->path}";
        }

        return null;
    }

    /**
     * The state is reset first and a failed deletion is only reported,
     * so it can't leak into the next scope nor hide an exception of the callback.
     */
    protected function flush(): void
    {
        $directory = $this->directory;

        $this->directory = null;
        $this->copies = [];

        rescue(fn () => $directory?->delete());
    }
}
