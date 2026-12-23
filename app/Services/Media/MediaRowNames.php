<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaVariant;
use App\Support\Media\MediaAssetMetadata;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What media rows call their disks (docs/architecture/media.md, "Stores"):
 * this server's own, by their names in config/media.php, or `media-public` and
 * `media-private`, whatever store the site keeps its media at. No file moves:
 * while that store is this server, both are the same folders. So it is done
 * first, on its own, and can be undone until another store is chosen.
 */
final readonly class MediaRowNames
{
    public function __construct(
        private ProjectSettingsManager $settings,
        private MediaDisks $disks,
    ) {}

    /** How many rows still call a disk by this server's own name. */
    public function left(): int
    {
        return $this->called(array_keys($this->names()));
    }

    /** From here on rows name the site's store, which is this server until another is chosen. */
    public function byStore(): void
    {
        // The choice first, so that what is stored from now on is named by it already.
        $this->choose(null, MediaStoreProvider::Server);
        $this->rename($this->names());
    }

    /** Back to this server's own names, as before there were stores. */
    public function byServer(): void
    {
        $this->choose(MediaStoreProvider::Server, null);
        $this->rename(array_flip($this->names()));
    }

    /**
     * What was stored under this server's names by a request that began before
     * the site chose a cloud store. Its file is copied there first
     * (MediaStoreCopier): from here on the row means that one. A row saved
     * after the copier began may name a file it has not seen, and waits for
     * the next look.
     */
    public function ofStragglers(CarbonInterface $savedBefore): void
    {
        if (! in_array($this->settings->current()->mediaStore(), [null, MediaStoreProvider::Server], true) && $this->left() > 0) {
            $this->rename($this->names(), $savedBefore);
        }
    }

    private function choose(?MediaStoreProvider $from, ?MediaStoreProvider $to): void
    {
        DB::transaction(function () use ($from, $to): void {
            $row = $this->settings->lockedRow();
            $now = MediaStoreProvider::tryFrom((string) $row->media_store);

            if ($now !== $from && $now !== $to) {
                throw new RuntimeException("The site keeps its media at {$now?->label()}: its rows can be renamed only while that is this server.");
            }

            $row->forceFill(['media_store' => $to?->value])->save();
        });

        $this->settings->flush();
    }

    /**
     * @param  array<string, string>  $names  a disk's name => what it is called from now on
     * @param  CarbonInterface|null  $savedBefore  of the rows last saved by then alone; of all of them when null
     */
    private function rename(array $names, ?CarbonInterface $savedBefore = null): void
    {
        foreach ($names as $from => $to) {
            // Straight to the tables: what a row calls its disk is no change to the picture.
            MediaAsset::withTrashed()->where('disk', $from)->when($savedBefore, fn (Builder $rows) => $rows->where('updated_at', '<=', $savedBefore))->toBase()->update(['disk' => $to]);
            MediaVariant::query()->where('disk', $from)->when($savedBefore, fn (Builder $rows) => $rows->where('updated_at', '<=', $savedBefore))->toBase()->update(['disk' => $to]);
        }

        MediaAsset::withTrashed()->where('media_type', '!=', MediaType::Image)->when($savedBefore, fn (Builder $rows) => $rows->where('updated_at', '<=', $savedBefore))->select(['id', 'metadata'])->lazyById(500)
            // Told nothing: each() stops at the first false, which is what change() answers for one with nothing to rename.
            ->each(function (MediaAsset $asset) use ($names): void {
                MediaAssetMetadata::change((int) $asset->id, function (array $metadata) use ($names): ?array {
                    $to = $names[$metadata['original']['disk'] ?? ''] ?? null;

                    return $to === null ? null : [...$metadata, 'original' => [...$metadata['original'], 'disk' => $to]];
                });
            });

        MediaErasure::query()->whereNull('finished_at')->lazyById(100)
            ->each(function (MediaErasure $erasure) use ($names): void {
                $erasure->update(['files' => array_map(fn (array $file): array => [...$file, 'disk' => $names[$file['disk']] ?? $file['disk']], $erasure->files)]);
            });
    }

    /** @param  list<string>  $names */
    private function called(array $names): int
    {
        return MediaAsset::withTrashed()->whereIn('disk', $names)->count()
            + MediaVariant::query()->whereIn('disk', $names)->count()
            + MediaAsset::withTrashed()->where('media_type', '!=', MediaType::Image)->whereIn('metadata->original->disk', $names)->count();
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return array_combine($this->disks->serversOwn(), [MediaDisks::PUBLIC, MediaDisks::PRIVATE]);
    }
}
