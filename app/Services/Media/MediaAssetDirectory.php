<?php

namespace App\Services\Media;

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
     * What is in it on a public disk: nothing of an asset that was hidden, erased or purged belongs there.
     *
     * @return list<string> paths, whether or not each is there
     */
    public function publicFiles(MediaAsset $asset, string $disk): array
    {
        return $this->files($asset, $disk, $this->disks->publicNames(), self::of(self::publicPath($asset)));
    }

    /** @return list<string> what a moderator's hiding put on a closed disk */
    public function hiddenFiles(MediaAsset $asset, string $disk): array
    {
        return $this->files($asset, $disk, $this->disks->privateNames(), self::of(MediaLifecycleService::WITHDRAWN_DIRECTORY.'/'.self::publicPath($asset)));
    }

    /**
     * @param  list<string>  $names  what rows call a disk of this kind
     * @return list<string>
     */
    private function files(MediaAsset $asset, string $disk, array $names, ?string $directory): array
    {
        if ($directory === null) {
            return [];
        }

        // A video's master stored before masters were in the directory is beside it, under the directory's name.
        $files = [...$this->storage->allFiles($disk, $directory), "{$directory}.mp4"];

        // Named by another asset: not this one's to delete, however it came to be here.
        return array_values(array_diff($files, [
            ...MediaVariant::query()->whereIn('disk', $names)->whereIn('path', $files)->where('media_asset_id', '!=', $asset->id)->pluck('path'),
            ...MediaAsset::withTrashed()->whereIn('disk', $names)->whereIn('path', $files)->whereKeyNot($asset->id)->pluck('path'),
        ]));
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
