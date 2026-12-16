<?php

namespace App\Actions\Engagement;

use App\Models\EngagementBoard;
use App\Models\EngagementBoardScore;
use App\Support\Engagement\PersonaBoardScores;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps the Personas' scores on the active leaderboards' running periods
 * (docs/architecture/engagement.md, "Leaderboards"), every hour before periods
 * close: a board starts full of Personas, scored from their Duel targets
 * (PersonaBoardScores), and members push them down as they play. Once as many
 * members play a period as the board's `personas_until`, its Personas leave
 * it; a board with 0 never has them. Their scores sit with the members', so a
 * place counts the Personas above it, and a close places them too, but no
 * fact or medal is ever theirs.
 */
final class FillBoardsWithPersonasAction
{
    /** @return int the Personas' scores kept */
    public function handle(CarbonImmutable $now): int
    {
        $kept = 0;
        // One reading of the games and the Personas' habits for every board this hour.
        $personas = app(PersonaBoardScores::class);

        foreach (EngagementBoard::query()->active()->get() as $board) {
            // A board that fails is reported and passed over: the others are filled, and it is tried again next hour.
            try {
                // The running period, and the one just over until it closes: its Personas' scores as they stood at its end.
                foreach (array_filter([$board->currentPeriod($now), $board->closingPeriod($now)]) as $period) {
                    $kept += $this->fill($personas, $board, $period, $now);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $kept;
    }

    private function fill(PersonaBoardScores $personas, EngagementBoard $board, string $period, CarbonImmutable $now): int
    {
        $members = EngagementBoard::rankedScores($board, $period, membersOnly: true)->count();
        $scores = $board->personas_until > 0 && $members < $board->personas_until ? $personas->scores($board, $period, $now) : [];
        $rows = array_map(fn (int $personaId, int $score): array => [
            'board_id' => $board->id,
            'period' => $period,
            'user_id' => $personaId,
            'score' => $score,
            'persona' => true,
            'created_at' => $now->utc(),
            'updated_at' => $now->utc(),
        ], array_keys($scores), array_values($scores));

        DB::transaction(function () use ($board, $period, $scores, $rows): void {
            // A Persona no longer filling the board — enough members play, it left the game's Duel, its account is no
            // longer a Persona's — leaves it.
            EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->where('persona', true)
                ->whereNotIn('user_id', array_keys($scores))
                ->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                EngagementBoardScore::query()->upsert($chunk, ['board_id', 'period', 'user_id'], ['score', 'persona', 'updated_at']);
            }
        });

        return count($rows);
    }
}
