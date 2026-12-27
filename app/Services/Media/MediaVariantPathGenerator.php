<?php

namespace App\Services\Media;

use App\Enums\MediaVariantName;
use App\Models\MediaAsset;

/**
 * Where a variant's file goes: beside its asset's own, under the variant's
 * name and the first of its fingerprint. Another content is another address,
 * so no file is ever written over with a different one: a CDN and a browser
 * may keep what they were given, and a copy of the storage never has to ask
 * whether a file it holds has changed. The same content made again lands on
 * the same address.
 */
final class MediaVariantPathGenerator
{
    /** Enough of the SHA-256 to tell the makings of one variant of one asset apart. */
    private const int FINGERPRINT_LENGTH = 12;

    public function generate(MediaAsset $asset, MediaVariantName $name, string $extension, string $sha256): string
    {
        $directory = preg_replace('/\.[^.\/]+$/', '', $asset->path);

        return "{$directory}/{$name->value}-".self::shortened($sha256).".{$extension}";
    }

    public static function shortened(string $sha256): string
    {
        return substr($sha256, 0, self::FINGERPRINT_LENGTH);
    }
}
