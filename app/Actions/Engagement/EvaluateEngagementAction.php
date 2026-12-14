<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\EngagementLadderStep;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use App\Models\EngagementXpRule;
use App\Models\GameAttempt;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Lock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Gives a member XP for the facts not looked at yet, and sets their level
 * (docs/architecture/engagement.md, "XP and levels"). Each fact is looked at
 * once, oldest first, and given its signal's XP — or nothing, past its limit
 * for the member's day, past its group's cap for that day, or given once
 * already — and an entry records what it was given. The total is the sum of
 * the entries; the level, the highest step of the site's ladder the total
 * reaches. A level reached is a fact of its own.
 *
 * A finished game is worth XP for finishing and a share of the full score's
 * XP, as much as its score is a share of the best possible, a bonus for a
 * new best in the game, and a quarter of all that — the rule says — when the
 * member had finished that version of the game before.
 *
 * One run a member at a time, so two never give the same day's limit twice; a
 * Persona, staff or a deleted account gets nothing.
 */
final class EvaluateEngagementAction
{
    /** The facts one run looks at; a member with more is run again. */
    public const int BATCH = 500;

    /** How long one run holds a member, in seconds: well past a run's longest, a job's own limit being 60. */
    private const int LEASE = 120;

    public function __construct(private readonly RecordEngagementFactAction $facts) {}

    /** @return bool whether facts are left for another run */
    public function handle(int $userId): bool
    {
        // One run a member at a time, so two never give the same day's limit twice; the member's own requests are
        // never held up by it, as a lock on their row would. A run that outlives its lease writes nothing more: it
        // stops before each entry once another run may hold the member.
        $lock = Cache::lock('engagement-evaluate:'.$userId, self::LEASE);
        assert($lock instanceof Lock);
        $lock->block(20);

        try {
            return $this->evaluate($userId, $lock);
        } finally {
            $lock->release();
        }
    }

