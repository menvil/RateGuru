<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A member a challenge was for (docs/architecture/engagement.md, "Challenges"):
 * shown it, or kept out in its control group, from the moment it was first
 * shown to them; joined, with its rules accepted, and due by a moment; done or
 * out of time; and the prize they were given, if any.
 *
 * @property int $id
 * @property int $challenge_id
 * @property int $user_id
 * @property string $group
 * @property CarbonImmutable $seen_at
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $consented_at
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $expired_at
 * @property string $prize
 * @property CarbonImmutable|null $decided_at
 * @property int|null $decided_by_user_id
 * @property string|null $decision_reason
 * @property-read EngagementChallenge $challenge
 * @property-read EngagementChallengeCode|null $code
 * @property-read User $user
 * @property-read User|null $decidedBy
 */
class EngagementChallengeEntry extends Model
{
    /** Shown the challenge. */
    public const string SHOWN = 'shown';

    /** In its control group: never shown it. */
    public const string CONTROL = 'control';

    public const string NO_PRIZE = 'none';

    /** Done while a prize was left: waiting for an administrator to give it. */
    public const string IN_REVIEW = 'review';

    public const string APPROVED = 'approved';

    /** Refused by an administrator: its prize goes back to the challenge. */
    public const string REJECTED = 'rejected';

    /** Done once every prize was given out: the reward, and no prize. */
    public const string MISSED = 'missed';

    /** The prizes given out: waiting for an administrator, or given. */
    public const array CLAIMED = [self::IN_REVIEW, self::APPROVED];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'seen_at' => 'immutable_datetime',
            'joined_at' => 'immutable_datetime',
            'consented_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<EngagementChallenge, $this> */
    public function challenge(): BelongsTo
    {
        return $this->belongsTo(EngagementChallenge::class, 'challenge_id');
    }

    /** @return HasOne<EngagementChallengeCode, $this> the code given as their prize */
    public function code(): HasOne
    {
        return $this->hasOne(EngagementChallengeCode::class, 'entry_id');
    }

    /** @return BelongsTo<User, $this> who decided their prize */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Joined and still doing its tasks: neither done nor out of time.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInPlay(Builder $query): void
    {
        $query->whereNotNull('joined_at')->whereNull('completed_at')->whereNull('expired_at');
    }

    /**
     * Holding a seat: joined, and still doing its tasks, or done with its prize given or waiting to be — never one out
     * of time, refused, or done once the prizes ran out: their seats are free for someone else.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSeated(Builder $query): void
    {
        $query->whereNotNull('joined_at')->where(fn (Builder $seated) => $seated
            ->where(fn (Builder $doing) => $doing->whereNull('completed_at')->whereNull('expired_at'))
            ->orWhereIn('prize', self::CLAIMED));
    }
}
