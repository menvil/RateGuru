<?php

use App\Enums\AfterResult;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\GameMechanic;
use App\Enums\GameScale;
use App\Filament\Resources\Games\Analytics\GameStepsView;
use App\Filament\Resources\Games\Pages\GameAnalytics;
use App\Models\GameEvent;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Games\GameMetricsQuery;
use App\Support\Games\Analytics\GameMetricsScope;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * A game's analytics, the game step by step and After the result
 * (GameStepsView): versions of different lengths compared by the share of the
 * way and round by round, as each says its own scale; and the first thing a
 * play did once it got to its result.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(5);
    $this->first = liveGame($this->draft);
    $this->at = CarbonImmutable::parse('2026-11-19 10:00:00');
});

/** The page of the game over the last thirty days. */
function gameStepsPage(array $draft, array $filters = [])
{
    test()->actingAs($draft['admin']);

    return Livewire::withQueryParams($filters)->test(GameAnalytics::class, ['record' => $draft['game']->id]);
}

/** Each row's cells: the share, the count, and how far it is from the first version. */
function stepCells(?array $rows): array
{
    return collect($rows)->mapWithKeys(fn (array $row): array => [$row['label'] => array_map(fn (?array $cell): ?string => $cell === null ? null : trim($cell['share'].' '.$cell['count'].' '.($cell['change']['text'] ?? '')), $row['cells'])])->all();
}

/** What the plays of the versions did after the result, asked now. */
function didAfter(GameVersion ...$versions): array
{
    $now = CarbonImmutable::now();

    return app(GameMetricsQuery::class)->afterResult(new GameMetricsScope((int) $versions[0]->game_id, GameAudience::Anonymous, $now->subDays(30), $now), array_map(fn (GameVersion $version): int => $version->id, $versions), $now);
}

it('knows the way through a game by its version’s own scale', function (int $rounds, ?int $halfway) {
    expect(GameMechanic::Versus->scale())->toBe(GameScale::Rounds)
        ->and($this->first->scale())->toBe(GameScale::Rounds)
        ->and(GameScale::Rounds->halfway($rounds))->toBe($halfway);
})->with([[5, 3], [6, 3], [7, 4], [1, 1], [0, null]]);

it('compares versions of different lengths by the share of the way, and round by round', function () {
    $second = versionOfRounds($this->draft, 7);
    foreach ([[5, true], [5, false], [3, false], [1, false]] as $index => [$answered, $saw]) {
        gamePlay($this->first, 'short'.$index, $this->at, $answered, $saw);
    }
    foreach ([[7, true], [3, false]] as $index => [$answered, $saw]) {
        gamePlay($second, 'long'.$index, $this->at, $answered, $saw);
    }
    // Of players signed in, and of before these days.
    gamePlay($second, 'old', $this->at->subDays(60), 7, true);
    gamePlay($second, User::factory()->create(), $this->at, 7, true);

    $page = gameStepsPage($this->draft);
    $steps = $page->viewData('steps');

    expect(stepCells($steps['way']))->toBe([
        'Started' => ['100.0% 4', '100.0% 2'],
        'Halfway' => ['75.0% 3', '50.0% 1 −25.0 pts'],
        'To the end' => ['50.0% 2', '50.0% 1 The same'],
        'Got to the result' => ['25.0% 1', '50.0% 1 +25.0 pts'],
    ])
        ->and(array_column($steps['way'], 'sub', 'label')['Halfway'])->toBe('Round 3 · Round 4')
        ->and(array_column($steps['way'], 'sub', 'label')['To the end'])->toBe('Round 5 · Round 7')
        ->and(array_map(fn (array $cells): ?string => $cells[0], stepCells($steps['marks'])))->toBe([
            'Started' => '100.0% 4', 'Round 1' => '100.0% 4', 'Round 2' => '75.0% 3', 'Round 3' => '75.0% 3', 'Round 4' => '50.0% 2', 'Round 5' => '50.0% 2', 'Round 6' => null, 'Round 7' => null, 'Got to the result' => '25.0% 1',
        ])
        ->and(stepCells($steps['marks'])['Round 7'])->toBe([null, '50.0% 1'])
        ->and($steps['versions'])->toBe([['label' => 'V1', 'sub' => '5 rounds · 4 started'], ['label' => 'V2', 'sub' => '7 rounds · 2 started']]);

    $page->assertSee('No such step')->assertSeeHtml('data-testid="game-way-halfway"')
        // The version with the most plays, round by round, to its result.
        ->assertSeeInOrder(['Rounds reached · V1', 'Round 5', 'Got to the result', '25.0%']);
});

