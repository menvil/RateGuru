<?php

namespace App\Actions\Games;

use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Enums\GameEventType;
use App\Exceptions\Games\CannotPlayGameException;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Support\AbuseGuards\ActionRateLimiter;
use App\Support\AbuseGuards\RateLimitKey;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Play\GameVisitor;
use Illuminate\Support\Facades\DB;

/**
 * Starts the next fight of an attempt's Duel: the next rival up the ladder,
 * or — after a loss — a rematch with the same rival on a set it answered
 * that the attempt hasn't fought it on. The server alone decides which rival
 * and set, from the version's frozen ladder and the attempt's fights; the
 * browser only asks for the next fight or a rematch. A fight already under
 * way is the one returned. A guest at the gate goes on only while the gate
 * lets them fight without an account.
 */
final class StartDuelAction
{
    public function __construct(
        private readonly ActionRateLimiter $limiter,
        private readonly GameEventRecorder $events,
    ) {}

    /** @throws CannotPlayGameException */
    public function handle(GameAttempt $attempt, GameVisitor $visitor, bool $rematch = false): GameDuel
    {
        [$most, $per] = config('games.rate_limits.start');
        $this->limiter->hitOrFail(RateLimitKey::gameVisitorAction('game-duel', $visitor->identityKey()), (int) $most, (int) $per);

        return DB::transaction(function () use ($attempt, $visitor, $rematch): GameDuel {
            $locked = GameAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first();
            $snapshot = $locked?->version->read();
            $step = $snapshot?->duelStep();

            if ($locked === null || $snapshot?->duel === null || $step === null || ! $locked->isCompleted() || $locked->current_step_key !== $step->key) {
                throw CannotPlayGameException::becauseAttemptIsOver();
            }

            $settings = DuelStepSettings::of($step->settings);
            $fights = $locked->duels()->get();
            $state = DuelLadderState::of($snapshot->duel, $settings, $fights->map(fn (GameDuel $fight): array => $fight->fight())->all(), $locked->user_id !== null);

            if ($state->phase === GameDuelPhase::Round) {
                return $fights->last();
            }

            if ($rematch) {
                if ($state->phase !== GameDuelPhase::Lost || $state->rematch === null || $state->current === null) {
                    throw CannotPlayGameException::becauseAttemptIsOver();
                }

                $rung = $state->current['rung'];
                $persona = $state->current['persona'];
                $set = $state->rematch;
                $target = $snapshot->duel->set($set)?->matchesOf($persona) ?? 0;
            } else {
                if ($state->next === null) {
                    throw CannotPlayGameException::becauseAttemptIsOver();
                }

                if (! DuelLadderState::mayStart($state, $settings)) {
                    throw CannotPlayGameException::becauseAccountIsNeeded();
                }

                $rival = $snapshot->duel->rungs[$state->next];
                $rung = $state->next;
                $persona = $rival['persona'];
                $set = $rival['set'];
                $target = $rival['target'];
            }

            $duel = new GameDuel;
            $duel->forceFill([
                'attempt_id' => $locked->id,
                'rung' => $rung,
                'persona_user_id' => $persona,
                'set_key' => $set,
                'target' => $target,
                'is_rematch' => $rematch,
                'status' => GameDuelStatus::Started,
                'started_at' => now(),
            ])->save();

            $locked->forceFill(['last_activity_at' => now()])->save();

            if ($state->gated && ! $rematch) {
                // A guest who fights on past the gate said Not now to it.
                $this->events->record(GameEventType::GateDismissed, (int) $locked->game_id, $visitor, attempt: $locked, detail: ['round_index' => $rung]);
            }

            $this->events->record(GameEventType::DuelStarted, (int) $locked->game_id, $visitor, attempt: $locked, detail: ['round_index' => $rung, 'provider' => $rematch ? 'rematch' : 'rival']);

            return $duel;
        });
    }
}
