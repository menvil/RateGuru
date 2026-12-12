<?php

namespace App\Support\Media;

use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaUrlResolver;

/**
 * Where a medal's picture is read from (docs/architecture/engagement.md,
 * "Medals"): its 192 square, made after the upload — or the upload itself
 * until it is — and null for none, where the placeholder is drawn instead.
 * Never lazy-loads `variants`: a caller that did not eager-load them gets the
 * upload.
 */
final readonly class MedalArtPresenter
{
    public function __construct(private MediaUrlResolver $resolver) {}

    public function url(?MediaAsset $asset): ?string
    {
        if ($asset === null) {
            return null;
        }

        $variant = $asset->relationLoaded('variants')
            ? $asset->variants->first(fn (MediaVariant $variant): bool => $variant->name === MediaVariantName::Medal192)
            : null;

        return $variant === null
            ? $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility)
            : $this->resolver->publicUrlOrNull(new MediaLocation($variant->disk, $variant->path), $asset->visibility);
    }
}
