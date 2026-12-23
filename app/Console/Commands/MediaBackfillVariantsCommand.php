<?php

namespace App\Console\Commands;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaVariantGenerator;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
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
 * empty page. The place is saved before each picture's variants are made,
 * so one that kills the process — out of memory, a crash in the encoder —
 * is passed by the next run rather than met by every run after. It is kept
 * per set of variants the registry lists here: a new variant — or a PHP
 * that gains AVIF — starts a new walk from the first asset, as --from-start
 * does.
 *
 * A picture is read again just before its variants are made, not taken from
 * the page read minutes earlier: one deleted, no longer ready, or withdrawn
 * to the private disk by a moderator meanwhile is passed. One put back later
 * gains them from media:generate-variants --missing-only or a walk from the
 * start.
 */
final class MediaBackfillVariantsCommand extends Command
{
    private const string CURSOR_KEY = 'media-variant-backfill:';

    private const array RASTER_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const int PAGE = 100;

    protected $signature = 'media:backfill-variants
        {--assets=50 : At most this many assets that miss a variant are given theirs}
        {--seconds=240 : No asset is started after this many seconds}
        {--niceness=10 : How much lower than the site\'s this run\'s CPU priority is (0 keeps it)}
        {--from-start : Walk the assets again from the first, whatever an earlier walk passed}';

    protected $description = 'Make the variants older pictures miss, a small batch at a time.';

    /**
     * When the scheduler starts it, every ten minutes: off the minute the
     * other ten-minute commands start on, and staging five minutes after
     * production, so the two targets sharing one host never encode at once.
     */
    public static function cron(string $environment): string
    {
        return $environment === 'staging' ? '8-59/10 * * * *' : '3-59/10 * * * *';
    }

    public function handle(MediaVariantGenerator $generator, MediaVariantSpecificationRegistry $registry): int
    {
        $limit = max(1, (int) $this->option('assets'));
        $seconds = max(1, (int) $this->option('seconds'));
        $niceness = max(0, min(19, (int) $this->option('niceness')));

        if ($niceness > 0 && function_exists('proc_nice')) {
            proc_nice($niceness);
        }

        $key = self::cursorKey($registry);
        $cursor = $this->option('from-start') ? 0 : (int) Cache::get($key, 0);
        $startedAt = microtime(true);
        [$backfilled, $failed, $passed] = [0, 0, 0];

        self::candidates()
            ->with('variants')
            ->where('id', '>', $cursor)
            ->chunkById(self::PAGE, function (Collection $assets) use ($generator, $limit, $seconds, $startedAt, $key, &$cursor, &$backfilled, &$failed, &$passed): bool {
                foreach ($assets as $asset) {
                    if ($backfilled + $failed >= $limit || microtime(true) - $startedAt >= $seconds) {
                        return false;
                    }

                    $cursor = (int) $asset->id;

                    try {
                        // The page, read minutes ago, says whether anything is
                        // missing; the asset as it is now says whether to make it.
                        $current = $generator->missing($asset) === [] ? null : self::candidates()->with('variants')->find($asset->id);

                        if ($current === null || self::withdrawn($current) || $generator->missing($current) === []) {
                            $passed++;

                            continue;
                        }

                        Cache::forever($key, $cursor);
                        $generator->generateAll($current);
                        $backfilled++;
                    } catch (Throwable $exception) {
                        // Passed like the rest: media:generate-variants --asset
                        // tries it again, by hand.
                        $failed++;
                        Log::error('media:backfill-variants: variant generation failed.', [
                            'media_asset_id' => $asset->id,
                            'exception_class' => $exception::class,
                        ]);
                    }
                }

                return true;
            });

        Cache::forever($key, $cursor);

        $this->info("Made the missing variants of {$backfilled} assets, {$failed} failed, {$passed} passed; the walk is past asset {$cursor}.");

        return self::SUCCESS;
    }

    /**
     * The pictures the walk may give variants: ready stills, not deleted,
     * uploaded over an hour ago — one newer is its upload job's.
     *
     * @return Builder<MediaAsset>
     */
    private static function candidates(): Builder
    {
        return MediaAsset::query()
            ->where('status', MediaStatus::Ready->value)
            ->whereIn('mime_type', self::RASTER_MIME_TYPES)
            ->where('created_at', '<=', now()->subHour());
    }

    /** A picture a moderator took off the public disk (MediaLifecycleService::withdraw()). */
    private static function withdrawn(MediaAsset $asset): bool
    {
        return app(MediaDisks::class)->isPrivate($asset->disk)
            || str_starts_with((string) $asset->path, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/');
    }

    /**
     * Where the walk keeps its place: under what the registry lists here,
     * for each kind — the AVIF copies only where GD can write them.
     */
    public static function cursorKey(MediaVariantSpecificationRegistry $registry): string
    {
        $names = array_map(
            fn (MediaKind $kind): string => $kind->value.':'.implode(',', array_map(fn (MediaVariantSpecification $specification): string => $specification->name->value, $registry->for($kind))),
            MediaKind::cases(),
        );

        return self::CURSOR_KEY.substr(sha1(implode('|', $names)), 0, 16);
    }
}
