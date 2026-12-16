<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Codes given to an account since deleted: given, their entry gone with the account — a prize given all the same.
     *
     * @param  Builder<self>  $query
     */
    public function scopeGivenAway(Builder $query): void
    {
        $query->whereNotNull('given_at')->whereNull('entry_id');
    }

    /** A code's keyed hash, the same for the same code: how a code loaded or typed twice is told, its text encrypted. */
    public static function fingerprint(string $code): string
    {
        return hash_hmac('sha256', trim($code), (string) config('app.key'));
    }

    /**
     * A code's fingerprints under the key now and every key before it: a code loaded before the key was changed — its
     * text still read through the keys before — is still told, and never given twice.
     *
     * @return list<string>
     */
    public static function fingerprints(string $code): array
    {
        $keys = array_filter([(string) config('app.key'), ...(array) config('app.previous_keys', [])], fn (mixed $key): bool => is_string($key) && $key !== '');

        return array_values(array_unique(array_map(fn (string $key): string => hash_hmac('sha256', trim($code), $key), $keys)));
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
