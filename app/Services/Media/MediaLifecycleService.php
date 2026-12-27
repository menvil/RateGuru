<?php

namespace App\Services\Media;

use App\Enums\MediaPurgeOutcome;
use App\Enums\MediaStatus;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\Exceptions\SilentMediaCopyException;
use App\Support\ContentLifecycle\RetentionDays;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The single owner of every MediaAsset/MediaVariant delete decision and
 * action. Nothing else in the app force-deletes a MediaAsset row or purges
 * its physical files — StoredMediaCleaner and
 * MediaVariantWriter::deleteQuietly() remain separate, pre-existing,
 * narrowly-scoped create-flow compensation (deleting a just-written file
 * after a DB failure moments earlier), not part of this lifecycle.
 *
 * Soft-delete (an asset becoming a "release candidate") happens elsewhere —
 * avatar replacement already soft-deletes the previous asset inline
 * (UpdateUserProfileAction, unchanged by this class), and
 * releaseUnreferenced() is the hook lifecycle boundaries call once a
 * reference just disappeared: DeleteUserAccountAction after a user's
 * posts/avatar become unreferenced, PostRetentionPurgeService after a
 * post is hard-purged, and the Content Studio plan actions once a Draft's
 * photo is replaced or removed or the Draft deleted. This class only ever
 * decides/executes what happens *after* an asset is already soft-deleted:
 * whether it's purgeable yet, and performing the purge itself.
 */
final class MediaLifecycleService
{
    /** Where on the private disk a picture taken off the public one goes (withdraw()). */
    public const string WITHDRAWN_DIRECTORY = 'media/withdrawn';

    /** How long an asset's files are held while the site keeps them at a cloud service: longer than any move of one takes. */
    private const int CLOUD_LOCK_SECONDS = 900;

    public function __construct(
        private readonly MediaReferenceChecker $referenceChecker,
        private readonly MediaStorage $storage,
        private readonly MediaDisks $disks,
        private readonly MediaRemover $remover,
        private readonly MediaCdn $cdn,
    ) {}

    /**
     * Pure decision, no lock, no I/O beyond the reference check's own
     * queries — safe to call repeatedly for reporting (audit, --dry-run).
     */
    public function isPurgeable(MediaAsset $asset, ?int $graceDays = null): bool
    {
        if (! $this->isGraceExpired($asset, $graceDays)) {
            return false;
        }

        return ! $this->referenceChecker->isReferenced($asset);
    }

    /**
     * The trashed/grace-period half of isPurgeable(), without also querying
     * references — exposed separately for batch reporting callers
     * (media:audit) that have already resolved a referenced-id set in bulk
     * to avoid issuing MediaReferenceChecker's three queries per asset.
     */
    public function isGraceExpired(MediaAsset $asset, ?int $graceDays = null): bool
    {
        // Resolved (and validated) unconditionally, before the trashed()
        // check — an invalid graceDays argument is a programmer error that
        // must surface the same way regardless of the asset's incidental
        // state. Checking trashed() first would let a negative override
        // silently slip through for an active asset (early return before
        // resolveGraceDays() ever runs), while the exact same bad argument
        // would throw for a trashed one — a caller-observable inconsistency
        // that depends on nothing but which asset happened to be passed in.
        $cutoff = now()->subDays($this->resolveGraceDays($graceDays));

        if (! $asset->trashed()) {
            return false;
        }

        return $asset->deleted_at !== null && $asset->deleted_at->lte($cutoff);
    }

    /**
     * A negative override would make the cutoff a future date, defeating
     * the grace period entirely (every trashed asset, however recently
     * deleted, would immediately read as grace-expired) — the CLI already
     * rejects a negative --older-than before it gets here, but this is a
     * public service method other callers could reach directly, so the
     * invariant is enforced at the boundary rather than trusted from
     * outside. config('media.lifecycle.purge_grace_days') is read through
     * RetentionDays, which refuses anything negative or past a century.
     */
    private function resolveGraceDays(?int $graceDays): int
    {
        $days = $graceDays ?? RetentionDays::parse(config('media.lifecycle.purge_grace_days'), 'media.lifecycle.purge_grace_days');

        if ($days < 0) {
            throw new InvalidArgumentException("graceDays must not be negative, got [{$days}].");
        }

        return $days;
    }

