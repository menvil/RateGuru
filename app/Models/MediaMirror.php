<?php

namespace App\Models;

use App\Enums\MediaStoreProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * How a copy of the site's media stands, at one of the stores beside the one
 * the site keeps it at (App\Services\Media\MediaMirroring).
 *
 * @property int $id
 * @property MediaStoreProvider $provider
 * @property CarbonImmutable|null $followed_until whatever a row changed before this is there; null until it was compared whole
 * @property CarbonImmutable|null $checked_at
 * @property int $files
 * @property int $missing
 * @property string|null $problem
 * @property CarbonImmutable|null $complete_at
 * @property CarbonImmutable|null $told_at
 * @property CarbonImmutable $created_at
 */
class MediaMirror extends Model
{
    /** Longer than a night's check and the one after it take to find a copy whole again. */
    public const int LONG_AGO_HOURS = 48;

    /** Still not whole after so long, it is told again: what is wrong by then may be another thing. */
    public const int TELL_AGAIN_AFTER_DAYS = 7;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider' => MediaStoreProvider::class,
            'followed_until' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
            'files' => 'integer',
            'missing' => 'integer',
            'complete_at' => 'immutable_datetime',
            'told_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** Not whole for so long that somebody has to look. */
    public function isLongIncomplete(): bool
    {
        return ($this->complete_at ?? $this->created_at)->lt(now()->subHours(self::LONG_AGO_HOURS));
    }
}
