<?php

namespace App\Console\Commands;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Services\Media\MediaVariantGenerator;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives the pictures uploaded before a variant existed that variant, a few
 * at a time, so a shared host never spends more than a slice of a core on it
 * (docs/architecture/media.md, "Backfilling new variants"). Each run makes
 * the missing variants of at most --assets pictures, starts none after
 * --seconds, and runs at a lower CPU priority than the site.
 *
 * It walks the assets once, by id, from where the last run stopped: a picture
 * whose variants could not be made, or that was simply complete, is passed
 * and not met again, so the walk ends, and from then on a run reads one
 * empty page. The place is kept per set of variants the registry lists here:
 * a new variant — or a PHP that gains AVIF — starts a new walk from the
 * first asset. A picture uploaded within the hour is its upload job's, and
 * waits for a later run.
 */
final class MediaBackfillVariantsCommand extends Command
{
    private const string CURSOR_KEY = 'media-variant-backfill:';

    private const array RASTER_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const int PAGE = 100;

    protected $signature = 'media:backfill-variants
        {--assets=50 : At most this many assets that miss a variant are given theirs}
        {--seconds=240 : No asset is started after this many seconds}
        {--niceness=10 : How much lower than the site\'s this run\'s CPU priority is (0 keeps it)}';

    protected $description = 'Make the variants older pictures miss, a small batch at a time.';

    public function handle(MediaVariantGenerator $generator, MediaVariantSpecificationRegistry $registry): int
    {
        $limit = max(1, (int) $this->option('assets'));
        $seconds = max(1, (int) $this->option('seconds'));
        $niceness = max(0, min(19, (int) $this->option('niceness')));

        if ($niceness > 0 && function_exists('proc_nice')) {
            proc_nice($niceness);
        }

        $key = self::CURSOR_KEY.self::variantSet($registry);
        $cursor = (int) Cache::get($key, 0);
        $startedAt = microtime(true);
        [$backfilled, $failed, $passed] = [0, 0, 0];

        MediaAsset::query()
            ->with('variants')
            ->where('status', MediaStatus::Ready->value)
            ->whereIn('mime_type', self::RASTER_MIME_TYPES)
            ->where('created_at', '<=', now()->subHour())
            ->where('id', '>', $cursor)
            ->chunkById(self::PAGE, function (Collection $assets) use ($generator, $limit, $seconds, $startedAt, &$cursor, &$backfilled, &$failed, &$passed): bool {
                foreach ($assets as $asset) {
                    if ($backfilled + $failed >= $limit || microtime(true) - $startedAt >= $seconds) {
                        return false;
                    }

                    try {
                        if ($generator->missing($asset) === []) {
                            $passed++;
                        } else {
                            $generator->generateAll($asset);
                            $backfilled++;
                        }
                    } catch (Throwable $exception) {
                        // Passed like the rest: media:generate-variants --asset
                        // tries it again, by hand.
                        $failed++;
                        Log::error('media:backfill-variants: variant generation failed.', [
                            'media_asset_id' => $asset->id,
                            'exception_class' => $exception::class,
                        ]);
                    }

                    $cursor = (int) $asset->id;
                }

                return true;
            });

        Cache::forever($key, $cursor);

        $this->info("Made the missing variants of {$backfilled} assets, {$failed} failed, {$passed} already complete; the walk is past asset {$cursor}.");

        return self::SUCCESS;
    }

    /**
     * What the registry lists here, for each kind — the AVIF copies only
     * where GD can write them — as a short name the walk is kept under.
     */
    private static function variantSet(MediaVariantSpecificationRegistry $registry): string
    {
        $names = array_map(
            fn (MediaKind $kind): string => $kind->value.':'.implode(',', array_map(fn (MediaVariantSpecification $specification): string => $specification->name->value, $registry->for($kind))),
            MediaKind::cases(),
        );

        return substr(sha1(implode('|', $names)), 0, 16);
    }
}
