<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementCollection;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * What an administrator does with medals by hand (docs/admin/engagement.md):
 * switching one on — the members whose history earns it get it then, quietly —
 * giving one to a member, and taking one back. Each with the administrator
 * read again under lock, and each leaving a trace: who gave or took it back,
 * when, and why.
 */
final class ManageMedalsAction
{
    use LocksActorForWrite;

    /** The fewest characters a reason to give or take back a medal by hand holds. */
    public const int LEAST_REASON = 5;

    public function __construct(private readonly AwardMedalsAction $medals) {}

    /**
     * A new medal, a draft to fill in: once, for ten votes to start from, in Special where there is one. Its key is
     * `new-medal`, numbered past one taken.
     */
    public function create(User $admin): EngagementMedal
    {
        DB::transaction(fn () => $this->allowed($admin));

        // Two made at once take the next number each: a key taken meanwhile is tried past.
        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(fn (): EngagementMedal => $this->createDraft($attempt));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 5) {
                    throw $exception;
                }
            }
        }
    }

    private function createDraft(int $skip): EngagementMedal
    {
        $taken = EngagementMedal::query()->where('key', 'like', 'new-medal%')->pluck('key')->all();
        $key = 'new-medal';

        for ($number = 2; in_array($key, $taken, true) || $skip-- > 0; $number++) {
            $key = 'new-medal-'.$number;
        }

        return EngagementMedal::query()->create([
            'key' => $key,
            'collection_id' => EngagementCollection::query()->where('key', 'special')->value('id'),
            'name' => 'New medal',
            'type' => EngagementMedal::ONCE,
            'status' => EngagementMedal::DRAFT,
            'condition' => ['match' => 'all', 'rows' => [['signal' => EngagementSignal::VoteCast->value, 'count' => 'count', 'op' => 'gte', 'value' => 10, 'period' => ['type' => 'all']]]],
            'xp' => 25,
        ]);
    }

    /** Switches a medal on, and gives it from the members' history in the background. */
    public function activate(User $admin, EngagementMedal $medal): void
    {
        DB::transaction(function () use ($admin, $medal): void {
            $this->allowed($admin);
            $medal->forceFill(['status' => EngagementMedal::ACTIVE])->save();
        });

        AwardMedalFromHistoryJob::dispatch((int) $medal->id)->afterCommit();
    }

    /** Gives a member a medal, or a tier of one, by hand, with why: a member, not staff nor a deleted account. */
    public function give(User $admin, User $member, EngagementMedal $medal, int $tier, string $reason): bool
    {
        self::ensureReason($reason);

        return DB::transaction(function () use ($admin, $member, $medal, $tier, $reason): bool {
            $locked = $this->allowed($admin);
            $recipient = User::query()->whereKey($member->id)->sharedLock()->first();

            if ($recipient === null || $recipient->role !== UserRole::User || $recipient->anonymized_at !== null) {
                throw CannotManageEngagementException::because('Medals are given to members.');
            }

            if ($medal->type === EngagementMedal::TIERS ? $medal->tiers()->where('position', $tier)->doesntExist() : $tier !== 0) {
                throw new InvalidArgumentException('That tier is not the medal\'s.');
            }

            $now = CarbonImmutable::now();
            // The member's own week or month, as their condition would give it.
            $period = $medal->type === EngagementMedal::REPEAT ? AwardMedalsAction::period($medal, EngagementDay::forUser($recipient, $now)) : '';

            return $this->medals->give($recipient, $medal, $tier, $period, $now, EngagementMedalAward::BY_HAND, $locked, trim($reason));
        });
    }

    /** Takes a medal back, with why: its fact goes, and its XP with it. */
    public function revoke(User $admin, EngagementMedalAward $award, string $reason): void
    {
        self::ensureReason($reason);

        DB::transaction(function () use ($admin, $award, $reason): void {
            $locked = $this->allowed($admin);
            $current = EngagementMedalAward::query()->whereKey($award->id)->whereNull('revoked_at')->lockForUpdate()->first();

            if ($current === null) {
                return;
            }

            $current->forceFill(['revoked_at' => CarbonImmutable::now(), 'revoked_by_user_id' => $locked->id, 'revoke_reason' => trim($reason)])->save();

            EngagementFact::query()->where('user_id', $current->user_id)->where('signal', EngagementSignal::MedalEarned->value)
                ->where('subject', AwardMedalsAction::subject($current->medal, $current->tier, $current->period)->key)->delete();

            EvaluateEngagementJob::dispatch((int) $current->user_id)->afterCommit();
        });
    }

    private static function ensureReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < self::LEAST_REASON) {
            throw new InvalidArgumentException('Say why, in '.self::LEAST_REASON.' characters at least.');
        }
    }

    private function allowed(User $admin): User
    {
        $locked = $this->lockActor($admin);

        if ($locked === null || ! Gate::forUser($locked)->allows('manage-engagement')) {
            throw CannotManageEngagementException::becauseUserIsNotAllowed();
        }

        return $locked;
    }
}
