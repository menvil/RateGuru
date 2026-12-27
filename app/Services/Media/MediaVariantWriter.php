<?php

namespace App\Services\Media;

use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaVariant;
use App\Support\Media\MediaAssetMetadata;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Generates one variant and persists it (file + row). No atomic move
 * primitive exists on MediaStorage, so ordering is best-effort, not
 * transactional: generate/encode/validate fully in memory first (the
 * failure-prone part), then write the file, then upsert the row.
 *
 * The write/upsert/cleanup sequence for a given (asset, variant name) runs
 * behind a lock (config('media.variant_lock')) — without it, two workers
 * regenerating the same variant concurrently (e.g. a queued retry racing a
 * manual `media:generate-variants --force` run) could interleave: worker
 * A's file write, worker B's file write + successful DB commit, then worker
 * A's DB failure triggering a cleanup that deletes the file B just
 * committed a row for. The lock makes the two attempts fully sequential
 * instead of merely reducing the race window.
 *
 * The lock is explicitly pinned to the `database` cache store rather than
 * using whatever config('cache.default') happens to be (`file` in this
 * app's .env). A `file`-store lock is only a real mutex for processes that
 * share one local filesystem — true today (each deployment target is a
 * single server), but silently wrong the moment a target is ever split
 * across multiple app servers. The `database` store uses this app's one
 * shared Postgres connection instead, which every process already depends
 * on regardless of server topology, so it holds the same guarantee whether
 * or not that ever changes. It costs nothing extra to set up: the `cache`
 * and `cache_locks` tables are part of the base migration set already
 * present in every environment. (Not Redis — see AGENTS.md's "forbidden
 * without a separate task" list.)
 *
 * A variant made again is another file unless it came out byte for byte the
 * same (MediaVariantPathGenerator): the previous one stays the one the row
 * names until the row is updated, so a DB failure deletes the new file, and a
 * success deletes the previous one, which nothing claims any more. Made the
 * same, it is written to where it is, and a DB failure leaves it there: the
 * row names it.
 *
 * A lighter copy — an AVIF copy of a WebP variant — is weighed against the
 * variant it copies and kept only when it comes out smaller: otherwise
 * nothing is written, a copy kept before is removed under the same lock, and
 * pages serve the WebP. The asset's metadata records each copy not kept
 * (NOT_KEPT), so "missing" stops meaning it: it is weighed again only when
 * asked to regenerate. A copy the processor fails to make is recorded the
 * same way and logged: the upload keeps its WebP instead of failing. Without
 * the variant it copies there is nothing to weigh it against, so it is not
 * made until that variant is.
 */
final class MediaVariantWriter
{
    /** The asset metadata key listing the lighter copies weighed and not kept, by variant name. */
    public const string NOT_KEPT = 'variants_not_kept';

    public function __construct(
        private readonly ImageVariantProcessor $processor,
        private readonly MediaVariantPathGenerator $pathGenerator,
        private readonly MediaStorage $storage,
        private readonly MediaDisks $disks,
        private readonly MediaRemover $remover,
    ) {}

    /**
     * $sourceMimeType is what $masterBytes are when they are not the asset's
     * own file — a video's poster frame, a PNG, for an asset whose mime type
     * is video/mp4. Null for a lighter copy not kept (see above), or one the
     * processor failed to make, which is recorded and logged the same way.
     */
    public function write(MediaAsset $asset, string $masterBytes, MediaVariantSpecification $specification, ?string $sourceMimeType = null): ?MediaVariant
    {
        $copied = null;

        if ($specification->alternativeOf !== null) {
            $copied = MediaVariant::query()
                ->where('media_asset_id', $asset->id)
                ->where('name', $specification->alternativeOf)
                ->first();

            if ($copied === null) {
                return null;
            }
        }

        try {
            $generated = $this->processor->generate($masterBytes, $sourceMimeType ?? $asset->mime_type, $specification);
        } catch (Throwable $exception) {
            if ($copied === null) {
                throw $exception;
            }

            // A copy is worth less than the upload it belongs to: a libavif
            // that fails on this picture leaves it with its WebP, recorded
            // like a copy that came out too large, rather than failing the
            // job that makes the rest — and retrying it, again and again.
            Log::warning('MediaVariantWriter: a lighter copy could not be made; the variant it copies is served.', [
                'media_asset_id' => $asset->id,
                'variant' => $specification->name->value,
                'exception_class' => $exception::class,
            ]);
            $this->discard($asset, $specification->name);

            return null;
        }

        if ($copied !== null && $generated->byteSize >= $copied->byte_size) {
            $this->discard($asset, $specification->name);

            return null;
        }

        return $this->persist(
            $asset,
            $specification->name,
            $generated->extension,
            fn (MediaLocation $location, MediaVisibility $visibility) => $this->storage->putContents($location, $generated->bytes, $visibility),
            [
                'mime_type' => $generated->mimeType,
                'extension' => $generated->extension,
                'byte_size' => $generated->byteSize,
                'checksum_sha256' => hash('sha256', $generated->bytes),
                'width' => $generated->width,
                'height' => $generated->height,
            ],
            // Kept now, perhaps after a run that did not keep it: the mark
            // goes in the same critical section as the row, decided from the
            // metadata as it is then — another run may have marked it since
            // this asset was loaded. A copy never marked writes nothing.
            $copied === null ? null : fn () => MediaAssetMetadata::change((int) $asset->id, fn (array $metadata): ?array => self::withNotKept($metadata, $specification->name, false)),
        );
    }

    /**
     * The lighter copies weighed for this asset and not kept, by variant name.
     *
     * @return list<string>
     */
    public static function notKept(MediaAsset $asset): array
    {
        $names = ($asset->metadata ?? [])[self::NOT_KEPT] ?? [];

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }

    /**
     * Persists a variant a tool already produced as a local file — a video
     * rendition ffmpeg wrote, too large to hold in memory — under the same
     * lock, path and failure cleanup as write(). The file is streamed to
     * storage; the caller owns the local file and removes it.
     */
    public function writeFile(MediaAsset $asset, MediaVariantName $name, ProducedMediaFile $file): MediaVariant
    {
        return $this->persist(
            $asset,
            $name,
            $file->extension,
            fn (MediaLocation $location, MediaVisibility $visibility) => $this->storage->putFile($location, $file->localPath, $visibility),
            [
                'mime_type' => $file->mimeType,
                'extension' => $file->extension,
                'byte_size' => $file->byteSize,
                'checksum_sha256' => hash_file('sha256', $file->localPath) ?: throw new RuntimeException('A produced media file could not be read.'),
                'width' => $file->width,
                'height' => $file->height,
                'duration_ms' => $file->durationMs,
            ],
        );
    }

    /**
     * The write/upsert/cleanup sequence both kinds of variant share.
     *
     * The asset's disk, path and visibility are read again under the lock,
     * not taken from the copy the caller loaded: making variants takes a
     * while — a backfill holds its page of assets for minutes — and a
     * moderator may meanwhile have withdrawn the picture to the private disk
     * or put it back (MediaLifecycleService). A variant written where the
     * asset used to be would sit on the wrong disk: public while the picture
     * is withdrawn, or named by a row the page cannot serve once it is back.
     * The read, the file and the row happen under the asset's files lock
     * (MediaLifecycleService::assetFilesLock()), which a withdrawal or a
     * reinstatement takes too: neither can move the asset between them.
     *
     * @param  Closure(MediaLocation, MediaVisibility): void  $store
     * @param  array{checksum_sha256: string, ...<string, mixed>}  $attributes
     * @param  (Closure(): mixed)|null  $whileHeld  run once the row is written, before either lock is let go
     */
    private function persist(MediaAsset $asset, MediaVariantName $name, string $extension, Closure $store, array $attributes, ?Closure $whileHeld = null): MediaVariant
    {
        return $this->underLocks($asset, $name, function () use ($asset, $name, $extension, $store, $attributes, $whileHeld): MediaVariant {
            // Gone, for a writer that began before an administrator erased it: no file of it is written again.
            $current = MediaAsset::withTrashed()->select(['id', 'disk', 'path', 'visibility'])->whereNotIn('id', MediaErasure::query()->select('media_asset_id'))->findOrFail($asset->id);
            $path = $this->pathGenerator->generate($current, $name, $extension, $attributes['checksum_sha256']);
            $location = new MediaLocation($current->disk, $path);

            $previous = MediaVariant::query()
                ->where('media_asset_id', $asset->id)
                ->where('name', $name)
                ->first();
            $moved = $previous !== null && ! $this->disks->isOneFile(new MediaLocation($previous->disk, $previous->path), $location);

            if ($previous !== null && ! $moved) {
                // Unknown while its file is being replaced: should the row not follow, it names no fingerprint rather
                // than the old file's, and media:record-checksums reads the one that is there.
                MediaVariant::query()->whereKey($previous->id)->toBase()->update(['checksum_sha256' => null]);
            }

            $store($location, $current->visibility);

            try {
                $variant = MediaVariant::query()->updateOrCreate(
                    ['media_asset_id' => $asset->id, 'name' => $name],
                    ['disk' => $current->disk, 'path' => $path, ...$attributes],
                );
            } catch (Throwable $exception) {
                if ($previous === null || $moved) {
                    $this->deleteQuietly($location);
                }

                throw $exception;
            }

            if ($moved) {
                // From the copies too, unless they hold the new one by the same name.
                $this->deleteQuietly(new MediaLocation($previous->disk, $previous->path), fromCopiesToo: $previous->path !== $path);
            }

            if ($whileHeld !== null) {
                $whileHeld();
            }

            return $variant;
        });
    }

    /**
     * A lighter copy not kept: the row and file of one kept before go, and
     * the asset records it as weighed, all under the locks a write of it
     * takes — so a write that keeps it, before or after, never ends with the
     * row there and the mark saying otherwise.
     *
     * The file goes before its row: a file that will not go keeps the row,
     * which a withdrawal of the asset still finds and takes back, and the
     * copy stays as it was, unmarked, for the next regeneration to weigh
     * again. A row gone with its file still served would leave nothing to
     * take that file back by.
     */
    private function discard(MediaAsset $asset, MediaVariantName $name): void
    {
        $this->underLocks($asset, $name, function () use ($asset, $name): void {
            $previous = MediaVariant::query()
                ->where('media_asset_id', $asset->id)
                ->where('name', $name)
                ->first();

            if ($previous !== null) {
                $location = new MediaLocation($previous->disk, $previous->path);
                $claimedElsewhere = MediaVariant::query()
                    ->where('disk', $location->disk)
                    ->where('path', $location->path)
                    ->whereKeyNot($previous->getKey())
                    ->exists();

                try {
                    if (! $claimedElsewhere) {
                        $this->storage->deleteIfExists($location);
                    }
                } catch (Throwable $cleanupException) {
                    report($cleanupException);

                    return;
                }

                $previous->delete();
            }

            MediaAssetMetadata::change((int) $asset->id, fn (array $metadata): ?array => self::withNotKept($metadata, $name, true));
        });
    }

    /**
     * Runs $work holding the variant's write lock, then the asset's files
     * lock, both waited for up to config('media.variant_lock.wait_seconds').
     * Always in that order, and nothing takes them the other way round: a
     * withdrawal or a purge takes the files lock alone.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    private function underLocks(MediaAsset $asset, MediaVariantName $name, Closure $work): mixed
    {
        $wait = (int) config('media.variant_lock.wait_seconds');

        return $this->variantWriteLock($asset, $name)->block(
            $wait,
            fn (): mixed => MediaLifecycleService::assetFilesLock((int) $asset->id)->block($wait, $work),
        );
    }

    /**
     * The metadata with $name listed among the copies not kept, or not; null
     * when it already is as asked, so nothing is written.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>|null
     */
    private static function withNotKept(array $metadata, MediaVariantName $name, bool $listed): ?array
    {
        $names = is_array($metadata[self::NOT_KEPT] ?? null) ? array_values($metadata[self::NOT_KEPT]) : [];

        if (in_array($name->value, $names, true) === $listed) {
            return null;
        }

        $names = $listed ? [...$names, $name->value] : array_values(array_diff($names, [$name->value]));

        if ($names === []) {
            unset($metadata[self::NOT_KEPT]);

            return $metadata;
        }

        return [...$metadata, self::NOT_KEPT => $names];
    }

    /**
     * `Cache::store('database')` is typed as the generic
     * Illuminate\Contracts\Cache\Repository, which doesn't declare lock() —
     * only the underlying Store does, for stores that support it
     * (LockProvider). Going through getStore() and narrowing with instanceof
     * is the same pattern Repository::funnel() itself uses internally.
     */
    private function variantWriteLock(MediaAsset $asset, MediaVariantName $name): Lock
    {
        $store = Cache::store('database')->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The "database" cache store does not support locks.');
        }

        return $store->lock("media-variant-write:{$asset->id}:{$name->value}", (int) config('media.variant_lock.ttl_seconds'));
    }

    /**
     * Best-effort, same shape as StoredMediaCleaner::deleteIfUnclaimed():
     * skips deletion when another MediaVariant row now claims this exact
     * (disk, path). The write lock above already makes a same-key race
     * against another write() call impossible; this check is a second,
     * cheap layer of defense for anything the lock doesn't cover (e.g. a
     * lock TTL elapsing under an abnormally slow write, or the row being
     * created through some other path entirely) — belt and suspenders, not
     * the primary guard.
     */
    private function deleteQuietly(MediaLocation $location, bool $fromCopiesToo = false): void
    {
        try {
            $claimed = MediaVariant::query()
                ->whereIn('disk', $this->disks->namesOf($location->disk))
                ->where('path', $location->path)
                ->exists();

            if ($claimed) {
                return;
            }

            $fromCopiesToo ? $this->remover->remove([$location]) : $this->storage->delete($location);
        } catch (Throwable $cleanupException) {
            report($cleanupException);
        }
    }
}
