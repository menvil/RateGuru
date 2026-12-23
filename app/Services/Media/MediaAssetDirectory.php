<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use Illuminate\Support\Str;

/**
 * The directory everything made of an asset is in, named after it: its
 * variants, and for a video its masters. A file made again is another file
 * (MediaVariantPathGenerator), so one that could not be deleted when it was
 * replaced is named by no row any more, and still answers at its address:
 * whatever hides, erases or purges the asset looks here too.
 */
final readonly class MediaAssetDirectory
{
    private const string MASTER = '/^master-[0-9a-f]{12}\.mp4$/D';

    public function __construct(
        private MediaStorage $storage,
        private MediaDisks $disks,
    ) {}

    /**
     * Deletes what is in it wherever anybody may fetch it: nothing of an asset that was hidden belongs there.
     *
     * @return list<string> what it deleted, or found gone
     */
    public function clearPublic(MediaAsset $asset): array
    {
        $directory = self::of(self::publicPath($asset));

        return array_values(array_unique(array_merge(...array_map(fn (string $disk): array => $this->clear($asset, $disk, $directory), $this->disks->places(MediaVisibility::Public)))));
    }

    /** @return list<string> */
    private function clear(MediaAsset $asset, string $disk, ?string $directory): array
    {
        if ($directory === null) {
            return [];
        }

        // A video's master stored before masters were in the directory is beside it, under the directory's name.
        $files = [...$this->storage->allFiles($disk, $directory), "{$directory}.mp4"];
        // Named by another asset: not this one's to delete, however it came to be here.
        $names = $this->disks->namesOf($disk);
        $others = [
            ...MediaVariant::query()->whereIn('disk', $names)->whereIn('path', $files)->where('media_asset_id', '!=', $asset->id)->pluck('path'),
            ...MediaAsset::withTrashed()->whereIn('disk', $names)->whereIn('path', $files)->whereKeyNot($asset->id)->pluck('path'),
        ];

        $its = array_values(array_diff($files, $others));

        foreach ($its as $path) {
            $this->storage->deleteIfExists(new MediaLocation($disk, $path));
        }

        return $its;
    }

    /**
     * Deletes all that is in it, wherever a moderator's hiding may have put it.
     *
     * @return list<string> what was open to everybody
     */
    public function clearEverywhere(MediaAsset $asset): array
    {
        $open = $this->clearPublic($asset);

        foreach ($this->disks->places(MediaVisibility::Private) as $disk) {
            $this->clear($asset, $disk, self::of(MediaLifecycleService::WITHDRAWN_DIRECTORY.'/'.self::publicPath($asset)));
        }

        return $open;
    }

    /** What a video's master is called in the directory it shares with what is made of it. */
    public static function masterName(string $sha256): string
    {
        return 'master-'.MediaVariantPathGenerator::shortened($sha256).'.mp4';
    }

    /** The directory of the asset whose file is at $path; null for a path that names none. */
    private static function of(string $path): ?string
    {
        if (preg_match(self::MASTER, basename($path)) === 1) {
            return dirname($path);
        }

        $directory = preg_replace('/\.[^.\/]+$/', '', $path);

        return $directory === $path || $directory === '' ? null : $directory;
    }

    /** Where the asset's file is while nothing hides it. */
    private static function publicPath(MediaAsset $asset): string
    {
        return Str::after((string) $asset->path, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/');
    }
}
