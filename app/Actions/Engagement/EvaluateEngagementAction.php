<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\EngagementLadder;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use App\Models\EngagementXpRule;
use App\Models\GameAttempt;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
 * Under the member's row lock, so two runs never give the same day's limit
 * twice; a Persona, staff or a deleted account gets nothing.
 */
final class EvaluateEngagementAction
{
    /** The facts one run looks at; a member with more is run again. */
    public const int BATCH = 500;

    public function __construct(private readonly RecordEngagementFactAction $facts) {}

    /** @return bool whether facts are left for another run */
    public function handle(int $userId): bool
    {
        return DB::transaction(function () use ($userId): bool {
            $user = User::query()->whereKey($userId)->lockForUpdate()->first();

            if ($user === null || $user->role !== UserRole::User || $user->anonymized_at !== null) {
                return false;
            }

            $rules = EngagementXpRule::query()->with('group')->get()->keyBy('signal');
            $facts = EngagementFact::query()
                ->where('user_id', $userId)
                ->whereNotExists(fn ($query) => $query->from('engagement_xp_entries')->whereColumn('engagement_xp_entries.fact_id', 'engagement_facts.id'))
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->limit(self::BATCH + 1)
                ->get();

            foreach ($facts->take(self::BATCH) as $fact) {
                $rule = $rules->get($fact->signal->value);

                EngagementXpEntry::query()->create([
                    'user_id' => $userId,
                    'fact_id' => $fact->id,
                    'signal' => $fact->signal->value,
                    'group_id' => $rule?->group_id,
                    'xp' => $rule === null ? 0 : $this->xpFor($fact, $rule, $userId),
                    'local_day' => $fact->local_day,
                    'created_at' => CarbonImmutable::now(),
                ]);
            }

            $this->settle($user);

            return $facts->count() > self::BATCH;
        });
    }

    /** The total and level of the member's XP as their entries stand, and a fact for every level newly reached. */
    public function settle(User $user): void
    {
        $profile = EngagementProfile::query()->firstOrNew(['user_id' => $user->id], ['xp' => 0, 'level' => 1]);
        $before = $profile->exists ? (int) $profile->level : 1;
        $total = (int) EngagementXpEntry::query()->where('user_id', $user->id)->sum('xp');
        $level = self::levelOf($total, self::siteSteps());

        $profile->forceFill(['xp' => $total, 'level' => $level])->save();

        for ($reached = $before + 1; $reached <= $level; $reached++) {
            $this->facts->record($user, EngagementSignal::LevelReached, EngagementSubject::of('level', $reached), CarbonImmutable::now(), $reached);
        }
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
        return EngagementLadder::query()->where('key', EngagementLadder::SITE)->first()?->steps
            ->map(fn ($step): array => ['position' => (int) $step->position, 'threshold' => (int) $step->threshold])->values()
            ?? collect();
    }

    private function xpFor(EngagementFact $fact, EngagementXpRule $rule, int $userId): int
    {
        if ($rule->once && EngagementXpEntry::query()->where('user_id', $userId)->where('signal', $rule->signal)->where('xp', '>', 0)->exists()) {
            return 0;
        }

        if ($rule->daily_limit !== null
            && EngagementXpEntry::query()->where('user_id', $userId)->where('signal', $rule->signal)->where('local_day', $fact->local_day)->where('xp', '>', 0)->count() >= $rule->daily_limit) {
            return 0;
        }

        $xp = $fact->signal === EngagementSignal::GameCompleted ? $this->gameXp($fact, $rule, $userId) : $rule->xp;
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
                ->where('id', '!=', $fact->id)
                ->where('occurred_at', '<=', $fact->occurred_at)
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

    /** Whether the member had finished the same version of the game before this play. */
    private function replayed(EngagementFact $fact, int $userId): bool
    {
        if (preg_match('/\Aattempt:(\d+)\z/', $fact->subject, $match) !== 1) {
            return false;
        }

        $attempt = GameAttempt::query()->find((int) $match[1], ['id', 'version_id', 'completed_at']);

        return $attempt !== null && $attempt->completed_at !== null && GameAttempt::query()
            ->where('user_id', $userId)
            ->where('version_id', $attempt->version_id)
            ->where('id', '!=', $attempt->id)
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $attempt->completed_at)
            ->exists();
    }
}
