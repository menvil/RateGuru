<?php

namespace App\Livewire\Concerns;

use App\Actions\Games\GameSignupFormRecorder;
use App\Actions\Games\MoveGameAttemptAction;
use App\Actions\Games\RecordDuelAnswerAction;
use App\Actions\Games\RecordGameInteractionAction;
use App\Actions\Games\StartDuelAction;
use App\Enums\GameDuelStatus;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Exceptions\Abuse\RateLimitExceededException;
use App\Exceptions\Games\CannotPlayGameException;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\GameFlowRunner;
use Livewire\Attributes\Locked;

/**
 * A Duel, played on the game page (PlayGame): the challenge on the result
 * taken up, the ladder's fights started — a guest meeting the gate on the
 * way to the rival behind it — each pick sent with the round on screen, and
 * a rematch after a loss. Everything that counts is the server's: which
 * rival, which set, what a pick matched (StartDuelAction,
 * RecordDuelAnswerAction); the page draws where the fights say the player
 * stands. Going on from the Duel is the flow's own continue().
 */
trait PlaysDuel
{
    /**
     * The won fight a guest went on from to the gate: the gate is on screen
     * while it is the attempt's last fight, so it never outlives the fight —
     * nor the attempt — it was opened after.
     */
    #[Locked]
    public ?int $gateAfter = null;

    /** The save block's screen the page drew last: the only screen a click counts. */
    #[Locked]
    public ?string $saveScreen = null;

    /** The fight the page drew last: the only one a pick counts in. */
    #[Locked]
    public ?int $fightOnScreen = null;

    /** The challenge on the result taken up: on to the Duel. */
    public function acceptDuel(): void
    {
        $attempt = $this->attempt();

        if ($attempt === null || $this->currentType() !== GameFlowStepType::FullResult) {
            return;
        }

        try {
            $this->stepKey = (string) app(MoveGameAttemptAction::class)->handle($attempt, $this->visitor(), $this->stepKey, acceptDuel: true);
        } catch (CannotPlayGameException) {
            $this->stepKey = (string) $attempt->fresh()?->current_step_key;
        }
    }

    /**
     * The next rival up the ladder. A guest whose next rival stands behind
     * the gate gets the gate instead, however often they ask: only Not now
     * (skipGate) goes past it.
     */
    public function fight(): void
    {
        $attempt = $this->duelAttempt();
        $state = $attempt === null ? null : $this->ladderState($attempt);

        if ($attempt === null || $state === null) {
            return;
        }

        if (! $state->gated) {
            $this->startFight($attempt, false);

            return;
        }

        $after = $state->current?->id;

        if ($after !== null && $this->gateAfter !== $after) {
            $this->gateAfter = $after;
            $visitor = $this->visitor();
            $game = $this->game();

            if ($game !== null) {
                app(RecordGameInteractionAction::class)->handle(GameEventType::GateViewed, $game, $visitor, $attempt, $this->versionId);
            }

            // The gate holds the sign-up: a form shown, for the funnel.
            app(GameSignupFormRecorder::class)->shownOnScreen($attempt, $visitor);
        }
    }

    /** Not now at the gate: on to the rival behind it, where the gate lets a guest fight without an account. */
    public function skipGate(): void
    {
        $attempt = $this->duelAttempt();
        $state = $attempt === null ? null : $this->ladderState($attempt);

        if ($attempt !== null && $state !== null && $state->gated && $state->current !== null && $this->gateAfter === $state->current->id) {
            $this->startFight($attempt, false);
        }
    }

    /** The same rival again after a loss, on a set the player hasn't fought it on. */
    public function rematch(): void
    {
        $attempt = $this->duelAttempt();

        if ($attempt !== null) {
            $this->startFight($attempt, true);
        }
    }

    private function startFight(GameAttempt $attempt, bool $rematch): void
    {
        try {
            app(StartDuelAction::class)->handle($attempt, $this->visitor(), $rematch);
            // A new fight starts clean: no gate, no reveal of the fight before.
            $this->gateAfter = null;
            $this->reveal = null;
        } catch (CannotPlayGameException $exception) {
            // A guest the gate holds stays on it; any other refusal draws where the attempt stands.
            if ($exception->reason !== 'account_needed') {
                $this->gateAfter = null;
                $this->stepKey = (string) $attempt->fresh()?->current_step_key;
            }
        } catch (RateLimitExceededException $exception) {
            $this->dispatch('toast', message: $exception->getMessage());
        }
    }

    /** A pick in the fight under way, for the round on screen as the page sends it along. */
    private function chooseInFight(int $position, mixed $round): void
    {
        $attempt = $this->duelAttempt();
        $fight = $attempt === null ? null : GameDuel::query()->where('attempt_id', $attempt->id)->latest('id')->first();

        // A tab still showing a fight another tab has since ended answers nothing in the one after it.
        if ($attempt === null || $fight === null || $fight->status !== GameDuelStatus::Started || (int) $fight->id !== $this->fightOnScreen) {
            return;
        }

        $index = $fight->rounds_answered;

        // A tab still showing a round another tab already answered answers nothing.
        if ($round !== null && (! is_numeric($round) || (int) $round !== $index)) {
            return;
        }

        try {
            $answer = app(RecordDuelAnswerAction::class)->handle($attempt, $this->visitor(), (int) $fight->id, $index, $position);
        } catch (CannotPlayGameException) {
            $this->stepKey = (string) $attempt->fresh()?->current_step_key;

            return;
        } catch (RateLimitExceededException $exception) {
            $this->dispatch('toast', message: $exception->getMessage());

            return;
        }

        $rounds = $this->snapshot()->duel?->set($fight->set_key)->rounds ?? [];

        $this->reveal = [
            'duel' => (int) $fight->id,
            'round' => $index,
            'position' => $answer->option_position,
            'answer' => ($rounds[$index] ?? null)?->answer,
            'outcome' => $answer->outcome->value,
            'last' => $index + 1 >= count($rounds),
        ];
    }

    /** The attempt on screen while it stands on the Duel. */
    private function duelAttempt(): ?GameAttempt
    {
        $attempt = $this->attempt();

        return $attempt !== null && $attempt->isCompleted() && $this->currentType() === GameFlowStepType::Duel ? $attempt : null;
    }

    /** Where the attempt stands on the Duel, as the server would start its next fight. */
    private function ladderState(GameAttempt $attempt): ?DuelLadderState
    {
        $snapshot = $this->snapshot();
        $step = GameFlowRunner::ofType($snapshot->flowSteps(), GameFlowStepType::Duel);

        if ($snapshot->duel === null || $step === null) {
            return null;
        }

        return DuelLadderState::ofAttempt($snapshot->duel, DuelStepSettings::of($step->settings), $attempt->duels()->get(), $attempt, $this->visitor());
    }
}
