<?php

use App\Actions\Engagement\CloseBoardsAction;
use App\Actions\Engagement\FillBoardsWithPersonasAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\UpdateBoardScoresAction;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Engagement\OvertakesQuery;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\SiteBoards;
use Carbon\CarbonImmutable;

/*
 * Leaderboards (docs/architecture/engagement.md, "Leaderboards"): members'
 * scores on a board's running period as their facts come, who passed whom, the
 * period closed — places fixed, facts told, medals given — and what the
 * "overtaken" push reads.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    // Thursday, 10 December 2026: week 2026-w50, Monday 7 to Sunday 13.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
});

function activeBoard(array $values = []): EngagementBoard
{
    static $made = 0;
    $made++;

    return EngagementBoard::query()->create([
        'key' => "board-{$made}",
        'name' => "Board {$made}",
        'measure' => EngagementBoard::POINTS,
        'period' => EngagementBoard::WEEK,
        'status' => EngagementBoard::ACTIVE,
        ...$values,
    ]);
}

function pointsFor(User $member, int $points, string $at = '2026-12-10 10:00:00', ?int $gameId = null): void
{
    static $attempt = 0;
    $attempt++;

    engagementFact($member, EngagementSignal::GamePoints, EngagementSubject::of('attempt', $attempt), $at, $points, $gameId === null ? [] : ['game' => (string) $gameId]);
}

function scoreOf(EngagementBoard $board, User $member, string $period = '2026-w50'): ?int
{
    $score = EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->where('user_id', $member->id)->value('score');

    return $score === null ? null : (int) $score;
}

it('keeps a member’s points of the week on a weekly board, and who they passed, a pair once a day', function () {
    $board = activeBoard();
    [$ann, $bob, $cid] = User::factory()->count(3)->create()->all();

    pointsFor($ann, 30);
    pointsFor($bob, 50);
    // Last week's points are not this week's.
    pointsFor($cid, 500, '2026-12-06 10:00:00');
    pointsFor($cid, 20);

    expect([scoreOf($board, $ann), scoreOf($board, $bob), scoreOf($board, $cid)])->toBe([30, 50, 20]);

    // Cid passes Ann, then Bob, twice the same day.
    pointsFor($cid, 15);
    pointsFor($cid, 100);
    pointsFor($cid, 1);

    expect(EngagementBoardOvertake::query()->where('by_user_id', $cid->id)->orderBy('user_id')->pluck('user_id')->all())->toBe([$ann->id, $bob->id]);

    // Ann goes ahead again, and Cid passes her again the same day: still one of that pair.
    pointsFor($ann, 500);
    pointsFor($cid, 1000);

    expect(EngagementBoardOvertake::query()->where('user_id', $ann->id)->where('by_user_id', $cid->id)->count())->toBe(1);
});

it('ranks a game’s accuracy once a member answered enough rounds, and XP', function () {
    $game = Game::factory()->create();
    $accuracy = activeBoard(['game_id' => $game->id, 'measure' => EngagementBoard::ACCURACY, 'min_rounds' => 4]);
    $member = User::factory()->create();

    foreach (['right', 'right', 'wrong'] as $round => $outcome) {
        engagementFact($member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', $round), '2026-12-10 10:00:00', null, ['game' => (string) $game->id, 'outcome' => $outcome, 'round_type' => 'objective']);
    }

    expect(scoreOf($accuracy, $member))->toBeNull();

    engagementFact($member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', 3), '2026-12-10 10:00:00', null, ['game' => (string) $game->id, 'outcome' => 'right', 'round_type' => 'objective']);

    expect(scoreOf($accuracy, $member))->toBe(7500);

    $xp = activeBoard(['measure' => EngagementBoard::XP]);
    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(1), '2026-12-10 10:00:00');

    expect(scoreOf($xp, $member))->toBeGreaterThan(0);
});

it('counts XP taken back on an XP board, though no new XP came', function () {
    $xp = activeBoard(['measure' => EngagementBoard::XP]);
    $member = User::factory()->create();
    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(1), '2026-12-10 10:00:00');

    expect(scoreOf($xp, $member))->toBeGreaterThan(0);

    // Taken back, as a revoked medal's or a reopened report's facts are: its XP goes with it.
    EngagementFact::query()->where('user_id', $member->id)->delete();
    EvaluateEngagementJob::dispatchSync($member->id);

    expect(scoreOf($xp, $member))->toBeNull();
});

it('keeps no score for an account deleted since it was read', function () {
    $board = activeBoard();
    $member = User::factory()->create();
    pointsFor($member, 120);
    EngagementBoardScore::query()->delete();
    $read = $member->fresh();
    User::query()->whereKey($member->id)->update(['anonymized_at' => now()]);

    app(UpdateBoardScoresAction::class)->handle($read, CarbonImmutable::now());

    expect(scoreOf($board, $member))->toBeNull();
});

it('ranks only the members of its countries', function () {
    $board = activeBoard(['countries' => ['DE']]);
    $german = User::factory()->create(['signup_country' => 'DE']);
    $french = User::factory()->create(['signup_country' => 'FR']);

    pointsFor($german, 10);
    pointsFor($french, 10);

    expect(scoreOf($board, $german))->toBe(10)
        ->and(scoreOf($board, $french))->toBeNull();
});

it('closes a week once it is over: places fixed, ties sharing one, active members only, the first told and given medals', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $board = activeBoard(['awards' => [['up_to' => 1, 'medal' => $medal->key]]]);
    [$ann, $bob, $cid, $dan, $eve] = User::factory()->count(5)->create()->all();

    foreach ([[$ann, 90], [$bob, 70], [$cid, 70], [$dan, 50], [$eve, 99]] as [$member, $points]) {
        pointsFor($member, $points);
    }

    $eve->forceFill(['status' => UserStatus::Banned])->save();

    expect(app(CloseBoardsAction::class)->handle(CarbonImmutable::now()))->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 01:05:00'));

    expect(app(CloseBoardsAction::class)->handle(CarbonImmutable::now()))->toBe(1)
        ->and(app(CloseBoardsAction::class)->handle(CarbonImmutable::now()))->toBe(0)
        ->and(EngagementBoardPlace::query()->where('board_id', $board->id)->orderBy('place')->orderBy('user_id')->get(['user_id', 'place'])->map(fn ($row): array => [$row->user_id, $row->place])->all())
        ->toBe([[$ann->id, 1], [$bob->id, 2], [$cid->id, 2], [$dan->id, 4]])
        ->and(EngagementBoardPeriod::query()->sole()->members)->toBe(4)
        ->and(EngagementBoardScore::query()->exists())->toBeFalse()
        ->and(EngagementFact::query()->where('signal', 'board.top')->where('user_id', $ann->id)->pluck('subject')->sort()->values()->all())
        ->toBe(collect([1, 3, 10, 100])->map(fn (int $top): string => "board:{$board->key}:period:2026-w50:top:{$top}")->sort()->values()->all())
        ->and(EngagementFact::query()->where('signal', 'board.placed')->where('user_id', $dan->id)->sole()->value)->toBe(4)
        ->and(EngagementMedalAward::query()->sole())->user_id->toBe($ann->id)->source->toBe(EngagementMedalAward::FROM_BOARD);
});

it('counts a fact of a week’s last moments evaluated after it ended, the week closed only half an hour past its end', function () {
    $board = activeBoard();
    $member = User::factory()->create();
    pointsFor($member, 10);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:00:10'));
    pointsFor($member, 5, '2026-12-13 23:59:50');

    // Looked at forty minutes past the end, before the hourly close: it still counts.
    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:40:00'));
    pointsFor($member, 3, '2026-12-13 23:59:55');

    expect(scoreOf($board, $member))->toBe(18)
        ->and(app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 00:20:00')))->toBe(0)
        ->and(app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 01:05:00')))->toBe(1)
        ->and(EngagementBoardPlace::query()->sole()->score)->toBe(18);

    // Closed: a later fact of it changes nothing.
    pointsFor($member, 4, '2026-12-13 23:59:58');

    expect(EngagementBoardScore::query()->where('period', '2026-w50')->exists())->toBeFalse();
});

it('lets an archived board’s unclosed scores go, placing nobody by scores it no longer kept', function () {
    $board = activeBoard();
    pointsFor(User::factory()->create(), 10);
    $board->update(['status' => EngagementBoard::ARCHIVED]);

    expect(app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 01:05:00')))->toBe(0)
        ->and(EngagementBoardScore::query()->where('board_id', $board->id)->exists())->toBeFalse()
        ->and(EngagementBoardPlace::query()->where('board_id', $board->id)->exists())->toBeFalse();
});

it('takes up a closed period’s telling where it stopped, its medals given past the first hundred places', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $board = activeBoard(['awards' => [['up_to' => 200, 'medal' => $medal->key]]]);
    $member = User::factory()->create();
    EngagementBoardPeriod::query()->create(['board_id' => $board->id, 'period' => '2026-w49', 'closed_at' => CarbonImmutable::now(), 'members' => 150]);
    EngagementBoardPlace::query()->create(['board_id' => $board->id, 'period' => '2026-w49', 'user_id' => $member->id, 'place' => 150, 'score' => 3]);

    app(CloseBoardsAction::class)->handle(CarbonImmutable::now());

    expect(EngagementMedalAward::query()->sole()->user_id)->toBe($member->id)
        // Past the first hundred: no fact of the place.
        ->and(EngagementFact::query()->where('signal', 'board.placed')->exists())->toBeFalse()
        ->and(EngagementBoardPeriod::query()->sole()->told_at)->not->toBeNull();
});

it('closes the other boards when one cannot be read', function () {
    $broken = activeBoard();
    $board = activeBoard();
    $member = User::factory()->create();
    pointsFor($member, 10);
    EngagementBoard::query()->whereKey($broken->id)->update(['awards' => json_encode('nonsense')]);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 01:05:00'));

    expect(app(CloseBoardsAction::class)->handle(CarbonImmutable::now()))->toBeGreaterThanOrEqual(1)
        ->and(EngagementBoardPlace::query()->where('board_id', $board->id)->exists())->toBeTrue();
});

it('lets go of who passed whom a week after the period closed', function () {
    $board = activeBoard();
    [$ann, $bob] = User::factory()->count(2)->create()->all();
    pointsFor($ann, 10);
    pointsFor($bob, 20);

    $this->travelTo(CarbonImmutable::parse('2026-12-14 01:05:00'));
    app(CloseBoardsAction::class)->handle(CarbonImmutable::now());

    expect(EngagementBoardOvertake::query()->count())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-21 02:00:00'));
    app(CloseBoardsAction::class)->handle(CarbonImmutable::now());

    expect(EngagementBoardOvertake::query()->exists())->toBeFalse()
        ->and($board->fresh()->currentPeriod(CarbonImmutable::now()))->toBe('2026-w52');
});

it('tells the overtaken push who passed a member and is still ahead, between active members, with their place now', function () {
    $board = activeBoard();
    [$ann, $bob, $cid, $dan] = User::factory()->count(4)->create()->all();
    pointsFor($ann, 40);
    $since = CarbonImmutable::now();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:30:00'));
    // Bob passes Ann and stays ahead; Cid passes her and she passes him back; Dan passes her and is banned.
    pointsFor($bob, 50);
    pointsFor($cid, 45);
    pointsFor($dan, 60);
    pointsFor($ann, 6);
    $dan->forceFill(['status' => UserStatus::Banned])->save();

    $told = app(OvertakesQuery::class)->since([$ann->id], $since);

    expect($told)->toHaveKey($ann->id)
        ->and(array_column($told[$ann->id], 'by_user_id'))->toBe([$bob->id])
        // Second: only Bob is above her among active members, as a close would place her.
        ->and($told[$ann->id][0])->toMatchArray(['board_key' => $board->key, 'name' => $board->name, 'place' => 2, 'url' => route('boards.show', $board->key)])
        // Nothing for a board not active any more.
        ->and(tap($board)->update(['status' => EngagementBoard::ARCHIVED]) && app(OvertakesQuery::class)->since([$ann->id], $since) === [])->toBeTrue();
});

it('forgets a member’s scores, places and overtakes with their account', function () {
    activeBoard();
    [$ann, $bob] = User::factory()->count(2)->create()->all();
    pointsFor($ann, 10);
    pointsFor($bob, 20);

    app(ForgetAccountEngagementAction::class)->handle($bob->id);

    expect(EngagementBoardScore::query()->pluck('user_id')->all())->toBe([$ann->id])
        ->and(EngagementBoardOvertake::query()->exists())->toBeFalse();
});

/**
 * A live game whose Duel ladder has these Personas, each on a set of its own: four rounds the crowd decided, each
 * matched in as many as given.
 *
 * @param  list<array{0: User, 1: int}>  $rungs  a Persona and how many of the four rounds it matches
 */
