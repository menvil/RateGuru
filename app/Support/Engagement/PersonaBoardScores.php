<?php

namespace App\Support\Engagement;

use App\Enums\EngagementSignal;
use App\Enums\GameStatus;
use App\Enums\GameVersionStatus;
use App\Enums\PersonaActivity;
use App\Enums\UserRole;
use App\Models\EngagementBoard;
use App\Models\EngagementXpRule;
use App\Models\GameVersion;
use App\Models\PersonaProfile;
use App\Models\User;
use App\Support\Games\Snapshot\SnapshotRound;
use Carbon\CarbonImmutable;

/**
 * What the Personas a board is filled with have scored on a period by a moment
 * (docs/architecture/engagement.md, "Leaderboards"), from their Duel targets:
 * a Persona on a rung of a live game's Duel ladder plays that game as well as
 * it matched on its rung's set — 7 of 10 matched, 70 % of every game. It has
 * played one game as a period starts, so a board starts full, and plays on at
 * the pace of its habits, PLAYS_A_WEEK, its games falling on its own days —
 * counted from when its game went live, where that is later:
 *
 * - points: its games so far, each worth its share of the game's best score;
 * - accuracy: right answers among all the rounds it played, as a member's is —
 *   its share of the scored rounds — once its games answered the board's least
 *   number of rounds;
 * - XP: what its games so far would give by the XP rules for a finished game,
 *   the first in full and the others a replay's share.
 *
 * On a board of every game, a Persona's game is any of the games whose Duels
 * it is on, each counted as their average. One instance reads the games and
 * the Personas' habits once, however many boards it scores.
 */
final class PersonaBoardScores
{
    /** How many games a Persona plays a week, by how active its habits say it is. */
    public const array PLAYS_A_WEEK = [
        PersonaActivity::Regular->value => 5,
        PersonaActivity::Occasional->value => 2,
    ];

    /** @var array<int|string, array<int, list<array{share: float, max_score: int, scored: int, rounds: int, since: CarbonImmutable}>>> the Personas of a game, by the game's id, or of all, by `all`; each by their id */
    private array $personas = [];

    /** @var array<int, int>|null each Persona's games a week, by its id */
    private ?array $paces = null;

    private ?EngagementXpRule $rule = null;

    private bool $ruleRead = false;

    /**
     * Each Persona's score, by its account's id: only the Personas with one.
     *
     * @return array<int, int>
     */
    public function scores(EngagementBoard $board, string $period, CarbonImmutable $now): array
    {
        $personas = $this->personasOf($board);

        if ($personas === []) {
            return [];
        }

        [$start, $end] = $board->bounds($period);
        $until = $end === null || $now->lessThan($end) ? $now : $end;
        $scores = [];

        foreach ($personas as $personaId => $games) {
            // From the period's start, or from when its first game went live where that is later.
            $since = collect($games)->min('since');
            $from = $start === null || $since->greaterThan($start) ? $since : $start;

            if ($until->lessThan($from)) {
                continue;
            }

            $days = ($until->getTimestamp() - $from->getTimestamp()) / 86_400;
            $plays = 1 + (int) floor($days * $this->pace($personaId) / 7 + self::phase($personaId, $board, $period));

            $score = match ($board->measure) {
                EngagementBoard::POINTS => $plays * (int) round(collect($games)->avg(fn (array $game): float => $game['share'] * $game['max_score'])),
                EngagementBoard::ACCURACY => $plays * (int) collect($games)->avg('rounds') >= max(1, $board->min_rounds)
                    ? (int) floor(collect($games)->avg(fn (array $game): float => $game['rounds'] > 0 ? $game['share'] * $game['scored'] / $game['rounds'] : 0.0) * 10_000)
                    : null,
                default => $this->xp($plays, (float) collect($games)->avg('share')),
            };

            if ($score !== null && ($score > 0 || $board->measure === EngagementBoard::ACCURACY)) {
                $scores[$personaId] = $score;
            }
        }

        return $scores;
    }

