<?php

use App\Actions\Engagement\CloseBoardsAction;
use App\Actions\Engagement\SaveEngagementBoardAction;
use App\Enums\UserStatus;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\EngagementBoardPage;
use App\Filament\Pages\EngagementBoardsPage;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Livewire\Engagement\BoardPage;
use App\Livewire\Engagement\BoardsPage;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\EngagementMedal;
use App\Models\Game;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Engagement\OvertakesQuery;
use App\Support\Engagement\SiteBoards;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * The leaderboards' pages (docs/architecture/engagement.md, "Leaderboards"):
 * the site's list and a board's standings, the viewer's own place and the
 * winners before; Engagement → Leaderboards, where they are made; and their
 * names in Translation Center.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->board = EngagementBoard::query()->create(['key' => 'weekly-points', 'name' => 'Weekly points', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
});

/** Members with these scores on the board's running week, in order. */
function boardScores(EngagementBoard $board, array $scores): array
{
    return array_map(function (int $score) use ($board): User {
        $member = User::factory()->create();
        EngagementBoardScore::query()->create(['board_id' => $board->id, 'period' => '2026-w50', 'user_id' => $member->id, 'score' => $score]);

        return $member;
    }, $scores);
}

it('shows the leaderboards and a board only while members see Engagement', function () {
    $this->get(route('boards.index'))->assertNotFound();
    $this->get(route('boards.show', 'weekly-points'))->assertNotFound();

    allowEngagementOnSite();

    $this->get(route('boards.index'))->assertOk()->assertSee('Weekly points')->assertSee('This week');
    $this->get(route('boards.show', 'weekly-points'))->assertOk();
});

it('shows a board’s standings, ties sharing a place, active members only, the viewer’s row marked', function () {
    allowEngagementOnSite();
    [$ann, $bob, $cid, $dan] = boardScores($this->board, [90, 70, 70, 99]);
    $dan->forceFill(['status' => UserStatus::Banned])->save();

    $standings = app(SiteBoards::class)->standings($this->board, '2026-w50', $bob);

    expect(array_map(fn (array $row): array => [$row['user']->id, $row['place'], $row['mine']], $standings['rows']))->toBe([
        [$ann->id, 1, false],
        [$bob->id, 2, true],
        [$cid->id, 2, false],
    ])->and($standings['players'])->toBe(3);

    Livewire::actingAs($bob)->test(BoardPage::class, ['board' => 'weekly-points'])
        ->assertSee('@'.$ann->username)
        ->assertDontSee('@'.$dan->username)
        ->assertSee('Ends in 3 days and 12 hours');
});

it('ranks by one rule on the page, at a close and in the push: a member with no handle, or banned since, is on none', function () {
    allowEngagementOnSite();
    [$ann, $bob] = boardScores($this->board, [500, 400]);
    $ann->forceFill(['username' => null])->save();

    expect(app(SiteBoards::class)->standings($this->board, '2026-w50', $bob)['rows'][0])->toMatchArray(['place' => 1, 'mine' => true]);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 01:05:00'));
    app(CloseBoardsAction::class)->handle(CarbonImmutable::now());

    expect(EngagementBoardPlace::query()->sole())->user_id->toBe($bob->id)->place->toBe(1);

    $bob->forceFill(['status' => UserStatus::Banned])->save();

    Livewire::test(BoardPage::class, ['board' => 'weekly-points'])->assertDontSee('First place: @'.$bob->username);
});

it('tells a viewer further down their own place under the first ones', function () {
    $scores = boardScores($this->board, range(200, 150));
    $viewer = end($scores);

    $standings = app(SiteBoards::class)->standings($this->board, '2026-w50', $viewer);

    expect($standings['rows'])->toHaveCount(SiteBoards::SHOWN)
        ->and($standings['mine'])->toBe(['place' => 51, 'score' => '150']);
});

it('lists the winners of the periods closed before', function () {
    allowEngagementOnSite();
    $winner = User::factory()->create();
    EngagementBoardPeriod::query()->create(['board_id' => $this->board->id, 'period' => '2026-w49', 'closed_at' => CarbonImmutable::now(), 'members' => 12]);
    EngagementBoardPlace::query()->create(['board_id' => $this->board->id, 'period' => '2026-w49', 'user_id' => $winner->id, 'place' => 1, 'score' => 420]);

    // Players: everyone it placed — as a running period's are counted, the Personas filling it too.
    Livewire::test(BoardPage::class, ['board' => 'weekly-points'])
        ->assertSee('First place: @'.$winner->username)
        ->assertSee('Players: 1');
});