function personaDuelGame(array $rungs): GameVersion
{
    $draft = publishableGameDraft(4);
    $ladder = [];

    foreach ($rungs as $index => [$persona, $matches]) {
        $ladder[] = $persona->id.':'.duelSetAnsweredBy($draft, 'Duel '.($index + 1), $persona, $matches)->id;
    }

    addDuelStep($draft, implode(',', $ladder));

    return liveDuelGame($draft);
}

it('fills a board with Personas scored from their Duel targets, their games so far at their pace, until enough members play', function () {
    $ace = studioPersonaWithProfile(['activity' => 'regular']);
    $kim = studioPersonaWithProfile(['activity' => 'occasional']);
    // The game went live as the week began; Thursday noon, three and a half days of it are gone.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 00:00:00'));
    $version = personaDuelGame([[$ace, 3], [$kim, 2]]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $game = (int) $version->game_id;
    $best = $version->read()->maxScore();
    $points = activeBoard(['game_id' => $game, 'personas_until' => 2]);
    $accuracy = activeBoard(['game_id' => $game, 'measure' => EngagementBoard::ACCURACY, 'min_rounds' => 4, 'personas_until' => 2]);
    $never = activeBoard(['game_id' => $game]);

    expect(app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now()))->toBe(4);

    // A Persona has played one game as the week starts. Ace plays five more a week, 2.5 of them by now: its own days
    // make it three or four in all. Kim plays two a week: two in all. A game is worth its share of the best score: 3 of
    // 4 matched, three quarters of it.
    $aceGames = intdiv((int) scoreOf($points, $ace), (int) round($best * 3 / 4));

    expect(scoreOf($points, $ace) % (int) round($best * 3 / 4))->toBe(0)
        ->and($aceGames)->toBeIn([3, 4])
        ->and(scoreOf($points, $kim))->toBe(2 * (int) round($best / 2))
        // Matched 3 of 4 and 2 of 4, once their games answered the least rounds.
        ->and([scoreOf($accuracy, $ace), scoreOf($accuracy, $kim)])->toBe([7500, 5000])
        ->and(EngagementBoardScore::query()->where('board_id', $never->id)->exists())->toBeFalse();

    // A member who played below them stands under them, and passing a Persona is told to nobody.
    $ann = User::factory()->create();
    pointsFor($ann, 1, gameId: $game);
    $standings = app(SiteBoards::class)->standings($points, '2026-w50', $ann);

    expect(array_map(fn (array $row): int => $row['user']->id, $standings['rows']))->toBe([$ace->id, $kim->id, $ann->id])
        ->and($standings['rows'][2])->toMatchArray(['place' => 3, 'mine' => true])
        ->and([$standings['players'], $standings['members']])->toBe([3, 1]);

    pointsFor($ann, $best * 10, gameId: $game);

    expect(EngagementBoardOvertake::query()->exists())->toBeFalse();

    // A second member plays: as many as the board waits for, its Personas leave it.
    pointsFor(User::factory()->create(), 5, gameId: $game);
    app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now());

    expect(EngagementBoardScore::query()->where('board_id', $points->id)->whereIn('user_id', [$ace->id, $kim->id])->exists())->toBeFalse()
        ->and(scoreOf($accuracy, $ace))->toBe(7500);

    // An account that is no longer a Persona's leaves the boards it filled, its made-up score with it.
    $kim->forceFill(['role' => UserRole::User])->save();
    app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now());

    expect(scoreOf($accuracy, $kim))->toBeNull()
        ->and(scoreOf($accuracy, $ace))->toBe(7500);
});

