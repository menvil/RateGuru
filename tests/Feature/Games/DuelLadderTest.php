<?php

use App\Actions\Games\ClaimGuestGameAttemptsAction;
use App\Actions\Games\MoveGameAttemptAction;
use App\Actions\Games\RecordDuelAnswerAction;
use App\Actions\Games\StartDuelAction;
use App\Enums\GameAccountOutcome;
use App\Enums\GameAudience;
use App\Enums\GameDuelGateMode;
use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Exceptions\Games\CannotPlayGameException;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameEvent;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Games\Duel\DuelFight;
use App\Support\Games\Duel\DuelLadderState;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\GameFlowRunner;
use App\Support\Games\Play\GameVisitor;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
    $this->alex = User::factory()->persona()->create(['username' => 'alex']);
    $this->boss = User::factory()->persona()->create(['username' => 'jessica']);
    $first = duelSetAnsweredBy($this->draft, 'Duel A', $this->alex, 1);
    $bossSet = duelSetAnsweredBy($this->draft, 'Duel B', $this->boss, 2);
    $this->rematch = duelSetAnsweredBy($this->draft, 'Rematch', $this->alex, 1);
    $this->step = addDuelStep($this->draft, "{$this->alex->id}:{$first->id},{$this->boss->id}:{$bossSet->id}", (string) $this->rematch->id);
    $this->version = frozenDuelVersion($this->draft);
    $this->draft['game']->forceFill(['status' => GameStatus::Live])->save();
    $this->visitor = new GameVisitor(GameAudience::Anonymous, null, str_repeat('v', 64));
});

/** A guest's attempt of the version, done with the game and standing on its Duel. */
function attemptOnDuel(GameVersion $version, string $stepKey, ?int $userId = null): GameAttempt
{
    return GameAttempt::factory()->completed()->create(['version_id' => $version->id, 'visitor_hash' => str_repeat('v', 64), 'user_id' => $userId, 'current_step_key' => $stepKey]);
}

/** Plays a fight to its end: A in the first `$right` rounds — the crowd's pick — and B after. */
function fightDuel(GameAttempt $attempt, GameVisitor $visitor, GameDuel $duel, int $right): GameDuel
{
    $rounds = count($attempt->version->read()->duel->set($duel->set_key)->rounds);

    for ($round = 0; $round < $rounds; $round++) {
        app(RecordDuelAnswerAction::class)->handle($attempt, $visitor, $duel->id, $round, $round < $right ? 0 : 1);
    }

    return $duel->fresh();
}

function ladderState(GameAttempt $attempt): DuelLadderState
{
    $snapshot = $attempt->version->read();

    $step = GameFlowRunner::ofType($snapshot->flowSteps(), GameFlowStepType::Duel);

    return DuelLadderState::of($snapshot->duel, DuelStepSettings::of($step->settings), $attempt->duels()->get()->map(fn (GameDuel $duel): DuelFight => $duel->fight())->values()->all(), $attempt->fresh()->user_id !== null);
}

it('climbs the ladder: each rival in turn, a tie counted for the player, the boss last', function () {
    $attempt = attemptOnDuel($this->version, $this->step->key());

    expect(ladderState($attempt)->phase)->toBe(GameDuelPhase::Ladder);

    $first = app(StartDuelAction::class)->handle($attempt, $this->visitor);

    expect([$first->rung, $first->persona_user_id, $first->target])->toBe([0, $this->alex->id, 1])
        ->and(app(StartDuelAction::class)->handle($attempt, $this->visitor)->id)->toBe($first->id);

    // One right against a target of one: a tie, the player's.
    // The win first; the gate stands before the boss, its next rival.
    expect(fightDuel($attempt, $this->visitor, $first, 1)->status)->toBe(GameDuelStatus::Won)
        ->and(ladderState($attempt)->phase)->toBe(GameDuelPhase::Won)
        ->and(ladderState($attempt)->gated)->toBeTrue()
        ->and(ladderState($attempt)->next)->toBe(1);

    $boss = app(StartDuelAction::class)->handle($attempt, $this->visitor);

    expect([$boss->rung, $boss->target])->toBe([1, 2])
        ->and(fightDuel($attempt, $this->visitor, $boss, 2)->status)->toBe(GameDuelStatus::Won)
        ->and(ladderState($attempt)->phase)->toBe(GameDuelPhase::Champion)
        ->and(GameEvent::query()->where('attempt_id', $attempt->id)->pluck('type')->all())->toContain(GameEventType::GateDismissed, GameEventType::LadderCompleted);
});

it('keeps a guest from the boss without an account when the gate asks for one, and lets them on once they have it', function () {
    $settings = $this->version->read()->toArray();
    $settings['flow']['steps'][3]['settings']['gate_mode'] = GameDuelGateMode::AccountOnly->value;
    GameVersion::query()->whereKey($this->version->id)->toBase()->update(['snapshot' => json_encode($settings)]);
    $version = GameVersion::query()->find($this->version->id);
    $attempt = attemptOnDuel($version, $this->step->key());
    fightDuel($attempt, $this->visitor, app(StartDuelAction::class)->handle($attempt, $this->visitor), 2);

    expect(fn () => app(StartDuelAction::class)->handle($attempt->fresh(), $this->visitor))
        ->toThrow(CannotPlayGameException::class, 'An account is needed to go on.');

    // Signing up takes the attempt, its fights with it: the player comes back to the boss.
    app(ClaimGuestGameAttemptsAction::class)->handle(User::factory()->create(), [$attempt->public_id], GameAccountOutcome::Registered);

    expect($attempt->fresh()->duels()->count())->toBe(1)
        ->and(ladderState($attempt)->next)->toBe(1)
        ->and(app(StartDuelAction::class)->handle($attempt->fresh(), $this->visitor)->rung)->toBe(1);
});

