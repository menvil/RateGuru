<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Notifications\MedalEarnedNotification;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\SiteMedals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Gives a member the medals their facts have earned (docs/architecture/engagement.md,
 * "Medals"): each active medal, within its window, checked against its
 * condition — once; each tier in turn, at its own threshold; or again each
 * week or month of the member's own — and given when met and not given
 * before. A medal taken back by hand is not given again by its condition.
 * Each award is a fact of its own (`medal.earned`), carrying the medal's XP,
 * with its collection to count by. Only members.
 */
final class AwardMedalsAction
{
    public function __construct(
        private readonly EngagementConditionQuery $conditions,
        private readonly RecordEngagementFactAction $facts,
    ) {}

    /**
     * @param  int|null  $onlyMedalId  one medal alone — one just switched on — rather than every active one
     * @return int the awards given
     */
    public function handle(User $user, CarbonImmutable $now, string $source = EngagementMedalAward::BY_RULE, ?int $onlyMedalId = null): int
    {
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return 0;
        }

        $given = 0;
        $medals = EngagementMedal::query()->active()->with(['tiers', 'collection'])
            ->when($onlyMedalId !== null, fn ($query) => $query->whereKey($onlyMedalId))
            ->get()
            // A medal given by hand only is never given by a condition.
            ->filter(fn (EngagementMedal $medal): bool => ! $medal->byHand() && $medal->openAt($now));

        // What the member has — taken back or not — read once: a medal, tier or period they have is not looked at.
        $this->had = array_fill_keys(EngagementMedalAward::query()->where('user_id', $user->id)->get(['medal_id', 'tier', 'period'])
            ->map(fn (EngagementMedalAward $award): string => self::slot($award->medal_id, $award->tier, $award->period))
            ->all(), true);

        foreach ($medals as $medal) {
            // A medal the engine cannot read is reported, and the member's other medals still looked at.
            // While a medal's history is being read, one it gives a member by their facts is as quiet as that run's: a
            // member reached before it is not told of it alone (TellMedalSummariesAction tells them together).
            $as = $source === EngagementMedalAward::BY_RULE && AwardMedalFromHistoryJob::running((int) $medal->id) ? EngagementMedalAward::FROM_HISTORY : $source;

            try {
                $given += match ($medal->type) {
                    EngagementMedal::TIERS => $this->tiers($user, $medal, $now, $as),
                    EngagementMedal::REPEAT => $this->repeat($user, $medal, $now, $as),
                    default => $this->once($user, $medal, $now, $as),
                };
            } catch (InvalidArgumentException $exception) {
                report($exception);
            }
        }

