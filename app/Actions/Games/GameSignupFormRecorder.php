<?php

namespace App\Actions\Games;

use App\Actions\Traffic\MarkTrafficVisitAction;
use App\Actions\Traffic\RecordRegistrationStepAction;
use App\Enums\TrafficEvent;
use App\Models\GameAttempt;
use App\Support\Games\Duel\DuelSaveBlock;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;

/**
 * An anonymous visitor shown a step that asks for an account: the visit the
 * attempt came on saw a sign-up form — the game's own, which opened it and
 * is the registration form (RecordRegistrationStepAction). Recorded where the
 * attempt enters the step, the first time only.
 */
final class GameSignupFormRecorder
{
    public function __construct(
        private readonly MarkTrafficVisitAction $marks,
        private readonly RecordRegistrationStepAction $steps,
    ) {}

    /** @param  list<FlowStepDraft>  $steps  the version's flow, whose Duel decides whether its result asks */
    public function shown(GameAttempt $attempt, FlowStepDraft $step, GameVisitor $visitor, array $steps): void
    {
        if (DuelSaveBlock::asksForAccount($step, $steps)) {
            $this->shownOnScreen($attempt, $visitor);
        }
    }

    /** A screen within a step drew the sign-up: a Duel's gate. */
    public function shownOnScreen(GameAttempt $attempt, GameVisitor $visitor): void
    {
        if ($attempt->traffic_visit_id !== null && $visitor->isAnonymous()) {
            $now = CarbonImmutable::now();
            $this->marks->handle((int) $attempt->traffic_visit_id, TrafficEvent::SignupForm, $now);
            $this->steps->formShownOn((int) $attempt->traffic_visit_id, $now);
        }
    }
}
