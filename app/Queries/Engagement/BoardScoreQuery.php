<?php

namespace App\Queries\Engagement;

use App\Enums\EngagementSignal;
use App\Models\EngagementBoard;
use App\Models\EngagementFact;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use Illuminate\Database\Eloquent\Builder;

/**
 * A member's score on a board's period (docs/architecture/engagement.md,
 * "Leaderboards"), from their facts of its UTC days: the points their finished
 * games gave, the share of rounds they answered right in hundredths of a
 * percent — once they answered the board's least number — or the XP they
 * earned; of the board's game, or the whole site. Null for no score: nothing
 * yet, or too few rounds to judge.
 */
final class BoardScoreQuery
{
    public function score(EngagementBoard $board, int $userId, string $period): ?int
    {
        // A game's facts carry its id.
        $game = $board->game_id === null ? null : (string) $board->game_id;

        $score = match ($board->measure) {
            EngagementBoard::POINTS => (int) $this->facts($board, $userId, $period, EngagementSignal::GamePoints, $game)->sum('value'),
            EngagementBoard::ACCURACY => $this->accuracy($board, $userId, $period, $game),
            default => $this->xp($board, $userId, $period, $game),
        };

        return $score === null || ($score <= 0 && $board->measure !== EngagementBoard::ACCURACY) ? null : $score;
    }

    /** Whether a fact the board counts came for the member since a moment: a cheap look before the score is read again. */
    public function changedSince(EngagementBoard $board, int $userId, mixed $since): bool
    {
        if ($since === null) {
            return true;
        }

        // XP taken back — a medal revoked, a report reopened — leaves no new entry, but the member's total is counted
        // again then, and their profile with it.
        if ($board->measure === EngagementBoard::XP) {
            return EngagementXpEntry::query()->where('user_id', $userId)->where('created_at', '>=', $since)->exists()
                || EngagementProfile::query()->whereKey($userId)->where('updated_at', '>=', $since)->exists();
        }

        $signal = $board->measure === EngagementBoard::POINTS ? EngagementSignal::GamePoints : EngagementSignal::RoundAnswered;

        return EngagementFact::query()->where('user_id', $userId)->where('signal', $signal->value)->where('created_at', '>=', $since)->exists();
    }

    private function accuracy(EngagementBoard $board, int $userId, string $period, ?string $game): ?int
    {
        $answered = $this->facts($board, $userId, $period, EngagementSignal::RoundAnswered, $game);
        $total = (clone $answered)->count();

        if ($total < max(1, $board->min_rounds)) {
            return null;
        }

        return intdiv((clone $answered)->where('filters->outcome', 'right')->count() * 10_000, $total);
    }

    private function xp(EngagementBoard $board, int $userId, string $period, ?string $game): int
    {
        [$start, $end] = $board->bounds($period);

        return (int) EngagementXpEntry::query()
            ->join('engagement_facts', 'engagement_facts.id', '=', 'engagement_xp_entries.fact_id')
            ->where('engagement_xp_entries.user_id', $userId)
            ->when($start !== null, fn (Builder $query) => $query->where('engagement_facts.occurred_at', '>=', $start))
            ->when($end !== null, fn (Builder $query) => $query->where('engagement_facts.occurred_at', '<', $end))
            ->when($game !== null, fn (Builder $query) => $query->where('engagement_facts.filters->game', $game))
            ->sum('engagement_xp_entries.xp');
    }

    /** @return Builder<EngagementFact> */
    private function facts(EngagementBoard $board, int $userId, string $period, EngagementSignal $signal, ?string $game): Builder
    {
        [$start, $end] = $board->bounds($period);

        return EngagementFact::query()
            ->where('user_id', $userId)
            ->where('signal', $signal->value)
            ->when($start !== null, fn (Builder $query) => $query->where('occurred_at', '>=', $start))
            ->when($end !== null, fn (Builder $query) => $query->where('occurred_at', '<', $end))
            ->when($game !== null, fn (Builder $query) => $query->where('filters->game', $game));
    }
}
