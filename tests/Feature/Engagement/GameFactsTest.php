<?php

use App\Actions\Games\RecordDuelAnswerAction;
use App\Actions\Games\RecordGameAnswerAction;
use App\Actions\Games\RecordGameInteractionAction;
use App\Actions\Games\StartDuelAction;
use App\Enums\GameAnswerOutcome;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Enums\GameStatus;
use App\Livewire\Games\PlayGame;
use App\Models\EngagementFact;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitor;
use App\Support\Games\Scoring\GameScorer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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

    expect(engagementSignalsOf($owner))->toContain('game.started', 'day.active', 'round.answered', 'game.completed', 'game.points')
        ->and(EngagementFact::query()->where('owner', $owner)->where('signal', 'round.answered')->count())->toBe(2)
        // The score as a share of the best possible; the points on game.points.
        ->and(EngagementFact::query()->where('signal', 'game.completed')->sole()->value)->toBe(SiteFacts::share((int) $attempt->fresh()->score, (int) $attempt->fresh()->max_score))
        ->and(EngagementFact::query()->where('signal', 'game.points')->sole()->value)->toBe((int) $attempt->fresh()->score)
        ->and(EngagementFact::query()->where('signal', 'game.started')->sole()->filters)->toBe(['game' => (string) $draft['game']->id]);

    $round = EngagementFact::query()->where('signal', 'round.answered')->where('subject', "attempt:{$attempt->id}:round:0")->sole();

    // The draft's rounds are against the crowd.
    expect($round->filters)->toHaveKeys(['game', 'round_type'])
        ->and($round->filters['round_type'])->toBe('crowd');
});

it('marks a game perfect when every scored round came out right, and not otherwise', function (bool $allRight) {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $member = User::factory()->create();
    Livewire::actingAs($member)->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');
    $attempt = GameAttempt::query()->sole();
    $snapshot = $attempt->version->read();
    $visitor = new GameVisitor(GameAudience::Authenticated, $member->id, null);

    // The right pick of each round, by the game's own judge; the last round answered wrong when not all are to be right.
    for ($round = 0; $round < $snapshot->roundCount(); $round++) {
        $options = $snapshot->round($round);
        $right = collect(range(0, 9))->first(fn (int $position): bool => $options->option($position) !== null && GameScorer::judge($options, $position, $snapshot->pointsPerRound)->outcome === GameAnswerOutcome::Correct);
        $wrong = collect(range(0, 9))->first(fn (int $position): bool => $options->option($position) !== null && GameScorer::judge($options, $position, $snapshot->pointsPerRound)->outcome === GameAnswerOutcome::Incorrect);
        $last = $round === $snapshot->roundCount() - 1;

        app(RecordGameAnswerAction::class)->handle($attempt, $visitor, $round, $allRight || ! $last ? $right : $wrong);
    }

    expect(EngagementFact::query()->where('signal', 'game.perfect')->exists())->toBe($allRight)
        ->and(EngagementFact::query()->where('signal', 'round.answered')->get()->pluck('filters.outcome')->unique()->sort()->values()->all())
        ->toBe($allRight ? ['right'] : ['right', 'wrong']);
})->with([
    'every round right' => [true],
    'the last round wrong' => [false],
]);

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

    expect(engagementSignalsOf($owner))->toContain('game.started', 'round.answered', 'game.completed')
        ->not->toContain('day.active')
        ->and(EngagementFact::query()->whereNotNull('user_id')->whereIn('signal', ['game.started', 'round.answered', 'game.completed', 'day.active'])->exists())->toBeFalse();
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

    // Someone else opening that result and sharing it shares a game that is not theirs.
    $other = User::factory()->create();
    app(RecordGameInteractionAction::class)->handle(GameEventType::ShareClicked, $draft['game'], new GameVisitor(GameAudience::Authenticated, $other->id, null), $attempt, detail: 'copy');

    expect(EngagementFact::query()->where('signal', 'game.result_shared')->sole()->user_id)->toBe($member->id);
});

it('records a share of a game played as a guest in this browser and finished after signing in, for the member', function () {
    ProjectSettings::factory()->create();
    $draft = publishableGameDraft(1);
    liveGame($draft);
    $token = 'GuestBrowserToken00000000000000000000002';
    Livewire::withCookie((string) config('games.visitor_cookie.name'), $token)
        ->test(PlayGame::class, ['slug' => $draft['game']->slug])->call('init')->call('continue');
    $attempt = answerEveryRound(GameAttempt::query()->sole(), new GameVisitor(GameAudience::Anonymous, null, browserHashOf($token), browserHashOf($token)));
    $member = User::factory()->create();

    // Signed in a day after it started: the sign-in left the play the browser's.
    app(RecordGameInteractionAction::class)->handle(GameEventType::ShareClicked, $draft['game'], new GameVisitor(GameAudience::Authenticated, $member->id, null, browserHashOf($token)), $attempt->fresh(), detail: 'copy');
    // Another browser's member shares nothing of it.
    app(RecordGameInteractionAction::class)->handle(GameEventType::ShareClicked, $draft['game'], new GameVisitor(GameAudience::Authenticated, User::factory()->create()->id, null, browserHashOf('AnotherBrowserToken000000000000000000001')), $attempt->fresh(), detail: 'copy');

    expect(EngagementFact::query()->where('signal', 'game.result_shared')->sole()->user_id)->toBe($member->id);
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

    // A second play of the version, its first duel lost.
    $other = GameAttempt::factory()->completed()->create(['version_id' => $version->id, 'visitor_hash' => $hash, 'current_step_key' => $step->key()]);
    $lost = app(StartDuelAction::class)->handle($other, $visitor);
    $rounds = count($other->version->read()->duel->set($lost->set_key)->rounds);

    for ($round = 0; $round < $rounds; $round++) {
        app(RecordDuelAnswerAction::class)->handle($other, $visitor, $lost->id, $round, 1);
    }

    expect(EngagementFact::query()->where('signal', 'duel.lost')->sole()->subject)->toBe("duel:{$lost->id}")
        ->and(EngagementFact::query()->where('signal', 'duel.won')->count())->toBe(2)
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

it('counts the first page after the member midnight as the site opened that day, whatever the visit throttle says', function () {
    // Midnight in Tokyo is 15:00 UTC: the member's own midnight, not UTC's.
    $member = User::factory()->create(['timezone' => 'Asia/Tokyo']);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 14:58:00'));
    $this->actingAs($member)->get('/')->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:01:00'));
    $this->actingAs($member)->get('/')->assertOk();

    expect(EngagementFact::query()->where('signal', 'site.opened')->orderBy('subject')->pluck('subject')->all())->toBe(['day:2026-12-10', 'day:2026-12-11']);
});

it('tries the site opened again on the next page when its fact could not be written', function () {
    $member = User::factory()->create();
    $failing = true;
    DB::listen(function ($query) use (&$failing): void {
        if ($failing && str_contains($query->sql, 'insert') && str_contains($query->sql, 'engagement_facts')) {
            throw new RuntimeException('The database is away.');
        }
    });

    $this->actingAs($member)->get('/')->assertOk();
    $failing = false;
    $this->travel(1)->minutes();
    $this->actingAs($member)->get('/')->assertOk();

    expect(EngagementFact::query()->where('signal', 'site.opened')->count())->toBe(1);
});
