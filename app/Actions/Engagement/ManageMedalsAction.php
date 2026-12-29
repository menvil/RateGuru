<?php

namespace App\Actions\Engagement;

use App\Actions\Analytics\MarkAnalyticsDayAction;
use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\EngagementCollection;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
use App\Support\Engagement\EngagementDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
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
    use LocksEngagementAdministrator;

    /** The fewest characters a reason to give or take back a medal by hand holds. */
    public const int LEAST_REASON = 5;

    public function __construct(private readonly AwardMedalsAction $medals) {}

    /**
     * A new medal, a draft to fill in: once, for ten votes to start from, in Special where there is one. Its key is
     * `new-medal`, numbered past one taken.
     */
    public function create(User $admin): EngagementMedal
    {
        // Two made at once take the next number each: a key taken meanwhile is tried past, the administrator read again
        // under lock each time, in the transaction that writes it.
        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(function () use ($admin, $attempt): EngagementMedal {
                    $this->lockAdministrator($admin);

                    return $this->createDraft($attempt);
                });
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
            // In Special, or the first collection where Special is gone: a medal is always in one.
            'collection_id' => EngagementCollection::query()->where('key', 'special')->value('id')
                ?? EngagementCollection::query()->orderBy('position')->orderBy('id')->value('id'),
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
            $this->lockAdministrator($admin);
            $medal->forceFill(['status' => EngagementMedal::ACTIVE])->save();
        });

        AwardMedalFromHistoryJob::start((int) $medal->id);
    }

    /** Gives a member a medal, or a tier of one, by hand, with why: a member, not staff nor a deleted account. */
    public function give(User $admin, User $member, EngagementMedal $medal, int $tier, string $reason): bool
    {
        self::ensureReason($reason);

        return DB::transaction(function () use ($admin, $member, $medal, $tier, $reason): bool {
            $locked = $this->lockAdministrator($admin);
            $recipient = User::query()->whereKey($member->id)->sharedLock()->first();

            if ($recipient === null || $recipient->role !== UserRole::User || $recipient->anonymized_at !== null) {
                throw CannotManageEngagementException::because('Medals are given to members.');
            }

            // The medal as it is now, held while it is given: how it is given decides the tier or period it goes as.
            $current = EngagementMedal::query()->whereKey($medal->id)->sharedLock()->first() ?? throw CannotManageEngagementException::because('This medal was deleted meanwhile.');

            if ($current->type === EngagementMedal::TIERS ? $current->tiers()->where('position', $tier)->doesntExist() : $tier !== 0) {
                throw new InvalidArgumentException('That tier is not the medal\'s.');
            }

            $now = CarbonImmutable::now();
            // The member's own week or month, as their condition would give it.
            $period = $current->type === EngagementMedal::REPEAT ? AwardMedalsAction::period($current, EngagementDay::forUser($recipient, $now)) : '';

            return $this->medals->give($recipient, $current, $tier, $period, $now, EngagementMedalAward::BY_HAND, $locked, trim($reason));
        });
    }

    /** Takes a medal back, with why: its fact goes, and its XP with it. */
    public function revoke(User $admin, EngagementMedalAward $award, string $reason): void
    {
        self::ensureReason($reason);

        DB::transaction(function () use ($admin, $award, $reason): void {
            $locked = $this->lockAdministrator($admin);
            $current = EngagementMedalAward::query()->whereKey($award->id)->whereNull('revoked_at')->lockForUpdate()->first();

            if ($current === null) {
                return;
            }

            $current->forceFill(['revoked_at' => CarbonImmutable::now(), 'revoked_by_user_id' => $locked->id, 'revoke_reason' => trim($reason)])->save();

            EngagementFact::query()->where('user_id', $current->user_id)->where('signal', EngagementSignal::MedalEarned->value)
                ->where('subject', AwardMedalsAction::subject($current->medal, $current->tier, $current->period)->key)->delete();

            $this->forgetNotices($current);
            // A medal is a step of the day it was given on (analytics_moments): that day is read again without it.
            app(MarkAnalyticsDayAction::class)->handle($current->awarded_at->utc()->toDateString());

            // A title the medal unlocked goes with it where the member no longer has it at its tier.
            app(GiveTitlesAction::class)->takeBackFor((int) $current->user_id, $current->medal, CarbonImmutable::now());

            EvaluateEngagementJob::dispatch((int) $current->user_id)->afterCommit();
        });
    }

    /**
     * A medal taken back leaves the bell, read or not: it never says, nor links to, a medal the member no longer has.
     * Its own notice goes — that week's or month's only, for a medal given again each one — and a summary tells of
     * it while the member has it at all: with none of it left, it is left out of each, and a summary left with
     * nothing goes.
     *
     * The member's notices are held, in the order the moment holds them, before they are read: a summary another
     * medal was taken out of meanwhile is read as it is then, so neither writes back what the other took out.
     */
    private function forgetNotices(EngagementMedalAward $award): void
    {
        $medalId = (int) $award->medal_id;
        $notices = DatabaseNotification::query()->where('notifiable_type', $award->user()->getRelated()->getMorphClass())->where('notifiable_id', $award->user_id)
            ->whereIn('type', [MedalEarnedNotification::class, MedalsSummaryNotification::class])->orderBy('id')->lockForUpdate()->get();
        $gone = $notices->where('type', MedalEarnedNotification::class)
            ->filter(fn (DatabaseNotification $notice): bool => (int) ($notice->data['medal_id'] ?? 0) === $medalId
                && (int) ($notice->data['tier'] ?? 0) === (int) $award->tier
                && (string) ($notice->data['period'] ?? '') === $award->period)
            ->modelKeys();

        if (EngagementMedalAward::query()->where('user_id', $award->user_id)->where('medal_id', $medalId)->whereNull('revoked_at')->doesntExist()) {
            foreach ($notices->where('type', MedalsSummaryNotification::class) as $summary) {
                $medals = array_map(intval(...), (array) ($summary->data['medals'] ?? []));

                if (! in_array($medalId, $medals, true)) {
                    continue;
                }

                $left = array_values(array_diff($medals, [$medalId]));

                if ($left === []) {
                    $gone[] = $summary->getKey();

                    continue;
                }

                $summary->forceFill(['data' => [...$summary->data, 'medals' => $left, 'count' => count($left), 'message_params' => ['count' => count($left)]]])->save();
            }
        }

        DatabaseNotification::query()->whereKey($gone)->delete();
    }

    private static function ensureReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < self::LEAST_REASON) {
            throw new InvalidArgumentException('Say why, in '.self::LEAST_REASON.' characters at least.');
        }
    }
}