it('writes a board’s numbers as the reader’s language does', function (string $locale, string $score, string $closedScore) {
    offerEveryInstalledLocale();
    allowEngagementOnSite();
    [$member] = boardScores($this->board, [1234]);
    EngagementBoardPeriod::query()->create(['board_id' => $this->board->id, 'period' => '2026-w49', 'closed_at' => CarbonImmutable::now(), 'members' => 1]);
    EngagementBoardPlace::query()->create(['board_id' => $this->board->id, 'period' => '2026-w49', 'user_id' => $member->id, 'place' => 1, 'score' => 5678]);

    // The running week's score beside the member, and the score that won the week before.
    $this->withSession(['locale' => $locale])->get(route('boards.show', 'weekly-points'))
        ->assertOk()
        ->assertSeeInOrder(['@'.$member->username, $score])
        ->assertSee($closedScore);
})->with([
    'English' => ['en', '1,234', '5,678'],
    'German' => ['de', '1.234', '5.678'],
    // ICU's no-break space, which keeps a number on one line.
    'Russian' => ['ru', "1\u{a0}234", "5\u{a0}678"],
]);

it('writes an accuracy board’s share with the percent sign where the reader’s language puts it', function (string $locale, string $written) {
    app()->setLocale($locale);
    $this->board->forceFill(['measure' => EngagementBoard::ACCURACY])->save();

    expect(SiteBoards::score($this->board, 8750))->toBe($written);
})->with([['en', '87.5%'], ['de', "87,5\u{a0}%"], ['tr', '%87,5']]);

it('shows a board no more, to a page kept open, once it is archived or Engagement is switched off', function () {
    allowEngagementOnSite();
    $board = Livewire::test(BoardPage::class, ['board' => 'weekly-points'])->assertOk();
    $list = Livewire::test(BoardsPage::class)->assertOk();

    $this->board->update(['status' => EngagementBoard::ARCHIVED]);
    $board->call('$refresh')->assertStatus(404);

    allowEngagementOnSite(false);
    $list->call('$refresh')->assertStatus(404);
});

it('gives the overtaken push the board’s page', function () {
    [$ann, $bob] = boardScores($this->board, [10, 20]);
    EngagementBoardOvertake::query()->create(['board_id' => $this->board->id, 'period' => '2026-w50', 'user_id' => $ann->id, 'by_user_id' => $bob->id, 'day' => '2026-12-10', 'at' => CarbonImmutable::now()]);

    expect(app(OvertakesQuery::class)->since([$ann->id], CarbonImmutable::now()->subHour())[$ann->id][0]['url'])->toBe(route('boards.show', 'weekly-points'));
});

it('lists the names of the boards members see in Translation Center while they see Engagement', function () {
    $catalog = app(ProjectTranslationCatalog::class);

    expect($catalog->unitsIn(ProjectContentSection::EngagementBoards))->toBe([]);

    allowEngagementOnSite();

    expect(array_map(fn ($unit): string => $unit->id, $catalog->unitsIn(ProjectContentSection::EngagementBoards)))->toBe(["engagement_boards:{$this->board->id}:name"]);
});

// Engagement → Leaderboards ----------------------------------------------------------

it('counts every period a board closed, not the latest the table lists', function () {
    $this->actingAs(User::factory()->admin()->create());

    foreach (range(43, 49) as $week) {
        EngagementBoardPeriod::query()->create(['board_id' => $this->board->id, 'period' => "2026-w{$week}", 'closed_at' => CarbonImmutable::now(), 'members' => 3]);
    }

    Livewire::test(EngagementBoardPage::class, ['board' => 'weekly-points'])->assertViewHas('closedCount', 7)->assertSeeInOrder(['Periods closed', '7']);
});

it('offers a board made or renamed to the conditions at once', function () {
    $admin = User::factory()->admin()->create();
    EngagementConditionEditor::filterValues();

    $made = app(SaveEngagementBoardAction::class)->create($admin);

    expect(EngagementConditionEditor::filterValues()['board']['values'])->toHaveKey($made->key);
});

it('makes a leaderboard as a draft and opens it', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(EngagementBoardsPage::class)
        ->assertSee('Weekly points')
        ->dispatch('create-board')
        ->assertRedirect(EngagementBoardPage::getUrl(['board' => 'new-leaderboard']));

    expect(EngagementBoard::query()->where('key', 'new-leaderboard')->sole()->status)->toBe('draft');
});

