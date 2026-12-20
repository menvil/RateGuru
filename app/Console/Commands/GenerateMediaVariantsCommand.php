<?php

namespace App\Console\Commands;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Services\Media\AvifEncoding;
use App\Services\Media\MediaVariantGenerator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateMediaVariantsCommand extends Command
{
    private const int MAX_CHUNK_SIZE = 1000;

    protected $signature = 'media:generate-variants
        {--asset= : Only process the MediaAsset with this id}
        {--kind= : Only process assets of this kind (post_image, avatar or medal)}
        {--variant= : Only process this specific variant name (e.g. open_graph, post_feed_960_avif)}
        {--missing-only : Only process assets missing at least one applicable variant (default)}
        {--force : Regenerate every matching asset\'s variants, even ones that already exist}
        {--chunk=200 : Number of assets to load per chunk}';

    protected $description = 'Generate responsive media variants for post image, avatar and medal assets.';

    public function handle(MediaVariantGenerator $generator, AvifEncoding $avif): int
    {
        $force = (bool) $this->option('force');
        $missingOnly = (bool) $this->option('missing-only');

        if ($force && $missingOnly) {
            $this->error('--force and --missing-only are mutually exclusive.');

            return self::FAILURE;
        }

        $variantFilter = $this->variantFilter();

        if ($variantFilter === false) {
            return self::FAILURE;
        }

        // Not an error: the copies are never made here, and pages serve the
        // WebP (MediaVariantSpecificationRegistry).
        if (in_array($variantFilter, self::avifNames(), true) && ! $avif->available()) {
            $this->warn('This PHP\'s GD cannot write AVIF: no AVIF copy is made, and pages serve WebP alone.');
        }

        $query = MediaAsset::query()
            ->with('variants')
            ->where('status', MediaStatus::Ready->value)
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp']);

        if (! $this->applyAssetFilter($query) || ! $this->applyKindFilter($query)) {
            return self::FAILURE;
        }

        $chunkSize = $this->chunkSize();
        $totalCandidates = (clone $query)->count();
        $progress = $totalCandidates > 0 ? $this->output->createProgressBar($totalCandidates) : null;
        $progress?->start();

        $processed = 0;
        $generated = 0;
        $failures = 0;

        $query->orderBy('id')->chunkById($chunkSize, function ($assets) use (&$processed, &$generated, &$failures, $progress, $generator, $force, $variantFilter): void {
            foreach ($assets as $asset) {
                $progress?->advance();

                // The check is part of the asset's own attempt: one asset it
                // fails on is that asset's failure, never the end of the run,
                // and counts among the candidates the summary names.
                $counted = false;

                try {
                    if (! $force && $generator->missing($asset, $variantFilter) === []) {
                        continue;
                    }

                    $processed++;
                    $counted = true;
                    $generator->generateAll($asset, $variantFilter, force: $force);
                    $generated++;
                } catch (Throwable $exception) {
                    $failures++;

                    if (! $counted) {
                        $processed++;
                    }

                    Log::error('Failed to generate media variants.', [
                        'media_asset_id' => $asset->id,
                        'exception' => $exception,
                    ]);

                    $this->error("Failed to generate variants for media asset {$asset->id}: {$exception->getMessage()}");
                }
            }
        });

        if ($progress !== null) {
            $progress->finish();
            $this->newLine();
        }

        $this->info("Generated variants for {$generated} of {$processed} candidate media assets.");

        if ($failures > 0) {
            $this->error("Failed to generate variants for {$failures} media assets.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  Builder<MediaAsset>  $query
     */
    private function applyAssetFilter(Builder $query): bool
    {
        $rawAssetId = $this->option('asset');

        if ($rawAssetId === null) {
            return true;
        }

        $assetId = filter_var($rawAssetId, FILTER_VALIDATE_INT);

        if ($assetId === false) {
            $this->error("Invalid --asset value: [{$rawAssetId}].");

            return false;
        }

        $query->whereKey($assetId);

        return true;
    }

    /**
     * @param  Builder<MediaAsset>  $query
     */
    private function applyKindFilter(Builder $query): bool
    {
        $rawKind = $this->option('kind');

        if ($rawKind === null) {
            return true;
        }

        $kind = MediaKind::tryFrom($rawKind);

        if ($kind === null) {
            $this->error("Invalid --kind value: [{$rawKind}].");

            return false;
        }

        $query->where('kind', $kind->value);

        return true;
    }

    /**
     * The AVIF copies, which only a PHP whose GD can write AVIF makes.
     *
     * @return list<MediaVariantName>
     */
    private static function avifNames(): array
    {
        return array_values(array_filter(array_map(fn (MediaVariantName $name): ?MediaVariantName => $name->avif(), MediaVariantName::cases())));
    }

    /**
     * @return MediaVariantName|null|false false signals an invalid option value (already reported to the user)
     */
    private function variantFilter(): MediaVariantName|null|false
    {
        $rawVariant = $this->option('variant');

        if ($rawVariant === null) {
            return null;
        }

        $variant = MediaVariantName::tryFrom($rawVariant);

        if ($variant === null) {
            $this->error("Invalid --variant value: [{$rawVariant}].");

            return false;
        }

        return $variant;
    }

    private function chunkSize(): int
    {
        $rawChunkSize = $this->option('chunk');
        $chunkSize = filter_var($rawChunkSize, FILTER_VALIDATE_INT);

        if ($chunkSize === false || $chunkSize < 1) {
            $this->warn('Invalid chunk size provided; using 1.');

            return 1;
        }

        if ($chunkSize > self::MAX_CHUNK_SIZE) {
            $this->warn('Chunk size exceeds maximum; using '.self::MAX_CHUNK_SIZE.'.');

            return self::MAX_CHUNK_SIZE;
        }

        return $chunkSize;
    }
}