it('lets a player who signed in at the gate fight on, before the attempt is theirs', function () {
    $settings = $this->version->read()->toArray();
    $settings['flow']['steps'][3]['settings']['gate_mode'] = GameDuelGateMode::AccountOnly->value;
    GameVersion::query()->whereKey($this->version->id)->toBase()->update(['snapshot' => json_encode($settings)]);
    $attempt = attemptOnDuel(GameVersion::query()->find($this->version->id), $this->step->key());
    fightDuel($attempt, $this->visitor, app(StartDuelAction::class)->handle($attempt, $this->visitor), 2);
    $signedIn = new GameVisitor(GameAudience::Authenticated, User::factory()->create()->id, null);

    expect(app(StartDuelAction::class)->handle($attempt->fresh(), $signedIn)->rung)->toBe(1)
        ->and(GameEvent::query()->where('attempt_id', $attempt->id)->pluck('type')->all())->not->toContain(GameEventType::GateDismissed);
});

it('offers a rematch after a loss, on a set the rival answered', function () {
    $attempt = attemptOnDuel($this->version, $this->step->key());
    $lost = fightDuel($attempt, $this->visitor, app(StartDuelAction::class)->handle($attempt, $this->visitor), 0);

    expect($lost->status)->toBe(GameDuelStatus::Lost)
        ->and(ladderState($attempt)->rematch)->toBe('c'.$this->rematch->id);

    $rematch = app(StartDuelAction::class)->handle($attempt, $this->visitor, rematch: true);

    expect([$rematch->rung, $rematch->set_key, $rematch->is_rematch, $rematch->target])->toBe([0, 'c'.$this->rematch->id, true, 1]);

    fightDuel($attempt, $this->visitor, $rematch, 1);

    expect(ladderState($attempt)->phase)->toBe(GameDuelPhase::Won)
        ->and(ladderState($attempt)->next)->toBe(1);
});

it('offers no rematch once the rival\'s rematches are spent, nor for a rival that answered no rematch set', function () {
    $attempt = attemptOnDuel($this->version, $this->step->key());
    fightDuel($attempt, $this->visitor, app(StartDuelAction::class)->handle($attempt, $this->visitor), 0);
    fightDuel($attempt, $this->visitor, app(StartDuelAction::class)->handle($attempt, $this->visitor, rematch: true), 0);

    expect(ladderState($attempt)->phase)->toBe(GameDuelPhase::Lost)
        ->and(ladderState($attempt)->rematch)->toBeNull()
        ->and(fn () => app(StartDuelAction::class)->handle($attempt, $this->visitor, rematch: true))->toThrow(CannotPlayGameException::class);

    $boss = attemptOnDuel($this->version, $this->step->key());
    fightDuel($boss, $this->visitor, app(StartDuelAction::class)->handle($boss, $this->visitor), 2);
    fightDuel($boss, $this->visitor, app(StartDuelAction::class)->handle($boss, $this->visitor), 0);

    expect(ladderState($boss)->phase)->toBe(GameDuelPhase::Lost)
        ->and(ladderState($boss)->rematch)->toBeNull();
});

it('scores a fight from the frozen set alone, records a repeat once, and takes only the round it stands on', function () {
    $attempt = attemptOnDuel($this->version, $this->step->key());
    $duel = app(StartDuelAction::class)->handle($attempt, $this->visitor);
    $answer = app(RecordDuelAnswerAction::class)->handle($attempt, $this->visitor, $duel->id, 0, 0);

    expect(app(RecordDuelAnswerAction::class)->handle($attempt, $this->visitor, $duel->id, 0, 1)->id)->toBe($answer->id)
        ->and($duel->fresh()->player_matches)->toBe(1)
        ->and(fn () => app(RecordDuelAnswerAction::class)->handle($attempt, $this->visitor, $duel->id, 5, 0))->toThrow(CannotPlayGameException::class);
});

it('passes the Duel by when the result goes on without its challenge, and enters it when accepted', function () {
    $result = $this->version->read()->flowSteps()[2]->key;
    $passing = attemptOnDuel($this->version, $result);
    $accepting = attemptOnDuel($this->version, $result);

    expect(app(MoveGameAttemptAction::class)->handle($passing, $this->visitor, $result))->toBeNull()
        ->and(app(MoveGameAttemptAction::class)->handle($accepting, $this->visitor, $result, acceptDuel: true))->toBe($this->step->key());
});

it('takes no answer once the attempt has left its Duel, or its game no longer lets play go on', function () {
    $attempt = attemptOnDuel($this->version, $this->step->key());
    $duel = app(StartDuelAction::class)->handle($attempt, $this->visitor);
    $attempt->forceFill(['current_step_key' => null])->save();

    expect(fn () => app(RecordDuelAnswerAction::class)->handle($attempt, $this->visitor, $duel->id, 0, 0))->toThrow(CannotPlayGameException::class);

    $attempt->forceFill(['current_step_key' => $this->step->key()])->save();
    $attempt->game->forceFill(['status' => GameStatus::Archived])->save();

    expect(fn () => app(RecordDuelAnswerAction::class)->handle($attempt, $this->visitor, $duel->id, 0, 0))->toThrow(CannotPlayGameException::class)
        ->and($duel->fresh()->rounds_answered)->toBe(0);
});

it('starts no fight for an attempt that isn\'t on its Duel', function () {
    $attempt = attemptOnDuel($this->version, $this->version->read()->flowSteps()[2]->key);

    expect(fn () => app(StartDuelAction::class)->handle($attempt, $this->visitor))->toThrow(CannotPlayGameException::class);
});