it('saves a draft board — a game’s accuracy, its countries, its awards — and refuses what it cannot be', function () {
    $this->actingAs($admin = User::factory()->admin()->create());
    $draft = app(SaveEngagementBoardAction::class)->create($admin);
    $game = Game::factory()->create();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();

    Livewire::test(EngagementBoardPage::class, ['board' => $draft->key])
        ->set('data.game', (string) $game->id)
        ->set('data.measure', 'accuracy')
        ->set('data.min_rounds', 30)
        ->set('data.countries', 'de, fr')
        ->call('addAward')
        ->set('data.awards.0.medal', $medal->key)
        ->set('data.awards.0.up_to', 3)
        ->dispatch('save-engagement-board')
        ->assertHasNoErrors();

    expect($draft->fresh())->game_id->toBe($game->id)->measure->toBe('accuracy')->min_rounds->toBe(30)->countries->toBe(['DE', 'FR'])->awards->toEqual([['up_to' => 3, 'medal' => $medal->key]]);

    $values = ['name' => 'X', 'status' => 'draft', 'game_id' => null, 'measure' => 'accuracy', 'min_rounds' => 10, 'period' => 'week', 'starts_on' => null, 'ends_on' => null, 'countries' => null, 'awards' => []];

    expect(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $draft->fresh(), $values))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $draft->fresh(), [...$values, 'measure' => 'points', 'countries' => ['Germany']]))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $draft->fresh(), [...$values, 'measure' => 'points', 'period' => 'season', 'starts_on' => '2026-02-31', 'ends_on' => '2026-03-31']))->toThrow(CannotManageEngagementException::class);
});

it('saves a board whose award’s medal was archived since, and gives no more than five awards', function () {
    $admin = User::factory()->admin()->create();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $this->board->update(['awards' => [['up_to' => 1, 'medal' => $medal->key]]]);
    $medal->update(['status' => EngagementMedal::ARCHIVED]);
    $values = ['name' => 'Weekly heroes', 'status' => 'active', 'game_id' => null, 'measure' => 'points', 'min_rounds' => 50, 'period' => 'week', 'starts_on' => null, 'ends_on' => null, 'countries' => null, 'awards' => [['up_to' => 1, 'medal' => $medal->key]]];

    expect(app(SaveEngagementBoardAction::class)->handle($admin, $this->board, $values)->name)->toBe('Weekly heroes')
        ->and(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $this->board, [...$values, 'awards' => array_fill(0, 6, ['up_to' => 1, 'medal' => $medal->key])]))->toThrow(CannotManageEngagementException::class);
});

it('starts a board filled with Personas until a page of members play, changed on a board switched on too, and marks them in its standings', function () {
    $this->actingAs($admin = User::factory()->admin()->create());
    $persona = User::factory()->persona()->create();
    EngagementBoardScore::query()->create(['board_id' => $this->board->id, 'period' => $this->board->currentPeriod(CarbonImmutable::now()), 'user_id' => $persona->id, 'score' => 40]);

    expect(app(SaveEngagementBoardAction::class)->create($admin)->personas_until)->toBe(SaveEngagementBoardAction::PERSONAS_UNTIL);

    Livewire::test(EngagementBoardPage::class, ['board' => 'weekly-points'])
        ->assertSeeInOrder(['@'.$persona->username, 'Persona'])
        ->set('data.personas_until', 10)
        ->dispatch('save-engagement-board')
        ->assertHasNoErrors();

    $values = ['name' => 'Weekly points', 'status' => 'active', 'game_id' => null, 'measure' => 'points', 'min_rounds' => 50, 'period' => 'week', 'starts_on' => null, 'ends_on' => null, 'countries' => null, 'personas_until' => -1, 'awards' => []];

    expect($this->board->fresh()->personas_until)->toBe(10)
        ->and(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $this->board, $values))->toThrow(CannotManageEngagementException::class);
});

it('says where a draft’s name is translated rather than linking to nothing', function () {
    $this->actingAs($admin = User::factory()->admin()->create());
    $draft = app(SaveEngagementBoardAction::class)->create($admin);

    Livewire::test(EngagementBoardPage::class, ['board' => $draft->key])->assertSee('Translation Center lists it once it is active and members see Engagement.');
});

it('keeps a board switched on as its scores were made, renames it, and duplicates it into a draft to change', function () {
    $this->actingAs($admin = User::factory()->admin()->create());

    Livewire::test(EngagementBoardPage::class, ['board' => 'weekly-points'])
        ->assertSee('This board is switched on')
        ->set('data.name', 'Weekly heroes')
        ->dispatch('save-engagement-board')
        ->assertHasNoErrors()
        ->call('duplicate')
        ->assertRedirect(EngagementBoardPage::getUrl(['board' => 'weekly-heroes-copy']));

    $board = EngagementBoard::query()->where('key', 'weekly-points')->sole();
    $values = ['name' => 'Weekly heroes', 'status' => 'active', 'game_id' => null, 'measure' => 'xp', 'min_rounds' => 50, 'period' => 'week', 'starts_on' => null, 'ends_on' => null, 'countries' => null, 'awards' => []];

    expect($board->name)->toBe('Weekly heroes')
        ->and(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $board, $values))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => app(SaveEngagementBoardAction::class)->handle($admin, $board, [...$values, 'measure' => 'points', 'status' => 'draft']))->toThrow(CannotManageEngagementException::class);
});

it('shows the boards to members in a list with their place', function () {
    allowEngagementOnSite();
    [, $bob] = boardScores($this->board, [30, 20]);

    Livewire::actingAs($bob)->test(BoardsPage::class)->assertSee('Your rank: 2')->assertSee('Players: 2');
});