it('compares nothing of one version alone, chosen or the only one played', function () {
    $second = versionOfRounds($this->draft, 7);
    gamePlay($this->first, 'ann', $this->at, 5, true);
    expect(gameStepsPage($this->draft)->viewData('steps'))->toBeNull();

    gamePlay($second, 'bob', $this->at, 7, true);
    $page = gameStepsPage($this->draft);
    expect($page->viewData('steps'))->not->toBeNull();

    $page->set('version', (string) $second->id)->assertDontSeeHtml('data-testid="game-analytics-steps"');
    expect($page->viewData('after')['versions'])->toBe([['label' => 'V2', 'sub' => '1 play']]);
});

it('sets the three versions with the most plays beside each other, the earliest first', function () {
    $versions = [$this->first, versionOfRounds($this->draft, 2), versionOfRounds($this->draft, 3), versionOfRounds($this->draft, 1)];
    foreach ([2, 1, 4, 3] as $index => $plays) {
        foreach (range(1, $plays) as $play) {
            gamePlay($versions[$index], $index.'-'.$play, $this->at, 1);
        }
    }

    $steps = gameStepsPage($this->draft)->viewData('steps');
    expect(array_column($steps['versions'], 'label'))->toBe(['V1', 'V3', 'V4'])
        ->and($steps['note'])->toContain('These are the '.GameStepsView::VERSIONS.' versions with the most plays here')
        // Nobody saw a result: nothing came after it.
        ->and(gameStepsPage($this->draft)->viewData('after'))->toBeNull();
});

it('takes the latest of versions with as many plays, the one its rounds are told of among them', function () {
    $versions = [$this->first, versionOfRounds($this->draft, 2), versionOfRounds($this->draft, 3), versionOfRounds($this->draft, 4)];
    foreach ($versions as $index => $version) {
        gamePlay($version, 'p'.$index, $this->at, $version->round_count, true);
    }

    $page = gameStepsPage($this->draft);
    expect(array_column($page->viewData('steps')['versions'], 'label'))->toBe(['V2', 'V3', 'V4'])
        ->and($page->viewData('focus'))->toMatchArray(['label' => 'V4'])
        ->and($page->viewData('focus')['seen'])->toMatchArray(['reached' => '100.0%', 'count' => '1']);
});

it('says which versions open the post by themselves', function () {
    $second = versionOfRounds($this->draft, 5);
    $snapshot = $second->read()->toArray();
    $last = array_key_last($snapshot['flow']['steps']);
    $snapshot['flow']['steps'][$last]['settings'] = [...$snapshot['flow']['steps'][$last]['settings'], 'onward' => 'post', 'auto_open' => true];
    GameVersion::query()->whereKey($second->id)->toBase()->update(['snapshot' => json_encode($snapshot)]);
    foreach ([$this->first, $second] as $index => $version) {
        gamePlay($version, 'p'.$index, $this->at, 5, true, [3 => [GameEventType::Exit, 'post']]);
    }

    $page = gameStepsPage($this->draft);
    $post = fn (): array => collect($page->viewData('after')['rows'])->firstWhere('key', 'post');
    expect($post()['sub'])->toBe('V2 opens it by itself');

    $page->assertSee('V2 opens it by itself')->set('version', (string) $this->first->id);
    expect($post()['sub'])->toBeNull();
});

it('says from when on results are kept, where the period begins before', function () {
    gamePlay($this->first, 'ann', $this->at, 5, true);

    gameStepsPage($this->draft)->assertDontSee('Results are kept for')->set('period', 'all')->assertSee('Results are kept for 400 days');
});