    /**
     * Reloads and re-verifies everything under a per-asset lock before
     * touching anything — the caller's own $asset may be stale (e.g. read
     * moments ago by a chunked query in media:purge, while a concurrent
     * process already purged or restored it). All physical file I/O happens
     * before the one-statement DB transaction, which force-deletes only the
     * asset row: media_variants.media_asset_id has ->cascadeOnDelete() at
     * the DB level, so the variant rows disappear as part of that same
     * statement — no need to re-issue an explicit MediaVariant delete.
     *
     * The lock is a single non-blocking attempt (Lock::get()), not
     * MediaVariantWriter's blocking Lock::block(): this runs as a chunked
     * batch sweep over many assets, and blocking on one contended asset
     * would stall the whole run. A failed attempt just means "skip this
     * asset this pass" — purge reruns routinely, and eligibility, once
     * earned, never expires.
     */
    public function purge(MediaAsset $asset, ?int $graceDays = null): MediaPurgeResult
    {
        // Validated before any lock/DB work at all — the same "programmer
        // error, not asset-state-dependent" reasoning as isGraceExpired()
        // above: an invalid override should fail the same way whether the
        // asset is active, trashed, or already gone, not only when it
        // happens to still be around long enough to reach isPurgeable().
        $this->resolveGraceDays($graceDays);

        $lock = $this->purgeLock($asset->id);

        if (! $lock->get()) {
            return MediaPurgeResult::skipped($asset->id, MediaPurgeOutcome::Locked);
        }

        try {
            $fresh = MediaAsset::withTrashed()->with('variants')->find($asset->id);

            if ($fresh === null) {
                return MediaPurgeResult::skipped($asset->id, MediaPurgeOutcome::AlreadyGone);
            }

            if (! $this->isPurgeable($fresh, $graceDays)) {
                return MediaPurgeResult::skipped($fresh->id, MediaPurgeOutcome::NotEligible);
            }

            try {
                // A video's original, kept privately beside the master it was made into, goes with it.
                $this->remover->remove(array_values(array_filter([
                    ...$fresh->variants->map(fn (MediaVariant $variant): MediaLocation => new MediaLocation($variant->disk, $variant->path)),
                    VideoOriginal::of($fresh),
                    new MediaLocation($fresh->disk, $fresh->path),
                ])), $fresh);
            } catch (Throwable $exception) {
                Log::error('MediaLifecycleService: a file could not be deleted.', [
                    'media_asset_id' => $fresh->id,
                    'operation' => 'purge_files',
                    'exception_class' => $exception::class,
                    'problem' => $exception->getMessage(),
                ]);

                return MediaPurgeResult::failed($fresh->id, $exception);
            }

            try {
                DB::transaction(fn () => $fresh->forceDelete());
            } catch (Throwable $exception) {
                // Recoverable: the physical files are already gone, the row
                // remains trashed. A subsequent purge() re-attempts this
                // exact asset — deleteIfExists() above no-ops for the
                // already-missing files, and only the DB step is retried.
                Log::error('MediaLifecycleService: DB force-delete failed after file removal.', [
                    'media_asset_id' => $fresh->id,
                    'operation' => 'purge_force_delete',
                    'exception_class' => $exception::class,
                ]);

                return MediaPurgeResult::failed($fresh->id, $exception);
            }

            return MediaPurgeResult::purged($fresh->id);
        } finally {
            $lock->release();
        }
    }

