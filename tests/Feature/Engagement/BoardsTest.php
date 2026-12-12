<?php

use App\Actions\Engagement\CloseBoardsAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Enums\EngagementSignal;
use App\Enums\UserStatus;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\Game;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Engagement\OvertakesQuery;
use App\Support\Engagement\EngagementSubject;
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

    expect(scoreOf($board, $member))->toBe(15)
        ->and(app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 00:20:00')))->toBe(0)
        ->and(app(CloseBoardsAction::class)->handle(CarbonImmutable::parse('2026-12-14 00:35:00')))->toBe(1)
        ->and(EngagementBoardPlace::query()->sole()->score)->toBe(15);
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
