<?php

namespace App\Support\Games\Play;

use App\Enums\GameAnswerOutcome;
use App\Enums\GameAttemptStatus;
use App\Enums\GameAudience;
use App\Enums\GameDuelStatus;
use App\Models\GameAnswer;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameDuelAnswer;
use App\Support\Games\Scoring\GameScorer;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use Illuminate\Support\Collection;

/**
 * The picks of an admin preview as an attempt the game page can draw, scored
 * the way the game scores them — built in memory and never saved.
 */
final class PreviewAttempt
{
    /**
     * @param  array<int, array{position: int, outcome: string, points: int}>  $answers  by round
     * @param  list<array{rung: int, persona: int, set: string, target: int, rematch: bool, status: string, picks: list<array{position: int, outcome: string}>}>  $fights  a Duel's fights so far, in order
     */
    public static function of(int $gameId, GameAudience $audience, GameVersionSnapshot $snapshot, array $answers, array $fights = []): ?GameAttempt
    {
        if ($answers === []) {
            return null;
        }

        $rows = new Collection;
        $outcomes = [];

        foreach ($answers as $index => $answer) {
            $outcomes[] = $outcome = GameAnswerOutcome::from($answer['outcome']);
            $row = new GameAnswer;
            $row->forceFill(['round_index' => $index, 'option_position' => $answer['position'], 'outcome' => $outcome, 'points' => $answer['points']]);
            $rows->push($row);
        }

        $completed = count($answers) >= $snapshot->roundCount();
        $result = GameScorer::result($snapshot, $outcomes);

        $attempt = new GameAttempt;
        $attempt->forceFill([
            'game_id' => $gameId,
            'audience' => $audience,
            'status' => $completed ? GameAttemptStatus::Completed : GameAttemptStatus::Started,
            'rounds_answered' => count($answers),
            'matches' => $completed ? $result->matches : null,
            'score' => $completed ? $result->score : null,
            'max_score' => $result->maxScore,
            'profile_key' => $completed ? $result->profile?->key : null,
        ]);
        $attempt->setRelation('answers', $rows);
        $attempt->setRelation('duels', self::fights($fights));

        return $attempt;
    }

    /**
     * A Duel's fights as the page draws them, numbered from 1 in the order
     * they began, each with its picks.
     *
     * @param  list<array{rung: int, persona: int, set: string, target: int, rematch: bool, status: string, picks: list<array{position: int, outcome: string}>}>  $fights
     * @return Collection<int, GameDuel>
     */
    public static function fights(array $fights): Collection
    {
        $models = new Collection;

        foreach ($fights as $index => $fight) {
            $answers = new Collection;

            foreach ($fight['picks'] as $round => $pick) {
                $answer = new GameDuelAnswer;
                $answer->forceFill(['round_index' => $round, 'option_position' => $pick['position'], 'outcome' => GameAnswerOutcome::from($pick['outcome'])]);
                $answers->push($answer);
            }

            $model = new GameDuel;
            $model->forceFill([
                'id' => $index + 1,
                'rung' => $fight['rung'],
                'persona_user_id' => $fight['persona'],
                'set_key' => $fight['set'],
                'target' => $fight['target'],
                'is_rematch' => $fight['rematch'],
                'status' => GameDuelStatus::from($fight['status']),
                'rounds_answered' => count($fight['picks']),
                'player_matches' => count(array_filter($fight['picks'], fn (array $pick): bool => $pick['outcome'] === GameAnswerOutcome::Correct->value)),
            ]);
            $model->setRelation('answers', $answers);
            $models->push($model);
        }

        return $models;
    }
}
