<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A challenge's prize code (docs/architecture/engagement.md, "Challenges"): a
 * gift card's, as text or a link, kept encrypted; given once, to one member's
 * entry, when an administrator gave them their prize.
 *
 * @property int $id
 * @property int $challenge_id
 * @property string $code
 * @property string $fingerprint
 * @property int|null $entry_id
 * @property CarbonImmutable|null $given_at
 */
class EngagementChallengeCode extends Model
{
    /** The longest code or link, in characters. */
    public const int MOST_LENGTH = 500;

    protected $guarded = ['id'];

    /** A code's keyed hash, the same for the same code: how a code loaded or typed twice is told, its text encrypted. */
    public static function fingerprint(string $code): string
    {
        return hash_hmac('sha256', trim($code), (string) config('app.key'));
    }

    protected function casts(): array
    {
        return [
            'code' => 'encrypted',
            'given_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<EngagementChallenge, $this> */
    public function challenge(): BelongsTo
    {
        return $this->belongsTo(EngagementChallenge::class, 'challenge_id');
    }
}
