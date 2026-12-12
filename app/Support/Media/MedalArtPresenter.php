<?php

namespace App\Support\Media;

use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaUrlResolver;

/**
 * Where a medal's picture is read from (docs/architecture/engagement.md,
 * "Medals"): its 96 square for a small one, its 192 square for a larger one —
 * twice the size drawn, for a screen that draws two pixels to one — made after
 * the upload, or the upload itself until they are; null for none, where the
 * placeholder is drawn instead.
 * Never lazy-loads `variants`: a caller that did not eager-load them gets the
 * upload.
 */
final readonly class MedalArtPresenter
{
    public function __construct(private MediaUrlResolver $resolver) {}

    /** @param  int  $size  the size it is drawn at, in pixels: 48 and under from the 96 square, larger from the 192 */
    public function url(?MediaAsset $asset, int $size = 96): ?string
    {
        if ($asset === null) {
            return null;
        }

        $wanted = $size <= 48 ? MediaVariantName::Medal96 : MediaVariantName::Medal192;
        $variant = $asset->relationLoaded('variants')
            ? $asset->variants->first(fn (MediaVariant $variant): bool => $variant->name === $wanted)
            : null;

        return $variant === null
            ? $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility)
            : $this->resolver->publicUrlOrNull(new MediaLocation($variant->disk, $variant->path), $asset->visibility);
    }
}
