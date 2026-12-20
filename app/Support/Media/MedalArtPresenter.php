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

        $variant = self::variant($asset, self::wanted($size));

        return $variant === null
            ? $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility)
            : $this->resolver->publicUrlOrNull(new MediaLocation($variant->disk, $variant->path), $asset->visibility);
    }

    /**
     * The AVIF copy of the square url() reads, for a <source type="image/avif">
     * before it: null while url() reads the upload itself, and for a square
     * whose copy was not made or not kept.
     */
    public function avifUrl(?MediaAsset $asset, int $size = 96): ?string
    {
        $wanted = self::wanted($size);

        if ($asset === null || self::variant($asset, $wanted) === null) {
            return null;
        }

        $copy = self::variant($asset, $wanted->avif());

        return $copy === null ? null : $this->resolver->publicUrlOrNull(new MediaLocation($copy->disk, $copy->path), $asset->visibility);
    }

    private static function wanted(int $size): MediaVariantName
    {
        return $size <= 48 ? MediaVariantName::Medal96 : MediaVariantName::Medal192;
    }

    private static function variant(MediaAsset $asset, ?MediaVariantName $name): ?MediaVariant
    {
        return $name !== null && $asset->relationLoaded('variants')
            ? $asset->variants->first(fn (MediaVariant $variant): bool => $variant->name === $name)
            : null;
    }
}
