<?php

use App\Actions\Games\RecordDuelAnswerAction;
use App\Actions\Games\RecordGameAnswerAction;
use App\Actions\Games\RecordGameInteractionAction;
use App\Actions\Games\StartDuelAction;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Enums\GameStatus;
use App\Livewire\Games\PlayGame;
use App\Models\EngagementFact;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * What playing records for Engagement (docs/architecture/engagement.md,
 * "What the site records"): a game started, each round answered with its kind
 * and outcome, the game completed with its points — perfect when every scored
 * round came out right — a result shared, and duels won, lost and the ladder
 * completed. A member's facts are theirs; a guest's wait under their browser.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

/** @return list<string> */
function gameSignalsOf(string $owner): array
{
    return EngagementFact::query()->where('owner', $owner)->orderBy('signal')->pluck('signal')->map->value->unique()->values()->all();
}

/** Plays every round of the attempt, picking the option at $position each time. */
function answerEveryRound(GameAttempt $attempt, GameVisitor $visitor, int $position = 0): GameAttempt
{
    $rounds = $attempt->version->read()->roundCount();

    for ($round = 0; $round < $rounds; $round++) {
        app(RecordGameAnswerAction::class)->handle($attempt, $visitor, $round, $position);
    }

    return $attempt->fresh();
}

it('records a member game from its start to its result, the day active, and nothing twice', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $member = User::factory()->create();

    Livewire::actingAs($member)->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');

    $attempt = GameAttempt::query()->sole();
    $visitor = new GameVisitor(GameAudience::Authenticated, $member->id, null);
    answerEveryRound($attempt, $visitor);
    // Answering a round again is no new answer.
    app(RecordGameAnswerAction::class)->handle($attempt, $visitor, 0, 0);

    $owner = 'u:'.$member->id;

    expect(gameSignalsOf($owner))->toContain('game.started', 'day.active', 'round.answered', 'game.completed', 'game.points')
        ->and(EngagementFact::query()->where('owner', $owner)->where('signal', 'round.answered')->count())->toBe(2)
        ->and(EngagementFact::query()->where('signal', 'game.completed')->sole()->value)->toBe($attempt->fresh()->score)
        ->and(EngagementFact::query()->where('signal', 'game.started')->sole()->filters)->toBe(['game' => (string) $draft['game']->id]);

    $round = EngagementFact::query()->where('signal', 'round.answered')->where('subject', "attempt:{$attempt->id}:round:0")->sole();

    expect($round->filters)->toHaveKeys(['game', 'round_type'])
        ->and($round->filters['round_type'])->toBeIn(['crowd', 'objective']);
});

it('marks a game perfect only when every scored round came out right', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $member = User::factory()->create();
    Livewire::actingAs($member)->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');
    $attempt = GameAttempt::query()->sole();

    $done = answerEveryRound($attempt, new GameVisitor(GameAudience::Authenticated, $member->id, null));
    $perfect = EngagementFact::query()->where('signal', 'game.perfect')->exists();

    expect($perfect)->toBe($done->matches > 0 && EngagementFact::query()->where('signal', 'round.answered')->get()->every(fn (EngagementFact $fact): bool => in_array($fact->filters['outcome'] ?? 'right', ['right', 'with_crowd'], true)));
});

it('keeps a guest game under their browser, and counts no active day for it', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(1);
    liveGame($draft);
    $token = 'GuestBrowserToken00000000000000000000001';

    Livewire::withCookie((string) config('games.visitor_cookie.name'), $token)
        ->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');

    $owner = 'b:'.browserHashOf($token);
    $attempt = GameAttempt::query()->sole();
    answerEveryRound($attempt, new GameVisitor(GameAudience::Anonymous, null, browserHashOf($token), browserHashOf($token)));

    expect(gameSignalsOf($owner))->toContain('game.started', 'round.answered', 'game.completed')
        ->not->toContain('day.active')
        ->and(EngagementFact::query()->whereNotNull('user_id')->exists())->toBeFalse();
});

it('records a finished game result shared, once a play', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(1);
    liveGame($draft);
    $member = User::factory()->create();
    Livewire::actingAs($member)->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');
    $visitor = new GameVisitor(GameAudience::Authenticated, $member->id, null);
    $attempt = answerEveryRound(GameAttempt::query()->sole(), $visitor);

    app(RecordGameInteractionAction::class)->handle(GameEventType::ShareClicked, $draft['game'], $visitor, $attempt, detail: 'copy');
    $this->travel(5)->minutes();
    app(RecordGameInteractionAction::class)->handle(GameEventType::ShareClicked, $draft['game'], $visitor, $attempt, detail: 'copy');

    expect(EngagementFact::query()->where('signal', 'game.result_shared')->count())->toBe(1);
});

it('records duels won and lost, and the ladder completed with its last win', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(2);
    $alex = User::factory()->persona()->create(['username' => 'alex']);
    $boss = User::factory()->persona()->create(['username' => 'jessica']);
    $first = duelSetAnsweredBy($draft, 'Duel A', $alex, 1);
    $bossSet = duelSetAnsweredBy($draft, 'Duel B', $boss, 2);
    $rematch = duelSetAnsweredBy($draft, 'Rematch', $alex, 1);
    $step = addDuelStep($draft, "{$alex->id}:{$first->id},{$boss->id}:{$bossSet->id}", (string) $rematch->id);
    $version = frozenDuelVersion($draft);
    $draft['game']->forceFill(['status' => GameStatus::Live])->save();
    $hash = browserHashOf('GuestBrowserToken00000000000000000000001');
    $visitor = new GameVisitor(GameAudience::Anonymous, null, $hash, $hash);
    $attempt = GameAttempt::factory()->completed()->create(['version_id' => $version->id, 'visitor_hash' => $hash, 'current_step_key' => $step->key()]);

    $fight = function (GameDuel $duel, int $right) use ($attempt, $visitor): void {
        $rounds = count($attempt->version->read()->duel->set($duel->set_key)->rounds);

        for ($round = 0; $round < $rounds; $round++) {
            app(RecordDuelAnswerAction::class)->handle($attempt, $visitor, $duel->id, $round, $round < $right ? 0 : 1);
        }
    };

    $fight(app(StartDuelAction::class)->handle($attempt, $visitor), 1);
    $bossDuel = app(StartDuelAction::class)->handle($attempt, $visitor);
    $fight($bossDuel, 2);

    expect(EngagementFact::query()->where('signal', 'duel.won')->count())->toBe(2)
        ->and(EngagementFact::query()->where('signal', 'duel.ladder_completed')->sole()->subject)->toBe("attempt:{$attempt->id}")
        ->and(EngagementFact::query()->where('signal', 'duel.won')->pluck('owner')->unique()->all())->toBe(['b:'.$hash]);
});

it('records the site opened once a day of the member own', function () {
    $member = User::factory()->create();

    $this->actingAs($member)->get('/')->assertOk();
    $this->travel(10)->minutes();
    $this->actingAs($member)->get('/')->assertOk();

    expect(EngagementFact::query()->where('signal', 'site.opened')->sole()->subject)->toBe('day:2026-12-10');
});