it('starts a period full of Personas, each with a game played, a game gone live midweek counted from then', function () {
    $ace = studioPersonaWithProfile(['activity' => 'regular']);
    // Gone live Thursday noon: by then, the game it played as it went live.
    $version = personaDuelGame([[$ace, 4]]);
    $board = activeBoard(['game_id' => $version->game_id, 'personas_until' => 5]);
    $best = $version->read()->maxScore();

    app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now());

    expect(scoreOf($board, $ace))->toBe($best);

    // The next week's first hour: one game played already.
    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:05:00'));
    app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now());

    // Five minutes into the week, a game more only for a Persona whose own days fall at its very start.
    expect(scoreOf($board, $ace, '2026-w51'))->toBeIn([$best, 2 * $best]);
});

it('closes a period with its Personas in their places, the members below counting them, and no fact or medal theirs', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $ace = studioPersonaWithProfile(['activity' => 'regular']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 00:00:00'));
    $version = personaDuelGame([[$ace, 4]]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $board = activeBoard(['game_id' => $version->game_id, 'personas_until' => 50, 'awards' => [['up_to' => 2, 'medal' => $medal->key]]]);
    $ann = User::factory()->create();
    pointsFor($ann, 1, gameId: (int) $version->game_id);

    // The hour's run just past the week's end keeps the Personas' scores as they stood at its end; the next closes it.
    $this->travelTo(CarbonImmutable::parse('2026-12-14 00:05:00'));
    app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now());
    $this->travelTo(CarbonImmutable::parse('2026-12-14 01:05:00'));
    app(FillBoardsWithPersonasAction::class)->handle(CarbonImmutable::now());

    // One game as the week began and five more through it, all four rounds matched.
    expect(scoreOf($board, $ace))->toBe(6 * $version->read()->maxScore())
        ->and(app(CloseBoardsAction::class)->handle(CarbonImmutable::now()))->toBe(1)
        ->and(EngagementBoardPlace::query()->where('board_id', $board->id)->orderBy('place')->get(['user_id', 'place'])->map(fn ($row): array => [$row->user_id, $row->place])->all())
        ->toBe([[$ace->id, 1], [$ann->id, 2]])
        ->and(EngagementFact::query()->where('signal', 'board.placed')->where('user_id', $ann->id)->sole()->value)->toBe(2)
        ->and(EngagementFact::query()->whereIn('signal', ['board.placed', 'board.top'])->where('user_id', $ace->id)->exists())->toBeFalse()
        ->and(EngagementMedalAward::query()->pluck('user_id')->all())->toBe([$ann->id])
        // How many members it placed: the Persona is not one.
        ->and(EngagementBoardPeriod::query()->where('board_id', $board->id)->sole()->members)->toBe(1)
        ->and(app(SiteBoards::class)->closed($board)[0]['winners'][0]->id)->toBe($ace->id);
});

it('keeps the Personas’ scores each hour before closing periods', function () {
    $ace = studioPersonaWithProfile(['activity' => 'regular']);
    activeBoard(['game_id' => personaDuelGame([[$ace, 2]])->game_id, 'personas_until' => 10]);

    $this->artisan('engagement:boards')->expectsOutput('Persona scores kept: 1')->expectsOutput('Periods closed: 0')->assertSuccessful();
});
