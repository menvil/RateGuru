<?php

namespace App\Actions\Games;

use App\Actions\Games\Concerns\LocksAttemptOnDuel;
use App\Enums\GameAnswerOutcome;
use App\Enums\GameDuelStatus;
use App\Enums\GameEventType;
use App\Exceptions\Games\CannotPlayGameException;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameDuelAnswer;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Play\GameVisitor;
use App\Support\Games\Scoring\GameScorer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Records a player's pick in a round of a fight, as RecordGameAnswerAction
 * records the game's: only while the attempt stands on its Duel, only the
 * round the fight stands on, the attempt and the fight locked, a repeat
 * getting the answer already recorded, the outcome read
 * from the version's frozen set — never from the browser, never from today's
 * votes. The last pick ends the fight: won when the player matched as many
 * rounds as the rival's target or more, a tie counting for the player.
 */
final class RecordDuelAnswerAction
{
    use LocksAttemptOnDuel;

    public function __construct(
        private readonly ActionRateLimiter $limiter,
        private readonly GameEventRecorder $events,
        private readonly SiteFacts $facts,
    ) {}

    /** @throws CannotPlayGameException */
    public function handle(GameAttempt $attempt, GameVisitor $visitor, int $duelId, int $roundIndex, int $position): GameDuelAnswer
    {
        [$most, $per] = config('games.rate_limits.answer');
        $this->limiter->hitOrFail(RateLimitKey::gameVisitorAction('game-answer', $visitor->identityKey()), (int) $most, (int) $per);

        return DB::transaction(function () use ($attempt, $visitor, $duelId, $roundIndex, $position): GameDuelAnswer {
            [$locked, , $ladder] = $this->lockAttemptOnDuel($attempt);
            $duel = GameDuel::query()->whereKey($duelId)->where('attempt_id', $locked->id)->lockForUpdate()->first();

            if ($duel === null) {
                throw CannotPlayGameException::becauseAttemptIsOver();
            }

            $existing = GameDuelAnswer::query()->where('duel_id', $duel->id)->where('round_index', $roundIndex)->first();

            if ($existing !== null) {
                return $existing;
            }

            $set = $ladder->set($duel->set_key);
            $round = $set?->rounds[$roundIndex] ?? null;

            if ($duel->status !== GameDuelStatus::Started || $roundIndex !== $duel->rounds_answered || $set === null || $round === null || $round->option($position) === null) {
                throw CannotPlayGameException::becauseAttemptIsOver();
            }

            $judged = GameScorer::judge($round, $position, $set->pointsPerRound);

            $answer = new GameDuelAnswer;
            $answer->forceFill([
                'duel_id' => $duel->id,
                'round_index' => $roundIndex,
                'round_key' => $round->key,
                'option_position' => $position,
                'outcome' => $judged->outcome,
                'answered_at' => now(),
            ])->save();

            $duel->forceFill([
                'rounds_answered' => $roundIndex + 1,
                'player_matches' => $duel->player_matches + ($judged->outcome === GameAnswerOutcome::Correct ? 1 : 0),
            ]);

            if ($roundIndex + 1 === count($set->rounds)) {
                $won = DuelLadderState::wins($duel->player_matches, $duel->target);
                $duel->forceFill(['status' => $won ? GameDuelStatus::Won : GameDuelStatus::Lost, 'completed_at' => now()]);
                $this->events->record(GameEventType::DuelFinished, (int) $locked->game_id, $visitor, attempt: $locked, detail: ['round_index' => $duel->rung, 'provider' => $won ? 'won' : 'lost']);

                $ladderCompleted = $won && $duel->rung === count($ladder->rungs) - 1;

                if ($ladderCompleted) {
                    $this->events->record(GameEventType::LadderCompleted, (int) $locked->game_id, $visitor, attempt: $locked, detail: ['round_index' => $duel->rung]);
                }

                $this->facts->duelFinished($visitor, $locked, (int) $duel->id, $won, $ladderCompleted, CarbonImmutable::now());
            }

            $duel->save();
            $locked->forceFill(['last_activity_at' => now()])->save();

            return $answer;
        });
    }
}