        return $given;
    }

    /** @var array<string, true> the member's medals, tiers and periods, as `slot()` names them */
    private array $had = [];

    /**
     * Gives a member a medal, a tier or a period of it, unless they have it — taken back or not — and writes the fact
     * of it with the award: one is never there without the other.
     *
     * @return bool whether it was given now
     */
    public function give(User $user, EngagementMedal $medal, int $tier, string $period, CarbonImmutable $now, string $source, ?User $by = null, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($user, $medal, $tier, $period, $now, $source, $by, $reason): bool {
            // The member as they are now, held while the medal is given: an account deleted meanwhile gets none back.
            $holder = User::query()->whereKey($user->id)->sharedLock()->first();

            if ($holder === null || $holder->role !== UserRole::User || $holder->anonymized_at !== null) {
                return false;
            }

            // The medal as it is now, held while it is given: its key — which the fact names it by — cannot change
            // under the award, as its editor changes it only while nobody has it.
            $current = EngagementMedal::query()->with(['tiers', 'collection'])->whereKey($medal->id)->sharedLock()->first();

            if ($current === null || ! self::fits($current, $tier, $period)) {
                return false;
            }

            // A medal earned by its condition is given as it was judged: one whose condition, tiers or way of being
            // given changed since, switched off or out of its window, is judged again on the next look.
            // So is a member whose time zone changed meanwhile: their days, which the condition and a repeated medal's
            // week or month were read by, are others now.
            if (in_array($source, [EngagementMedalAward::BY_RULE, EngagementMedalAward::FROM_HISTORY], true)
                && ($current->status !== EngagementMedal::ACTIVE || ! $current->openAt($now) || ! self::judgedAlike($medal, $current)
                    || $holder->timezone !== $user->timezone)) {
                return false;
            }

            // Asked again as the quest, the challenge or the leaderboard asked before giving it: a quest or a challenge
            // gives a medal that is on, a leaderboard one not archived — a medal changed since is not given.
            if ((in_array($source, [EngagementMedalAward::FROM_QUEST, EngagementMedalAward::FROM_CHALLENGE], true) && $current->status !== EngagementMedal::ACTIVE)
                || ($source === EngagementMedalAward::FROM_BOARD && $current->status === EngagementMedal::ARCHIVED)) {
                return false;
            }

            return $this->giveLocked($holder, $current, $tier, $period, $now, $source, $by, $reason);
        });
    }

    /** Whether a slot is one of the medal's: a tier of one in tiers, a week or month of a repeated one, or the one award. */
    private static function fits(EngagementMedal $medal, int $tier, string $period): bool
    {
        return match ($medal->type) {
            EngagementMedal::TIERS => $period === '' && $medal->tiers->contains('position', $tier),
            EngagementMedal::REPEAT => $tier === 0 && $period !== '',
            default => $tier === 0 && $period === '',
        };
    }

    /** Whether a medal is still what it was when a member was judged against it: its condition, tiers and way of being given. */
    private static function judgedAlike(EngagementMedal $judged, EngagementMedal $current): bool
    {
        $thresholds = fn (EngagementMedal $medal): array => $medal->tiers->map(fn ($tier): array => [(int) $tier->position, (int) $tier->threshold])->sortBy(0)->values()->all();

        return $judged->type === $current->type && $judged->repeat === $current->repeat
            && $judged->condition == $current->condition
            && $thresholds($judged) === $thresholds($current);
    }

    private function giveLocked(User $user, EngagementMedal $medal, int $tier, string $period, CarbonImmutable $now, string $source, ?User $by, ?string $reason): bool
    {
        // Built first: a medal its fact cannot name is never given without its fact.
        $subject = self::subject($medal, $tier, $period);
        $given = EngagementMedalAward::query()->insertOrIgnore([
            'user_id' => $user->id,
            'medal_id' => $medal->id,
            'tier' => $tier,
            'period' => $period,
            'source' => $source,
            'awarded_by_user_id' => $by?->id,
            'reason' => $reason,
            'awarded_at' => $now->utc(),
            'created_at' => $now->utc(),
            'updated_at' => $now->utc(),
        ]) === 1;

        if ($given) {
            $xp = $tier > 0 ? ($medal->tiers->firstWhere('position', $tier)->xp ?? $medal->xp) : $medal->xp;
            $filters = $medal->collection === null ? [] : [EngagementFilter::Collection->value => $medal->collection->key];

            // In the award's transaction: a fact that cannot be written takes the award back with it, so a later look
            // gives both.
            $this->facts->forMember($user, EngagementSignal::MedalEarned, $subject, $now, $xp, $filters);
            $this->had[self::slot($medal->id, $tier, $period)] = true;
            DB::afterCommit(fn () => SiteMedals::forgetNext((int) $user->id));

            // Told at once — but not one given for what came before, nor while members do not see Engagement: those
            // are told together, later (TellMedalSummariesAction).
            if ($source !== EngagementMedalAward::FROM_HISTORY && app(EngagementOnSite::class)->isOn()) {
                DB::afterCommit(fn () => DB::transaction(function () use ($user, $medal, $tier, $period, $now): void {
                    // Told while it is still had, its award held: one taken back meanwhile is not told, and one taken
                    // back after waits for its notice, then takes it with it.
                    $award = EngagementMedalAward::query()->where('user_id', $user->id)->where('medal_id', $medal->id)->where('tier', $tier)->where('period', $period)
                        ->whereNull('revoked_at')->lockForUpdate()->first();

                    if ($award === null) {
                        return;
                    }

                    $user->notify(new MedalEarnedNotification((int) $medal->id, $medal->key, $tier, $period));
                    $award->forceFill(['notified_at' => $now->utc()])->save();
                }));
            }
        }

        return $given;
    }

    /** What a medal's fact is about: the medal, and its tier or period where it has one. */
    public static function subject(EngagementMedal $medal, int $tier, string $period): EngagementSubject
    {
        return match (true) {
            $tier > 0 => EngagementSubject::of('medal', $medal->key, 'tier', $tier),
            $period !== '' => EngagementSubject::of('medal', $medal->key, 'period', $period),
            default => EngagementSubject::of('medal', $medal->key),
        };
    }

    private function once(User $user, EngagementMedal $medal, CarbonImmutable $now, string $source): int
    {
        $condition = $medal->parsedCondition() ?? throw new LogicException('A medal given by hand only is never checked: handle() leaves it out.');

        if ($this->has($user, $medal, 0, '') || ! $this->conditions->met($user, $condition, $now)) {
            return 0;
        }

        return $this->give($user, $medal, 0, '', $now, $source) ? 1 : 0;
    }

    /** Each tier in turn, lowest first: a tier not reached leaves the ones above it. */
    private function tiers(User $user, EngagementMedal $medal, CarbonImmutable $now, string $source): int
    {
        $given = 0;

        foreach ($medal->tiers as $tier) {
            if ($this->has($user, $medal, $tier->position, '')) {
                continue;
            }

            if (! $this->conditions->met($user, $medal->conditionAt($tier->threshold), $now)) {
                break;
            }

            $given += $this->give($user, $medal, $tier->position, '', $now, $source) ? 1 : 0;
        }

        return $given;
    }

    /** Once in each week or month of the member's own. */
    private function repeat(User $user, EngagementMedal $medal, CarbonImmutable $now, string $source): int
    {
        $period = self::period($medal, EngagementDay::forUser($user, $now));

        $condition = $medal->parsedCondition() ?? throw new LogicException('A medal given by hand only is never checked: handle() leaves it out.');

        if ($this->has($user, $medal, 0, $period) || ! $this->conditions->met($user, $condition, $now)) {
            return 0;
        }

        return $this->give($user, $medal, 0, $period, $now, $source) ? 1 : 0;
    }

    /**
     * A medal given as a reward — a quest's or a challenge's — by its key: one given once, or the member's week or month
     * of a repeated one; never one switched off since (a draft, archived) nor one in tiers, which counts its own.
     */
    public function reward(User $user, string $key, CarbonImmutable $now, string $localDay, string $source): void
    {
        $medal = EngagementMedal::query()->where('key', $key)->first();

        if ($medal === null || $medal->status !== EngagementMedal::ACTIVE || $medal->type === EngagementMedal::TIERS) {
            return;
        }

        $this->give($user, $medal, 0, $medal->type === EngagementMedal::REPEAT ? self::period($medal, $localDay) : '', $now, $source);
    }

    /** The member's week (`2026-w50`) or month (`2026-12`) a repeated medal is given once in. */
    public static function period(EngagementMedal $medal, string $localDay): string
    {
        $day = CarbonImmutable::parse($localDay, 'UTC');

        return $medal->repeat === 'month' ? $day->format('Y-m') : $day->format('o').'-w'.$day->format('W');
    }

    private function has(User $user, EngagementMedal $medal, int $tier, string $period): bool
    {
        return isset($this->had[self::slot($medal->id, $tier, $period)]);
    }

    private static function slot(int $medalId, int $tier, string $period): string
    {
        return $medalId.'|'.$tier.'|'.$period;
    }
}
