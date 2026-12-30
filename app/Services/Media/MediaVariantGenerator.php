<?php

namespace App\Services\Media;

use App\Enums\MediaStatus;
use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\Exceptions\MediaStorageException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Generates every *missing* variant for one MediaAsset by default — a spec
 * whose row and physical file both already exist is left untouched. Plain
 * service (not a job) so both GenerateMediaVariantsJob and demo seeders can
 * call the same logic — seeders synchronously, real uploads via the queued
 * job. For a brand-new asset (the common case for both of those call sites)
 * nothing exists yet, so "missing" is simply "everything", making this the
 * same as full generation for them at the cost of one cheap extra query.
 * Pass $force to bypass the skip-if-already-generated check and rewrite
 * every applicable spec regardless (used by `media:generate-variants
 * --force`). A failure on any one spec propagates immediately rather than
 * being caught and skipped: updateOrCreate() makes redoing already-succeeded
 * specs on retry a safe, idempotent no-op, so failing the whole call is a
 * simple, deliberate tradeoff over partial-success bookkeeping.
 *
 * A lighter copy (an AVIF) weighed before and not kept, because it came out
 * no smaller than the variant it copies, is not missing: it is weighed again
 * only with $force (MediaVariantWriter::NOT_KEPT).
 */
final class MediaVariantGenerator
{
    /** The pictures copies are made of. */
    public const array RASTER_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly MediaVariantSpecificationRegistry $registry,
        private readonly MediaVariantWriter $writer,
        private readonly MediaStorage $storage,
    ) {}

    public function generateAll(MediaAsset $asset, ?MediaVariantName $only = null, bool $force = false): void
    {
        $specifications = $this->pending($asset, $only, $force);

        if ($specifications === []) {
            return;
        }

        // Deferred until here — opening and reading the (potentially large)
        // master image is wasted I/O when every applicable spec already
        // exists and is valid, which is the common case for a recovery
        // command run repeatedly.
        $masterBytes = $this->readMasterBytes($asset);

        foreach ($specifications as $specification) {
            try {
                $this->writer->write($asset, $masterBytes, $specification);
            } catch (Throwable $exception) {
                Log::error('MediaVariantGenerator: variant generation failed.', [
                    'media_asset_id' => $asset->id,
                    'variant' => $specification->name->value,
                    'exception_class' => $exception::class,
                ]);

                throw $exception;
            }
        }
    }

    /**
     * The specs generateAll() would make for the asset without $force: none
     * for an asset it never makes variants for. Reads the loaded `variants`
     * when they are, and checks each one's file.
     *
     * @return list<MediaVariantSpecification>
     */
    public function missing(MediaAsset $asset, ?MediaVariantName $only = null): array
    {
        return $this->pending($asset, $only, force: false);
    }

    /**
     * @return list<MediaVariantSpecification>
     */
    private function pending(MediaAsset $asset, ?MediaVariantName $only, bool $force): array
    {
        if ($asset->trashed() || $asset->status !== MediaStatus::Ready) {
            return [];
        }

        if (! in_array($asset->mime_type, self::RASTER_MIME_TYPES, true)) {
            return [];
        }

        $existingByName = $asset->relationLoaded('variants')
            ? $asset->variants
            : MediaVariant::query()->where('media_asset_id', $asset->id)->get();
        $existingByName = MediaVariant::byName($existingByName);
        $notKept = MediaVariantWriter::notKept($asset);

        $specifications = [];
        $registered = $this->registry->for($asset->kind);
        // A copy asked for alone (an AVIF) is written from its base variant's file: a base not made yet is made
        // first — listed before every copy — rather than the copy silently not being made.
        $base = $only === null ? null : collect($registered)->first(fn (MediaVariantSpecification $specification): bool => $specification->name === $only)?->alternativeOf;

        foreach ($registered as $specification) {
            if ($only !== null && $specification->name !== $only) {
                if ($specification->name !== $base || $this->isAlreadyGenerated($existingByName, $specification)) {
                    continue;
                }

                $specifications[] = $specification;

                continue;
            }

            // Cover/CoverSquare specs are skipped when the source is too
            // small to crop-to-fill without upscaling — Contain specs always
            // generate, capped at the source's own size when smaller than
            // the bounds, never upscaled.
            if ($specification->wouldUpscale($asset->width, $asset->height)) {
                continue;
            }

            if (! $force && (in_array($specification->name->value, $notKept, true) || $this->isAlreadyGenerated($existingByName, $specification))) {
                continue;
            }

            $specifications[] = $specification;
        }

        return $specifications;
    }

    /**
     * @param  Collection<string, MediaVariant>  $existingByName
     */
    private function isAlreadyGenerated(Collection $existingByName, MediaVariantSpecification $specification): bool
    {
        $existing = $existingByName->get($specification->name->value);

        if ($existing === null) {
            return false;
        }

        return $this->storage->exists(new MediaLocation($existing->disk, $existing->path));
    }

    private function readMasterBytes(MediaAsset $asset): string
    {
        try {
            $master = new MediaLocation($asset->disk, $asset->path);
            $stream = $this->storage->readStream($master);

            try {
                $contents = stream_get_contents($stream);
            } finally {
                fclose($stream);
            }

            // A read that breaks off ends like a whole one: variants would be made of a part of the picture.
            if ($contents === false || strlen($contents) !== $this->storage->size($master)) {
                throw MediaStorageException::couldNotReadStream($asset->disk, $asset->path);
            }

            return $contents;
        } catch (Throwable $exception) {
            Log::error('MediaVariantGenerator: master image missing or unreadable.', [
                'media_asset_id' => $asset->id,
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }
    }
}
