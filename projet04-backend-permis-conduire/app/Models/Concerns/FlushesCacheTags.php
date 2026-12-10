<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Cache;

/**
 * Invalide automatiquement les tags Redis configurés lors de toute sauvegarde ou suppression Eloquent.
 */
trait FlushesCacheTags
{
    public static function bootFlushesCacheTags(): void
    {
        static::saved(fn () => static::flushModelCacheTags());
        static::deleted(fn () => static::flushModelCacheTags());
    }

    /**
     * @return list<string>
     */
    protected static function cacheTagsToFlush(): array
    {
        return [];
    }

    private static function flushModelCacheTags(): void
    {
        foreach (static::cacheTagsToFlush() as $tag) {
            try {
                Cache::tags([$tag])->flush();
            } catch (\Throwable) {
                // Driver sans support de tags (ex. file/database) : ignorer sans bloquer l'écriture.
            }
        }
    }
}