    /**
     * The hook DeleteUserAccountAction calls once, with every asset id that
     * may have just become unreferenced by a hard user delete (their
     * avatar, their posts' images — the posts themselves are already gone
     * by the time this runs). One reference-check pass, via
     * MediaReferenceChecker::referencedAssetIds(), instead of one per
     * asset id, then a single bulk soft-delete for whichever ids are still
     * unreferenced — the same batching MediaAuditCommand already uses, and
     * for the same reason: a user with many posts would otherwise cost up
     * to 4 queries per asset here. The bulk update still only ever touches
     * currently-active rows (Eloquent's own SoftDeletingScope excludes
     * already-trashed ones automatically, exactly as MediaAsset::find()
     * did for the single-asset version this replaces), so it can never
     * reset an already-soft-deleted asset's grace-period clock.
     *
     * Deliberately *not* best-effort: DeleteUserAccountAction runs this
     * inside the same DB transaction as the user delete itself, so a
     * failure here must propagate and roll the whole transaction back —
     * swallowing it here would let the user delete commit while its media
     * silently stayed active-and-unreferenced, with no further hook to
     * ever soft-delete it (media:purge's sweep only considers already-
     * trashed rows). Soft-deletes only — physical purge still waits for
     * the grace period via the normal media:purge sweep.
     *
     * @param  Collection<int, int>  $assetIds
     */
    public function releaseUnreferenced(Collection $assetIds): void
    {
        // No filter() here: the parameter type already contracts a plain
        // Collection<int, int> (no nulls), the callers (DeleteUserAccountAction,
        // PostRetentionPurgeService) filter nulls out before this is reached, and an id of 0
        // can't occur (MediaAsset ids auto-increment from 1). unique()/
        // values() alone don't narrow PHPStan's inferred value type the way
        // an exclusionary filter()/reject() predicate would — which matters
        // here, since Collection's generics are invariant and
        // referencedAssetIds() below declares a plain `int` value type.
        $assetIds = $assetIds->unique()->values();

        if ($assetIds->isEmpty()) {
            return;
        }

        $referencedIds = $this->referenceChecker->referencedAssetIds($assetIds);
        $unreferencedIds = $assetIds->reject(fn (int $id): bool => $referencedIds->has($id))->values();

        if ($unreferencedIds->isNotEmpty()) {
            MediaAsset::whereIn('id', $unreferencedIds)->update([
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Takes a picture off the public disk once nothing may show it any more —
     * a moderator hid or rejected the post it belongs to, or finalised its
     * removal (HidePostAction, RejectPostAction, FinalizePostRemovalAction) —
     * so its address stops answering at once, rather than whenever the post
     * is purged. A hidden post restored brings it back (reinstate()). The files move to the private disk
     * under WITHDRAWN_DIRECTORY and the rows follow them, the asset made
     * private: nothing is deleted here, so the media's own records stay whole
     * (media:audit finds every file where its row says), a removal kept as
     * evidence stays, and purge() deletes the files from where they now are.
     * Left as it is when anything still shows it (MediaReferenceChecker::
     * isServedBeyondRemovedPosts()), when it is already private, or when the
     * purge holds its lock. Copies first, then moves the rows in one
     * transaction, then deletes the public copies: a failure before the rows
     * move takes the private copies back and leaves everything as it was.
     *
     * @param  bool  $copiesToo  whether the copies of one already moved are gone through again as well (MediaRemover)
     * @return bool whether nothing of it is on the public disk any more
     */
    public function withdraw(MediaAsset $asset, bool $copiesToo = true): bool
    {
        $lock = $this->purgeLock($asset->id);

        if (! $lock->get()) {
            return false;
        }

        try {
            $fresh = MediaAsset::withTrashed()->with('variants')->find($asset->id);

            if ($fresh === null) {
                return true;
            }

            // A video still being made: its master and renditions are about to
            // be written where the processor read the asset to be. Asked again
            // once it is ready (ReconcilePostPictureJob, the daily sweep).
            if ($fresh->status === MediaStatus::Processing || VideoAssetProcessor::isRunningFor((int) $fresh->id)) {
                return false;
            }

            $withdrawn = $this->disks->isPrivate($fresh->disk);
            // A variant written to the public disk after the picture moved — by
            // a variant run that read the asset before — goes the same way.
            $strays = $fresh->variants->filter(fn (MediaVariant $variant): bool => ! $this->disks->isPrivate($variant->disk));

            // Already moved, nothing written since: what is left is a public copy whose deletion failed, which this tries again.
            if ($withdrawn && $strays->isEmpty()) {
                return $this->deletePublicLeftovers($fresh, $copiesToo);
            }

            if (! $withdrawn && $this->referenceChecker->isServedBeyondRemovedPosts($fresh)) {
                return false;
            }

            // Each file: where it is, where it goes, and the row that names it.
            $moves = $withdrawn ? [] : [[new MediaLocation($fresh->disk, $fresh->path), new MediaLocation($this->disks->privateBeside($fresh->disk), self::WITHDRAWN_DIRECTORY.'/'.$fresh->path), $fresh]];

            foreach ($strays as $variant) {
                $moves[] = [new MediaLocation($variant->disk, $variant->path), new MediaLocation($this->disks->privateBeside($variant->disk), self::WITHDRAWN_DIRECTORY.'/'.$variant->path), $variant];
            }

            $copied = [];
            $isWhole = true;

            try {
                foreach ($moves as $number => [$from, $to]) {
                    try {
                        $found = $this->found($from);
                    } catch (SilentMediaCopyException $exception) {
                        // Its address answers with nothing already. It waits for its copy, and the others for nothing.
                        report($exception);
                        unset($moves[$number]);
                        $isWhole = false;

                        continue;
                    }

                    if ($found !== null) {
                        $this->copy($found, $to);
                        $copied[] = $to;
                    }
                }

                self::stillHeld($lock);
                DB::transaction(function () use ($moves): void {
                    foreach ($moves as [, $to, $row]) {
                        $row->forceFill(['disk' => $to->disk, 'path' => $to->path, ...($row instanceof MediaAsset ? ['visibility' => MediaVisibility::Private] : [])])->save();
                    }
                });
            } catch (Throwable $exception) {
                $this->takeBack($copied, $lock);

                throw $exception;
            }

            // The rows name the private copies by now: a public one that would not go is deleted on a later try.
            return $this->deletePublicLeftovers($fresh, ofItsDirectoryToo: $isWhole) && $isWhole;
        } finally {
            $lock->release();
        }
    }

    /**
     * Puts a withdrawn picture back on the public disk, at the address it had,
     * once something may show it again — a moderator restored the hidden post
     * it belongs to (RestorePostAction). The reverse of withdraw(), in the same
     * order: copies first, then moves the rows in one transaction, the asset
     * made public, then deletes the private copies; a failure before the rows
     * move takes the public copies back and leaves everything as it was. The
     * CDN forgets its addresses as well: one opened while it was hidden would
     * go on answering "not found" from its cache. Left as it is when nothing
     * may show it, when it was never withdrawn, or when the purge holds its
     * lock.
     *
     * @return bool whether it is on the public disk now
     */
    public function reinstate(MediaAsset $asset): bool
    {
        $prefix = self::WITHDRAWN_DIRECTORY.'/';
        $lock = $this->purgeLock($asset->id);
        /** @var list<string> $reinstated the public paths the rows name once they have moved */
        $reinstated = [];

        if (! $lock->get()) {
            return false;
        }

        try {
            $fresh = MediaAsset::withTrashed()->with('variants')->find($asset->id);

            if ($fresh === null) {
                return false;
            }

            // Each file: where it is, where it goes back to, and the row that names it. A size alone, where the picture
            // itself was still waiting for a copy to answer.
            $moves = [];

            foreach ([$fresh, ...$fresh->variants] as $row) {
                if ($this->disks->isPrivate($row->disk) && str_starts_with((string) $row->path, $prefix)) {
                    $moves[] = [new MediaLocation($row->disk, $row->path), new MediaLocation($this->disks->publicBeside($row->disk), substr((string) $row->path, strlen($prefix))), $row];
                }
            }

            if ($moves === []) {
                return $fresh->visibility === MediaVisibility::Public;
            }

            if (! $this->referenceChecker->isServedBeyondRemovedPosts($fresh)) {
                return false;
            }

            $copied = [];

            try {
                foreach ($moves as [$from, $to]) {
                    if (($found = $this->found($from)) !== null) {
                        $this->copy($found, $to, MediaVisibility::Public);
                        $copied[] = $to;
                    }
                }

                self::stillHeld($lock);
                DB::transaction(function () use ($moves): void {
                    foreach ($moves as [, $to, $row]) {
                        $row->forceFill(['disk' => $to->disk, 'path' => $to->path, ...($row instanceof MediaAsset ? ['visibility' => MediaVisibility::Public] : [])])->save();
                    }
                });
            } catch (Throwable $exception) {
                $this->takeBack($copied, $lock);

                throw $exception;
            }

            $reinstated = array_column(array_column($moves, 1), 'path');

            try {
                $this->remover->remove(array_column($moves, 0));
            } catch (Throwable $exception) {
                // The rows already name the public copy: a private one left behind is an orphan media:audit finds.
                report($exception);
            }

            return true;
        } finally {
            $lock->release();
            // Out of the lock, which the purge and the sizes wait for: Cloudflare may take its time.
            $this->forgetReinstated($reinstated);
        }
    }

    /**
     * Has the CDN forget the addresses of files put back on the public disk:
     * one opened while they were hidden would go on answering "not found" from
     * its cache. Asked again in the background when it does not answer, and
     * nothing waits for it: the files are back all the same.
     *
     * @param  list<string>  $paths
     */
    private function forgetReinstated(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        try {
            $unforgotten = $this->cdn->forgetOrLater($paths);
        } catch (Throwable $exception) {
            $unforgotten = $exception;
        }

        if ($unforgotten !== null) {
            report($unforgotten);
        }
    }

    /**
     * Deletes the public copies of a picture whose rows already name the
     * private ones: each withdrawn file's public place is its path under the
     * withdrawn directory. Whether every one is gone, and forgotten by the CDN.
     *
     * @param  bool  $ofItsDirectoryToo  whatever else its public directory has: not while a file of it is still to be moved from there
     */
    private function deletePublicLeftovers(MediaAsset $asset, bool $copiesToo = true, bool $ofItsDirectoryToo = true): bool
    {
        $prefix = self::WITHDRAWN_DIRECTORY.'/';
        $withdrawn = array_filter([$asset, ...$asset->variants], fn (MediaAsset|MediaVariant $row): bool => str_starts_with((string) $row->path, $prefix));

        try {
            $this->remover->remove(array_values(array_map(
                fn (MediaAsset|MediaVariant $row): MediaLocation => new MediaLocation($this->disks->publicBeside($row->disk), substr((string) $row->path, strlen($prefix))),
                $withdrawn,
            )), $ofItsDirectoryToo ? $asset : null, isGone: false, copiesToo: $copiesToo);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Where the file is: a store the site has just moved to may have it a
     * moment later than the one before, and one the site's store has lost may
     * be at a copy. Null when it is nowhere.
     *
     * @throws SilentMediaCopyException when a copy that may have it does not answer
     */
    private function found(MediaLocation $file): ?MediaLocation
    {
        $silence = null;

        foreach ($this->disks->everyPlace() as $number => $place) {
            $there = new MediaLocation($place[$this->disks->isPublic($file->disk) ? 0 : 1], $file->path);

            try {
                if ($this->storage->exists($there)) {
                    return $there;
                }
            } catch (Throwable $exception) {
                if ($number === 0) {
                    throw $exception;
                }

                $silence = $exception;
            }
        }

        return $silence === null ? null : throw SilentMediaCopyException::of($file->path, $silence);
    }

    /**
     * A move that took longer than its lock lives may not be the only one any
     * more: another may have moved the rows since they were read.
     */
    private static function stillHeld(Lock $lock): void
    {
        if (! self::isHeld($lock)) {
            throw new RuntimeException('Moving a picture took longer than its lock is held; it is tried again.');
        }
    }

    private static function isHeld(Lock $lock): bool
    {
        return ! $lock instanceof DatabaseLock || $lock->isOwnedByCurrentProcess();
    }

    /**
     * Deletes the copies of a move that came to nothing — but one a row names
     * by now is another move's, which finished meanwhile. Once the lock is no
     * longer held another move may be about to name them, and is told by
     * nothing: they stay, as orphans media:audit finds (MediaOrphanScanner).
     *
     * @param  list<MediaLocation>  $copied
     */
    private function takeBack(array $copied, Lock $lock): void
    {
        foreach ($copied as $location) {
            try {
                if (! self::isHeld($lock)) {
                    return;
                }

                $names = $this->disks->namesOf($location->disk);
                $named = MediaAsset::withTrashed()->whereIn('disk', $names)->where('path', $location->path)->exists()
                    || MediaVariant::query()->whereIn('disk', $names)->where('path', $location->path)->exists();

                if (! $named) {
                    $this->storage->deleteIfExists($location);
                }
            } catch (Throwable) {
                // The copy stays behind, unnamed: media:audit finds it as an orphan (MediaOrphanScanner).
            }
        }
    }

    /** A file copied from one disk to another, through a local file: the storage writes from a path. */
    private function copy(MediaLocation $from, MediaLocation $to, MediaVisibility $visibility = MediaVisibility::Private): void
    {
        $local = tempnam(sys_get_temp_dir(), 'rg-withdraw-');

        if ($local === false) {
            throw new RuntimeException('Could not make a temporary file to move a media file through.');
        }

        try {
            $this->storage->copyToFile($from, $local);
            $this->storage->putFile($to, $local, $visibility);
        } finally {
            @unlink($local);
        }
    }

    /**
     * Deletes a physical file that has no matching MediaAsset/MediaVariant
     * row at all (a true physical orphan, found by MediaOrphanScanner) — no
     * DB row is involved by definition, so there's nothing else to do.
     */
    public function purgeOrphanFile(MediaLocation $location): void
    {
        $this->storage->deleteIfExists($location);
    }

    private function purgeLock(int $assetId): Lock
    {
        return self::assetFilesLock($assetId);
    }

    /**
     * The per-asset lock under which an asset's files are moved or deleted:
     * purge(), withdraw() and reinstate() each make one non-blocking attempt
     * at it, and MediaVariantWriter holds it while it reads where the asset
     * is and writes a variant there — so a withdrawal never runs between the
     * two and leaves the new file on the public disk, a reinstatement never
     * leaves it on the private one. A move that finds it held is tried again
     * by its caller, as one that finds a purge running is.
     *
     * Same Cache::store('database')/LockProvider pattern as
     * MediaVariantWriter::variantWriteLock() — see that class's docblock for
     * why `database`, not Redis or config('cache.default').
     */
    public static function assetFilesLock(int $assetId): Lock
    {
        $store = Cache::store('database')->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The "database" cache store does not support locks.');
        }

        $seconds = (int) config('media.lifecycle.purge_lock.ttl_seconds');
        $disks = app(MediaDisks::class);

        // A video and its renditions go to a cloud service and back over the network, one at a time; and are deleted there.
        $isRemote = array_any($disks->everyPlace(), fn (array $place): bool => $disks->isACloudPlace($place[0]));

        return $store->lock("media-purge:{$assetId}", $isRemote ? max($seconds, self::CLOUD_LOCK_SECONDS) : $seconds);
    }
}