    /**
     * The Personas on the Duel ladders of the board's game, or of every game, each by its newest live version: for
     * each game a Persona is on, how much of it it matched on its rungs, the game's best score, its scored and all
     * rounds, and since when it is played.
     *
     * @return array<int, list<array{share: float, max_score: int, scored: int, rounds: int, since: CarbonImmutable}>>
     */
    private function personasOf(EngagementBoard $board): array
    {
        $key = $board->game_id === null ? 'all' : (string) $board->game_id;

        if (array_key_exists($key, $this->personas)) {
            return $this->personas[$key];
        }

        // Live games only: a game paused or archived has no Duel anyone plays, nor Personas playing it.
        $versions = GameVersion::query()
            ->with('game:id,first_published_at')
            ->where('status', GameVersionStatus::Active->value)
            ->whereHas('game', fn ($game) => $game->where('status', GameStatus::Live->value))
            ->when($board->game_id !== null, fn ($query) => $query->where('game_id', $board->game_id))
            ->orderByDesc('published_at')->orderByDesc('id')
            ->get()
            ->unique('game_id');
        $found = [];

        foreach ($versions as $version) {
            $snapshot = $version->read();
            $matched = [];

            foreach ($snapshot->duel === null ? [] : $snapshot->duel->rungs as $rung) {
                $set = $snapshot->duel->set($rung['set']);
                $scored = $set === null ? 0 : SnapshotRound::scoredCount($set->rounds);

                if ($scored > 0) {
                    $matched[$rung['persona']]['target'] = ($matched[$rung['persona']]['target'] ?? 0) + min($rung['target'], $scored);
                    $matched[$rung['persona']]['scored'] = ($matched[$rung['persona']]['scored'] ?? 0) + $scored;
                }
            }

            foreach ($matched as $personaId => $counts) {
                $found[$personaId][] = [
                    'share' => fdiv($counts['target'], $counts['scored']),
                    'max_score' => $snapshot->maxScore(),
                    'scored' => $snapshot->scoredRoundCount(),
                    'rounds' => $snapshot->roundCount(),
                    'since' => $version->game->first_published_at ?? $version->published_at,
                ];
            }
        }

        // Personas still: an account changed or let go since its game was published is not one of them.
        $still = EngagementBoard::ranked(User::query()->whereKey(array_keys($found))->where('role', UserRole::Persona->value))->pluck('id')->all();

        return $this->personas[$key] = array_intersect_key($found, array_flip($still));
    }

    /** The games a Persona plays a week, by its habits; a Persona without a profile plays now and then. */
    private function pace(int $personaId): int
    {
        $this->paces ??= PersonaProfile::query()->get(['user_id', 'activity'])
            ->mapWithKeys(fn (PersonaProfile $profile): array => [(int) $profile->user_id => self::PLAYS_A_WEEK[$profile->activity->value]])
            ->all();

        return $this->paces[$personaId] ?? self::PLAYS_A_WEEK[PersonaActivity::Occasional->value];
    }

    /** Where in its pace a Persona's games fall, its own on each board's period: 0 to 1. */
    private static function phase(int $personaId, EngagementBoard $board, string $period): float
    {
        return crc32("{$personaId}|{$board->key}|{$period}") % 1000 / 1000;
    }

    /** The XP of a Persona's finished games so far: the first in full, the others a replay's share, as the rule gives them. */
    private function xp(int $plays, float $share): int
    {
        if (! $this->ruleRead) {
            $this->rule = EngagementXpRule::query()->where('signal', EngagementSignal::GameCompleted->value)->first();
            $this->ruleRead = true;
        }

        if ($this->rule === null) {
            return 0;
        }

        // Rounded a play at a time, as a member's XP is.
        $first = $this->rule->option('finished') + $this->rule->xp * $share;

        return (int) (round($first) + ($plays - 1) * round($first * $this->rule->option('replay_percent', 100) / 100));
    }
}