it('says so of one version alone too, whose results are gone while its rounds are not', function () {
    gamePlay($this->first, 'ann', $this->at, 5, true);
    GameEvent::query()->delete();

    $page = gameStepsPage($this->draft)->set('version', (string) $this->first->id)->set('period', 'all');

    expect($page->viewData('steps'))->toBeNull()
        ->and($page->viewData('after'))->toBeNull()
        ->and($page->viewData('focus')['seen']['count'])->toBe('0')
        ->and($page->viewData('focus')['note'])->toEndWith('Results are kept for 400 days: of plays longer ago only the rounds are known.');
});

it('takes what is done half an hour after the result, and nothing a second later', function () {
    foreach (['ann' => 1800, 'bob' => 1801] as $who => $seconds) {
        // Five answers and the result: six seconds from the start.
        gamePlay($this->first, $who, $this->at, 5, true);
        gamePlay($this->first, $who, $this->at->addSeconds(6 + $seconds), 1);
    }

    gamePlay($this->first, 'cid', $this->at, 5, true, [1800 => GameEventType::ShareClicked]);
    gamePlay($this->first, 'dan', $this->at, 5, true, [1801 => GameEventType::ShareClicked]);

    expect(didAfter($this->first)[$this->first->id])->toEqualCanonicalizing(['replay' => 1, 'share' => 1, 'left' => 2]);
});

it('colours a difference only once it is unlikely to be chance', function () {
    $second = versionOfRounds($this->draft, 5);
    foreach (range(1, 40) as $play) {
        gamePlay($this->first, 'a'.$play, $this->at, $play <= 12 ? 5 : ($play <= 21 ? 3 : 1));
        gamePlay($second, 'b'.$play, $this->at, $play <= 30 ? 5 : 1);
    }

    $cells = fn (string $key): array => collect(gameStepsPage($this->draft)->viewData('steps')['way'])->firstWhere('key', $key)['cells'][1]['change'];
    expect($cells('last'))->toBe(['text' => '+45.0 pts', 'tone' => 'up'])
        ->and($cells('halfway')['tone'])->toBe('up');

    // 59 of 80 against 30 of 40: it may be chance.
    foreach (range(1, 40) as $play) {
        gamePlay($this->first, 'c'.$play, $this->at, $play <= 38 ? 3 : 1);
    }
    expect($cells('halfway'))->toBe(['text' => '+1.2 pts', 'tone' => '']);
});

it('colours a fall to nearly nobody as well', function () {
    $second = versionOfRounds($this->draft, 5);
    foreach (range(1, 60) as $play) {
        gamePlay($this->first, 'a'.$play, $this->at, 5);
        gamePlay($second, 'b'.$play, $this->at, $play <= 9 ? 5 : 1);
    }

    expect(collect(gameStepsPage($this->draft)->viewData('steps')['way'])->firstWhere('key', 'last')['cells'][1]['change'])->toBe(['text' => '−85.0 pts', 'tone' => 'down']);
});

it('tells what a play did first once it got to its result', function (AfterResult $act, array $did) {
    gamePlay($this->first, 'ann', $this->at, 5, true, $did);

    expect(didAfter($this->first))->toBe([$this->first->id => [$act->value => 1]]);
})->with([
    'nothing' => [AfterResult::Left, []],
    'to a post' => [AfterResult::Post, [4 => [GameEventType::Exit, 'post'], 5 => GameEventType::PostOpened, 60 => GameEventType::ShareClicked]],
    'to the feed' => [AfterResult::Feed, [4 => [GameEventType::Exit, 'feed']]],
    'to a page' => [AfterResult::Page, [4 => [GameEventType::Exit, 'page']]],
    'to the next game' => [AfterResult::NextGame, [4 => [GameEventType::Exit, 'next_game']]],
    'shared, then went on' => [AfterResult::Share, [4 => GameEventType::ShareClicked, 9 => [GameEventType::Exit, 'feed']]],
    'took the Duel' => [AfterResult::Duel, [4 => [GameEventType::StepViewed, GameFlowStepType::Duel->value], 90 => GameEventType::DuelStarted]],
    'began to sign up' => [AfterResult::SignUp, [4 => GameEventType::RegistrationCtaClicked]],
    'left an email' => [AfterResult::Email, [4 => GameEventType::EmailCaptured]],
    // Nothing is done by going on alone.
    'went on to the next step' => [AfterResult::Left, [3 => [GameEventType::StepViewed, GameFlowStepType::Registration->value]]],
    // Left on the way to the result, as where it asks for one.
    'did it before the result' => [AfterResult::Post, [-1 => GameEventType::EmailCaptured, 4 => [GameEventType::Exit, 'post']]],
    'too long after' => [AfterResult::Left, [1801 => GameEventType::ShareClicked]],
    'just in time' => [AfterResult::Share, [1800 => GameEventType::ShareClicked]],
]);

