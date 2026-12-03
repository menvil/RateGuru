<?php

namespace App\Livewire\Concerns;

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
use App\Support\Games\Duel\DuelFight;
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
    /** The guest asked for the rival behind the gate: the gate is on screen. */
    #[Locked]
    public bool $gateOpen = false;

    /** The save block's screen the page drew last: the only screen a click counts. */
    #[Locked]
    public ?string $saveScreen = null;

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

    /** The next rival up the ladder; a guest sees the gate first when the rival stands behind it. */
    public function fight(): void
    {
        $attempt = $this->duelAttempt();

        if ($attempt === null) {
            return;
        }

        if (! $this->gateOpen && $this->ladderState($attempt)?->gated === true) {
            $this->gateOpen = true;
            $game = $this->game();

            if ($game !== null) {
                app(RecordGameInteractionAction::class)->handle(GameEventType::GateViewed, $game, $this->visitor(), $attempt, $this->versionId);
            }

            return;
        }

        $this->startFight($attempt, false);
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
            $this->gateOpen = false;
        } catch (CannotPlayGameException $exception) {
            // A guest the gate holds stays on it; any other refusal draws where the attempt stands.
            if ($exception->reason !== 'account_needed') {
                $this->gateOpen = false;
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

        if ($attempt === null || $fight === null || $fight->status !== GameDuelStatus::Started) {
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

        $fights = $attempt->duels()->get()->map(fn (GameDuel $fight): DuelFight => $fight->fight())->values()->all();

        return DuelLadderState::of($snapshot->duel, DuelStepSettings::of($step->settings), $fights, ! $this->visitor()->isAnonymous() || $attempt->user_id !== null);
    }
}