    /** @return bool whether facts are left for another run */
    private function evaluate(int $userId, Lock $lock): bool
    {

        $user = User::query()->find($userId);

        if ($user === null || $user->role !== UserRole::User || $user->anonymized_at !== null) {
            return false;
        }

        $rules = EngagementXpRule::query()->with('group')->get()->keyBy('signal');
        $facts = EngagementFact::query()
            ->where('user_id', $userId)
            // Only the signals worth XP: the rest — a round answered, a level reached — are never looked at.
            ->whereIn('signal', $rules->keys()->all())
            ->whereNotExists(fn ($query) => $query->from('engagement_xp_entries')->whereColumn('engagement_xp_entries.fact_id', 'engagement_facts.id'))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->limit(self::BATCH + 1)
            ->get();

        // The batch's entries and the total they make are written together: a settlement that fails takes the entries
        // with it, so the next run — a job's retry, the command's — looks at those facts again. So does a run that
        // loses the member part way: what it wrote is undone, and the facts are left for the run that holds them now.
        DB::beginTransaction();

        try {
            foreach ($facts->take(self::BATCH) as $fact) {
                if (! $lock->isOwnedByCurrentProcess()) {
                    DB::rollBack();

                    return true;
                }

                $rule = $rules->get($fact->signal->value);

                EngagementXpEntry::query()->insertOrIgnore([
                    'user_id' => $userId,
                    'fact_id' => $fact->id,
                    'signal' => $fact->signal->value,
                    'group_id' => $rule?->group_id,
                    'xp' => $rule === null ? 0 : $this->xpFor($fact, $rule, $rules, $userId),
                    'local_day' => $fact->local_day,
                    'created_at' => CarbonImmutable::now()->utc(),
                ]);
            }

            if (! $lock->isOwnedByCurrentProcess()) {
                DB::rollBack();

                return true;
            }

            // A batch of what came before — a history brought in, never a new action — tells of no level it reaches.
            $this->settle($userId, tell: $facts->take(self::BATCH)->contains(fn (EngagementFact $fact): bool => $fact->occurred_at->greaterThan(CarbonImmutable::now()->subDay())));
            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return $facts->count() > self::BATCH;
    }

    /**
     * The total of the member's XP as their entries stand, and their level: the highest they ever reached — a level
     * once reached stays, as its fact does — with a fact for every level newly reached. Under a shared lock on the
     * member's row, so an account deleted meanwhile gets no profile back. A level newly reached is told where `tell`
     * says so: not for a batch of the member's history.
     */
    public function settle(int $userId, bool $tell = true): void
    {
        DB::transaction(function () use ($userId, $tell): void {
            $user = User::query()->whereKey($userId)->sharedLock()->first();

            if ($user === null || $user->role !== UserRole::User || $user->anonymized_at !== null) {
                return;
            }

            $profile = EngagementProfile::query()->lockForUpdate()->firstOrNew(['user_id' => $userId], ['xp' => 0, 'level' => 1]);
            $existed = $profile->exists;
            $before = $existed ? (int) $profile->level : 1;
            $total = (int) EngagementXpEntry::query()->where('user_id', $userId)->sum('xp');
            $level = max($before, self::levelOf($total, self::siteSteps()));

            $profile->forceFill(['xp' => $total, 'level' => $level])->save();

            // Written in this transaction, so a level and its fact stand or fall together.
            for ($reached = $before + 1; $reached <= $level; $reached++) {
                $this->facts->forMember($user, EngagementSignal::LevelReached, EngagementSubject::of('level', $reached), CarbonImmutable::now(), $reached);
            }

            // Told once, of the highest, while members see Engagement — never of the levels a first count gives, nor of
            // those a history brought in reaches, however many batches it takes.
            if ($level > $before && $existed && $tell && app(EngagementOnSite::class)->isOn()) {
                // In the settlement's transaction: a notice that cannot be written takes the level back with it, so the
                // next run reaches it again and tells it.
                $user->notify(new LevelReachedNotification($level));
            }
        });
    }

    /**
     * The level a total reaches: the highest step whose threshold it is at, the first at least.
     *
     * @param  Collection<int, array{position: int, threshold: int}>  $steps
     */
    public static function levelOf(int $total, Collection $steps): int
    {
        return (int) ($steps->filter(fn (array $step): bool => $total >= $step['threshold'])->max('position') ?? 1);
    }

    /** @return Collection<int, array{position: int, threshold: int}> */
    public static function siteSteps(): Collection
    {
        return EngagementLadderStep::query()->ofTheSite()->orderBy('position')->get()
            ->map(fn (EngagementLadderStep $step): array => ['position' => $step->position, 'threshold' => $step->threshold])->values();
    }

    /** @param  Collection<string, EngagementXpRule>  $rules */
    private function xpFor(EngagementFact $fact, EngagementXpRule $rule, Collection $rules, int $userId): int
    {
        if ($rule->once && EngagementXpEntry::query()->where('user_id', $userId)->where('signal', $rule->signal)->where('xp', '>', 0)->exists()) {
            return 0;
        }

        if ($rule->daily_limit !== null
            && EngagementXpEntry::query()->where('user_id', $userId)->where('signal', $rule->signal)->where('local_day', $fact->local_day)->where('xp', '>', 0)->count() >= $rule->daily_limit) {
            return 0;
        }

        $xp = match ($fact->signal) {
            EngagementSignal::GameCompleted => $this->gameXp($fact, $rule, $userId),
            // A perfect replay is worth the replay's share too, as the game it crowns is.
            EngagementSignal::GamePerfect => $this->replayed($fact, $userId)
                ? (int) round($rule->xp * ($rules->get(EngagementSignal::GameCompleted->value)?->option('replay_percent', 100) ?? 100) / 100)
                : $rule->xp,
            // A rule whose XP is the fact's own: a medal's.
            default => $rule->option('from_value') === 1 ? max(0, (int) $fact->value) : $rule->xp,
        };
        $cap = $rule->group->daily_cap;

        if ($cap !== null) {
            $given = (int) EngagementXpEntry::query()->where('user_id', $userId)->where('group_id', $rule->group_id)->where('local_day', $fact->local_day)->sum('xp');
            $xp = max(0, min($xp, $cap - $given));
        }

        return $xp;
    }

    /** A finished game's XP: for finishing, the score's share of the full score's XP, a new best, a replay's share. */
    private function gameXp(EngagementFact $fact, EngagementXpRule $rule, int $userId): int
    {
        $share = max(0, min(100, (int) $fact->value));
        $xp = $rule->option('finished') + $rule->xp * $share / 100;
        $game = $fact->filters['game'] ?? null;

        if ($game !== null) {
            $best = EngagementFact::query()
                ->where('user_id', $userId)
                ->where('signal', EngagementSignal::GameCompleted->value)
                ->where('filters->game', $game)
                ->where(fn ($query) => $query->where('occurred_at', '<', $fact->occurred_at)
                    ->orWhere(fn ($same) => $same->where('occurred_at', $fact->occurred_at)->where('id', '<', $fact->id)))
                ->max('value');

            if ($best !== null && $share > (int) $best) {
                $xp += $rule->option('best');
            }
        }

        if ($this->replayed($fact, $userId)) {
            $xp = $xp * $rule->option('replay_percent', 100) / 100;
        }

        return (int) round($xp);
    }

    /**
     * Whether the member had finished the same version of the game before this play: by their own earlier finished
     * games, a guest's claimed with their facts included, whoever the attempts belong to now.
     */
    private function replayed(EngagementFact $fact, int $userId): bool
    {
        $attempt = self::attemptOf($fact);

        if ($attempt === null) {
            return false;
        }

        $earlier = EngagementFact::query()
            ->where('user_id', $userId)
            ->where('signal', EngagementSignal::GameCompleted->value)
            ->where(fn ($query) => $query->where('occurred_at', '<', $fact->occurred_at)
                ->orWhere(fn ($same) => $same->where('occurred_at', $fact->occurred_at)->where('id', '<', $fact->id)))
            ->pluck('subject')
            ->map(fn (string $subject): ?int => preg_match('/\Aattempt:(\d+)\z/', $subject, $match) === 1 ? (int) $match[1] : null)
            ->filter()
            ->values()
            ->all();

        // Another play of the same version: the game a perfect crowns is no earlier play of its own.
        $earlier = array_values(array_diff($earlier, [(int) $attempt->id]));

        return $earlier !== [] && GameAttempt::query()->whereKey($earlier)->where('version_id', $attempt->version_id)->exists();
    }

    /** The play a game fact is about, by its subject. */
    private static function attemptOf(EngagementFact $fact): ?GameAttempt
    {
        return preg_match('/\Aattempt:(\d+)\z/', $fact->subject, $match) === 1
            ? GameAttempt::query()->find((int) $match[1], ['id', 'version_id'])
            : null;
    }
}