it('counts another play begun after the result as what the one before it did', function () {
    gamePlay($this->first, 'ann', $this->at, 5, true);
    gamePlay($this->first, 'ann', $this->at->addMinutes(5), 5, true);
    // Nobody else's, and nothing of another game.
    gamePlay($this->first, 'bob', $this->at, 5, true);
    gamePlay(liveGame(publishableGameDraft(1)), 'bob', $this->at->addMinutes(5));

    expect(didAfter($this->first)[$this->first->id])->toEqualCanonicalizing(['replay' => 1, 'left' => 2]);
});

it('knows a guest who signed up before the result by their account, as the play they begin next is an account’s', function () {
    $member = User::factory()->create();
    gamePlay($this->first, 'ann', $this->at, 5, true)->forceFill(['user_id' => $member->id])->save();
    gamePlay($this->first, $member, $this->at->addMinutes(5), 5, true);

    expect(didAfter($this->first))->toBe([$this->first->id => ['replay' => 1]]);
});

it('tells what members did after the result, by their accounts', function () {
    [$ann, $bob] = User::factory()->count(2)->create();
    gamePlay($this->first, $ann, $this->at, 5, true);
    gamePlay($this->first, $ann, $this->at->addMinutes(5));
    gamePlay($this->first, $bob, $this->at, 5, true, [4 => GameEventType::ShareClicked]);
    $now = CarbonImmutable::now();

    expect(app(GameMetricsQuery::class)->afterResult(new GameMetricsScope((int) $this->draft['game']->id, GameAudience::Authenticated, $now->subDays(30), $now), [$this->first->id], $now)[$this->first->id])
        ->toEqualCanonicalizing(['replay' => 1, 'share' => 1]);
});

it('leaves out results seen within the last half hour, whose plays may still do something', function () {
    gamePlay($this->first, 'ann', CarbonImmutable::now()->subMinutes(20), 5, true, [4 => GameEventType::ShareClicked]);
    gamePlay($this->first, 'bob', CarbonImmutable::now()->subMinutes(40), 5, true);

    expect(didAfter($this->first))->toBe([$this->first->id => ['left' => 1]]);

    // Of those alone nothing is told yet.
    GameEvent::query()->where('visitor_hash', hash('sha256', 'bob'))->delete();
    $page = gameStepsPage($this->draft)->assertDontSeeHtml('data-testid="game-analytics-after"');
    expect($page->viewData('focus')['seen']['count'])->toBe('1');
});

it('draws what was done after the result, together all of those who got to it', function () {
    $second = versionOfRounds($this->draft, 7);
    gamePlay($this->first, 'ann', $this->at, 5, true, [4 => [GameEventType::Exit, 'post']]);
    gamePlay($this->first, 'bob', $this->at, 5, true, [4 => GameEventType::ShareClicked]);
    gamePlay($this->first, 'cid', $this->at, 5, true);
    gamePlay($this->first, 'dan', $this->at, 5, true);
    gamePlay($second, 'eve', $this->at, 7, true, [4 => [GameEventType::Exit, 'post']]);

    $page = gameStepsPage($this->draft)->assertSee('After the result')->assertSee('None of these for half an hour');
    expect(stepCells($page->viewData('after')['rows']))->toBe([
        'Went to a post' => ['25.0% 1', '100.0% 1 +75.0 pts'],
        'Shared the result' => ['25.0% 1', '0.0% 0 −25.0 pts'],
        'Left' => ['50.0% 2', '0.0% 0 −50.0 pts'],
    ]);
});

it('compares nothing with a version whose result nobody saw', function () {
    gamePlay($this->first, 'ann', $this->at, 5);
    gamePlay(versionOfRounds($this->draft, 7), 'bob', $this->at, 7, true);

    expect(stepCells(gameStepsPage($this->draft)->viewData('after')['rows']))->toBe(['Left' => ['— 0', '100.0% 1']]);
});
