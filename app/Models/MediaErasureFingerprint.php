<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A SHA-256 an erased picture or video was given out by: of the upload, of
 * the stored file, or of one of its sizes.
 *
 * @property int $id
 * @property int $media_erasure_id
 * @property string $sha256
 */
class MediaErasureFingerprint extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * Whether a file with one of these fingerprints was erased for good, so
     * that it is not taken again.
     *
     * @param  list<string|null>  $fingerprints
     */
    public static function isErased(array $fingerprints): bool
    {
        return self::query()->whereIn('sha256', array_values(array_filter($fingerprints)))->exists();
    }
}
