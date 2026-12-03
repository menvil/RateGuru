<?php

namespace App\Livewire\Concerns;

use App\Enums\GameAnswerOutcome;
use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Enums\GameFlowStepType;
use App\Support\Games\Duel\DuelFight;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Scoring\GameScorer;
use Livewire\Attributes\Locked;

/**
 * A Duel played in a preview (PreviewGame): the challenge taken up, the
 * ladder's fights, the gate, a rematch — by the rules the game plays them
 * (DuelLadderState), the picks judged against the version's frozen sets.
 * Nothing is recorded: the fights live in the page's own locked state.
 */
trait PreviewsDuel
{
    /**
     * The Duel's fights so far, in the order they began.
     *
     * @var list<array{rung: int, persona: int, set: string, target: int, rematch: bool, status: string, picks: list<array{position: int, outcome: string}>}>
     */
    #[Locked]
    public array $fights = [];

    /** The fight the gate was opened after, numbered from 1 (PreviewAttempt). */
    #[Locked]
    public ?int $gateAfter = null;

    public function acceptDuel(): void
    {
        if ($this->stepType() !== GameFlowStepType::FullResult) {
            return;
        }

        $this->stepKey = (string) GameFlowRunner::after($this->snapshot()->flowSteps(), $this->flowVisitor(), $this->stepKey, intoDuel: true)?->key;
    }

    public function fight(): void
    {
        $state = $this->previewLadder();

        if ($state === null) {
            return;
        }

        if ($state->gated) {
            $this->gateAfter = $state->current?->id;

            return;
        }

        $this->startPreviewFight($state, false);
    }

    public function skipGate(): void
    {
        $state = $this->previewLadder();

        if ($state === null || ! $state->gated || $this->gateAfter !== $state->current?->id) {
            return;
        }

        if (! DuelLadderState::mayStart($state, $this->previewSettings())) {
            $this->dispatch('toast', message: 'Preview: here the guest would need an account to fight on.');

            return;
        }

        $this->startPreviewFight($state, false);
    }

    public function rematch(): void
    {
        $state = $this->previewLadder();

        if ($state !== null && $state->phase === GameDuelPhase::Lost && $state->rematch !== null) {
            $this->startPreviewFight($state, true);
        }
    }

    private function startPreviewFight(DuelLadderState $state, bool $rematch): void
    {
        $ladder = $this->snapshot()->duel;

        if ($ladder === null) {
            return;
        }

        if ($rematch && $state->current !== null && $state->rematch !== null) {
            $fight = ['rung' => $state->current->rung, 'persona' => $state->current->persona, 'set' => $state->rematch, 'target' => $ladder->set($state->rematch)?->matchesOf($state->current->persona) ?? 0, 'rematch' => true];
        } elseif ($state->next !== null && isset($ladder->rungs[$state->next])) {
            $rung = $ladder->rungs[$state->next];
            $fight = ['rung' => $state->next, 'persona' => $rung['persona'], 'set' => $rung['set'], 'target' => $rung['target'], 'rematch' => false];
        } else {
            return;
        }

        $this->fights[] = [...$fight, 'status' => GameDuelStatus::Started->value, 'picks' => []];
        $this->gateAfter = null;
        $this->reveal = null;
    }

    /** A pick in the fight under way, judged as the game judges it, and its reveal. */
    private function chooseInPreviewFight(int $position): void
    {
        $at = count($this->fights) - 1;
        $fight = $this->fights[$at] ?? null;
        $set = $fight === null ? null : $this->snapshot()->duel?->set($fight['set']);
        $index = $fight === null ? 0 : count($fight['picks']);
        $round = $set?->rounds[$index] ?? null;

        if ($fight === null || $set === null || $round === null || $fight['status'] !== GameDuelStatus::Started->value || $round->option($position) === null) {
            return;
        }

        $judged = GameScorer::judge($round, $position, $set->pointsPerRound);
        $fight['picks'][] = ['position' => $position, 'outcome' => $judged->outcome->value];
        $last = $index + 1 >= count($set->rounds);

        if ($last) {
            $matches = count(array_filter($fight['picks'], fn (array $pick): bool => $pick['outcome'] === GameAnswerOutcome::Correct->value));
            $fight['status'] = ($matches >= $fight['target'] ? GameDuelStatus::Won : GameDuelStatus::Lost)->value;
        }

        $this->fights[$at] = $fight;
        $this->reveal = ['duel' => $at + 1, 'round' => $index, 'position' => $position, 'answer' => $round->answer, 'outcome' => $judged->outcome->value, 'last' => $last];
    }

    /** Where the preview stands on the Duel, as the game would work it out. */
    private function previewLadder(): ?DuelLadderState
    {
        $ladder = $this->snapshot()->duel;

        if ($ladder === null || $this->stepType() !== GameFlowStepType::Duel) {
            return null;
        }

        $fights = [];

        foreach ($this->fights as $index => $fight) {
            $matches = count(array_filter($fight['picks'], fn (array $pick): bool => $pick['outcome'] === GameAnswerOutcome::Correct->value));
            $fights[] = new DuelFight($index + 1, $fight['rung'], $fight['persona'], $fight['set'], $fight['target'], $fight['rematch'], GameDuelStatus::from($fight['status']), $matches, count($fight['picks']));
        }

        return DuelLadderState::of($ladder, $this->previewSettings(), $fights, $this->visitorMode === 'authenticated');
    }

    private function previewSettings(): DuelStepSettings
    {
        return DuelStepSettings::of(GameFlowRunner::ofType($this->snapshot()->flowSteps(), GameFlowStepType::Duel)->settings ?? []);
    }

    private function stepType(): ?GameFlowStepType
    {
        return GameFlowRunner::find($this->snapshot()->flowSteps(), $this->stepKey)?->type;
    }
}
