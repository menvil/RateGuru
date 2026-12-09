<?php

namespace App\Support\StudioAi;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What the sample library's page keeps for a moment rather than read again on
 * every request — its statistics, a read of the whole library — under a
 * version every change to the library replaces: a Save, a removal or a
 * restore (forget()). A short lifetime bounds whatever else a cached figure
 * may miss.
 */
final class StudioSampleLibraryCache
{
    /** Seconds a cached figure is kept at most. */
    public const SECONDS = 60;

    private const VERSION_KEY = 'studio-sample-library:version';

    /**
     * @template T
     *
     * @param  array<mixed>  $key  what the figure depends on, besides the library
     * @param  Closure(): T  $read
     * @return T
     */
    public static function remember(string $name, array $key, Closure $read): mixed
    {
        $version = Cache::get(self::VERSION_KEY);
        $version = is_string($version) ? $version : 'first';

        return Cache::remember('studio-sample-library:'.$name.':'.$version.':'.hash('sha256', (string) json_encode($key)), self::SECONDS, $read);
    }

    /** The library changed: nothing cached before is read again. */
    public static function forget(): void
    {
        Cache::forever(self::VERSION_KEY, Str::uuid()->toString());
    }
}
