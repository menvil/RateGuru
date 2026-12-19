<?php

namespace App\Services\Media;

use App\Enums\MediaKind;
use App\Enums\MediaResizeMode;
use App\Enums\MediaVariantName;

/**
 * The single source of truth for which variants exist per MediaKind and
 * what each one looks like. Dimensions/quality are fixed architectural
 * values, not environment-tunable config.
 *
 * The variants a page shows are WebP, whatever the upload was: a 1280-wide
 * photo uploaded as PNG made a 1 MB feed variant, where WebP at the same
 * quality is under a tenth of that, and keeps transparency. The Open Graph
 * crop stays JPEG, the one format every link-preview crawler reads.
 *
 * Each display variant also has an AVIF copy, of the same size, where this
 * PHP's GD can write AVIF (AvifEncoding): listed after every other variant,
 * so the WebP it is weighed against is made first. Where GD cannot, the
 * copies are not listed at all, and nothing ever counts them as missing.
 */
final class MediaVariantSpecificationRegistry
{
    private const int QUALITY = 82;

    /**
     * AVIF's quality, on GD's 0-100 scale. Picked by measuring real photos
     * against their WebP at 82: at 52 the AVIF's SSIM came out the same on
     * average (from 0.004 under to 0.005 over) at 67-88% of the WebP's
     * bytes; at 50 it fell below the WebP's on most photos, and at 55 the
     * copies grew to 71-95%. A copy no smaller than its WebP is not kept.
     */
    private const int AVIF_QUALITY = 52;

    private const string DISPLAY_MIME_TYPE = 'image/webp';

    public function __construct(private readonly AvifEncoding $avif = new AvifEncoding) {}

    /**
     * @return list<MediaVariantSpecification>
     */
    public function for(MediaKind $kind): array
    {
        $specifications = match ($kind) {
            MediaKind::PostImage => [
                new MediaVariantSpecification(MediaVariantName::PostFeed640, 640, 1280, MediaResizeMode::Contain, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
                // Its height cap follows the feed sizes' own: 640 wider than the width.
                new MediaVariantSpecification(MediaVariantName::PostFeed960, 960, 1600, MediaResizeMode::Contain, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
                new MediaVariantSpecification(MediaVariantName::PostFeed1280, 1280, 1920, MediaResizeMode::Contain, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
                new MediaVariantSpecification(MediaVariantName::PostDetail1920, 1920, 2400, MediaResizeMode::Contain, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
                new MediaVariantSpecification(MediaVariantName::OpenGraph, 1200, 630, MediaResizeMode::Cover, self::QUALITY, outputMimeType: 'image/jpeg'),
            ],
            MediaKind::Avatar => [
                new MediaVariantSpecification(MediaVariantName::Avatar128, 128, 128, MediaResizeMode::CoverSquare, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
                new MediaVariantSpecification(MediaVariantName::Avatar256, 256, 256, MediaResizeMode::CoverSquare, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
            ],
            MediaKind::Medal => [
                new MediaVariantSpecification(MediaVariantName::Medal96, 96, 96, MediaResizeMode::CoverSquare, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
                new MediaVariantSpecification(MediaVariantName::Medal192, 192, 192, MediaResizeMode::CoverSquare, self::QUALITY, outputMimeType: self::DISPLAY_MIME_TYPE),
            ],
        };

        return $this->avif->available() ? [...$specifications, ...self::avifCopies($specifications)] : $specifications;
    }

    /**
     * An AVIF copy of each display variant, at its size: never of the Open
     * Graph crop, which a crawler reads.
     *
     * @param  list<MediaVariantSpecification>  $specifications
     * @return list<MediaVariantSpecification>
     */
    private static function avifCopies(array $specifications): array
    {
        $copies = [];

        foreach ($specifications as $specification) {
            $name = $specification->name->avif();

            if ($name === null || $specification->outputMimeType !== self::DISPLAY_MIME_TYPE) {
                continue;
            }

            $copies[] = new MediaVariantSpecification(
                $name,
                $specification->maxWidth,
                $specification->maxHeight,
                $specification->mode,
                self::AVIF_QUALITY,
                outputMimeType: 'image/avif',
                alternativeOf: $specification->name,
            );
        }

        return $copies;
    }
}
