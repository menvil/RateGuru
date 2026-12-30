<?php

use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelStep;

/*
 * A funnel as it is saved and read back, and what is wrong with one that
 * can't be counted, by the step it is about; and the shares of a counted one.
 */

/** A saved funnel of the steps given. */
function savedFunnel(array $steps, array $rest = []): array
{
    return ['steps' => $steps, 'order' => 'in_order', 'window' => FunnelWindow::Week->value, 'audience' => [], ...$rest];
}

it('comes back from what it is saved as, with nothing that says nothing', function () {
    $saved = [
        'steps' => [['type' => 'landed'], ['type' => 'voted', 'times' => 3], ['type' => 'round_reached', 'at' => 2, 'game' => 3], ['type' => 'came_back', 'to_day' => 7]],
        'order' => FunnelOrder::InOrder->value, 'window' => FunnelWindow::Month->value, 'audience' => ['traffic' => 'paid', 'landing' => 'post', 'landing_id' => 7, 'new_only' => true],
    ];

    expect(FunnelDefinition::fromArray($saved)->toArray())->toBe($saved)
        // As a form sends it: numbers and switches as text, what is not picked empty.
        ->and(FunnelStep::fromArray(['type' => 'voted', 'times' => '3', 'post' => '', 'rating' => '0', 'game' => 5])->toArray())->toBe(['type' => 'voted', 'times' => 3])
        ->and(FunnelStep::fromArray(['type' => 'voted', 'times' => '1', 'post' => '7', 'rating' => '1'])->toArray())->toBe(['type' => 'voted', 'post' => 7, 'rating' => true])
        // The day after is the first a return can be on: a week is the same week said either way.
        ->and(FunnelStep::fromArray(['type' => 'came_back', 'from_day' => 1, 'to_day' => 7])->toArray())->toBe(['type' => 'came_back', 'to_day' => 7])
        ->and(FunnelStep::fromArray(['type' => 'came_back', 'from_day' => '1'])->toArray())->toBe(['type' => 'came_back'])
        ->and(FunnelStep::fromArray(['type' => 'duel_reached', 'at' => '3', 'won' => 0])->toArray())->toBe(['type' => 'duel_reached', 'at' => 3])
        ->and(FunnelAudience::fromArray(['landing' => 'post', 'landing_id' => '7', 'new_only' => '1'])->toArray())->toBe(['landing' => 'post', 'landing_id' => 7, 'new_only' => true])
        ->and(FunnelAudience::fromArray(['landing' => '', 'landing_id' => '', 'new_only' => '0'])->isEveryone())->toBeTrue();
});

it('says what is wrong with a funnel that can’t be counted, and with which step', function (array $saved, string $says, ?int $step) {
    try {
        FunnelDefinition::fromArray($saved);
    } catch (InvalidFunnelException $invalid) {
        expect($invalid->getMessage())->toContain($says)->and($invalid->step)->toBe($step);

        return;
    }

    test()->fail('Nothing was wrong with it.');
})->with(function () {
    $landed = ['type' => 'landed'];

    return [
        'no steps' => [savedFunnel([]), '2 to 6 steps', null],
        'one step' => [savedFunnel([$landed]), '2 to 6 steps', null],
        'seven steps' => [savedFunnel(array_fill(0, 7, $landed)), '2 to 6 steps', null],
        'a step of no kind' => [savedFunnel([$landed, ['type' => 'left']]), 'Pick what the step is', 1],
        'a step that is no step' => [savedFunnel([$landed, 'voted']), 'Pick what the step is', 1],
        'no order' => [savedFunnel([$landed, $landed], ['order' => null]), 'in order', null],
        'no time' => [savedFunnel([$landed, $landed], ['window' => '2_days']), 'how long', null],
        'an audience that is none' => [savedFunnel([$landed, $landed], ['audience' => 'paid']), 'Who enters', null],
        'posts counted first' => [savedFunnel([['type' => 'voted', 'times' => 2], $landed]), 'from the second step', 0],
        'back at first' => [savedFunnel([['type' => 'came_back'], $landed]), 'after one', 0],
        'back in any order' => [savedFunnel([$landed, ['type' => 'came_back']], ['order' => 'any_order']), 'after one', 1],
        'back within a visit' => [savedFunnel([$landed, ['type' => 'came_back']], ['window' => FunnelWindow::Visit->value]), 'one visit', 1],
        'back before it began' => [savedFunnel([$landed, ['type' => 'came_back', 'from_day' => 3, 'to_day' => 2]]), 'before the first', 1],
        'back after the time is over' => [savedFunnel([$landed, ['type' => 'came_back', 'from_day' => 8]]), 'past the time', 1],
        'back twice, together too late' => [savedFunnel([$landed, ['type' => 'came_back', 'from_day' => 4], ['type' => 'came_back', 'from_day' => 4]]), 'past the time', 2],
        'back later than any funnel lasts' => [savedFunnel([$landed, ['type' => 'came_back', 'to_day' => 91]]), 'up to 90', 1],
        'twice the same in any order' => [savedFunnel([$landed, $landed], ['order' => 'any_order']), 'one step', null],
        'a round not said' => [savedFunnel([$landed, ['type' => 'round_reached']]), 'which round', 1],
        'a version of no game' => [savedFunnel([$landed, ['type' => 'game_started', 'version' => 4]]), 'Pick the game', 1],
        'a level of no medal' => [savedFunnel([$landed, ['type' => 'medal_earned', 'level' => 2]]), 'Pick the medal', 1],
        'one post several times' => [savedFunnel([$landed, ['type' => 'voted', 'post' => 7, 'times' => 2]]), 'voted on once', 1],
        'posts counted and an answer' => [savedFunnel([$landed, ['type' => 'voted', 'rating' => true, 'times' => 3]]), 'Count the posts voted on', 1],
        'a number below one' => [savedFunnel([$landed, ['type' => 'voted', 'times' => 0]]), 'number', 1],
        'a number that is none' => [savedFunnel([$landed, ['type' => 'post_opened', 'post' => '7 or 1=1']]), 'number', 1],
        'a word that is none' => [savedFunnel([$landed, ['type' => 'auth_opened', 'trigger' => "vote' --"]]), 'can’t be', 1],
        'the same but for one time' => [savedFunnel([['type' => 'voted'], ['type' => 'voted', 'times' => 1]], ['order' => 'any_order']), 'one step', null],
        'a word with a line after it' => [savedFunnel([$landed, ['type' => 'auth_opened', 'trigger' => "vote\n"]]), 'can’t be', 1],
        'a kind of traffic with a line after it' => [savedFunnel([$landed, $landed], ['audience' => ['traffic' => "paid\n"]]), 'Who enters', null],
        'new people or not' => [savedFunnel([$landed, $landed], ['audience' => ['new_only' => 'maybe']]), 'Who enters', null],
        'a country that is none' => [savedFunnel([$landed, $landed], ['audience' => ['country' => 'Germany']]), 'Who enters', null],
        'a place landed on of a feed' => [savedFunnel([$landed, $landed], ['audience' => ['landing' => 'feed', 'landing_id' => 7]]), 'Who enters', null],
    ];
});

it('reads every kind of step from moments, and narrows only by what it can be', function (FunnelStepType $type) {
    $needs = ['streak_kept' => ['days' => 3], 'round_reached' => ['at' => 1], 'duel_reached' => ['at' => 1], 'flow_step' => ['key' => 'email']][$type->value] ?? [];
    $step = FunnelStep::of($type, $needs);

    expect($type->moments())->not->toBe([]);

    foreach ($step->conditions() as $condition) {
        expect($condition['step'])->not->toBe([])->and(array_diff(array_keys($condition), ['step', 'subject', 'detail', 'version_id']))->toBe([]);
    }
})->with(FunnelStepType::cases());

it('takes shares of those whose time is over, and names the step most are lost before', function () {
    $figures = new FunnelFigures([100, 60, 30, 20], [80, 40, 10, 8], 12);

    expect($figures->reached(1))->toBe(0.5)->and($figures->kept(0))->toBeNull()->and($figures->kept(2))->toBe(0.25)->and($figures->worst())->toBe(2)
        // Too few to tell a share of: those of the third step are.
        ->and($figures->kept(3, 30))->toBeNull()->and($figures->reached(3, 30))->toBe(0.1)->and($figures->worst(50))->toBe(1)
        ->and(FunnelFigures::none(3)->people)->toBe([0, 0, 0])->and(FunnelFigures::none(3)->worst())->toBeNull();
});

it('leaves of two audiences those who are of both, or says nobody can be', function (array $one, array $other, ?array $both) {
    $funnel = fn (array $audience): FunnelDefinition => FunnelDefinition::fromArray(savedFunnel([['type' => 'landed'], ['type' => 'voted']], ['audience' => $audience]));

    expect($funnel($one)->among(FunnelAudience::fromArray($other))?->toArray()['audience'])->toBe($both)
        ->and($funnel($other)->among(FunnelAudience::fromArray($one))?->toArray()['audience'])->toBe($both);
})->with([
    'everyone' => [[], ['traffic' => 'paid'], ['traffic' => 'paid']],
    'one inside the other' => [['traffic' => 'paid', 'device' => 'mobile'], ['traffic' => 'paid', 'source' => 'paid:3', 'new_only' => true], ['traffic' => 'paid', 'source' => 'paid:3', 'device' => 'mobile', 'new_only' => true]],
    'a game of all of them' => [['landing' => 'game'], ['landing' => 'game', 'landing_id' => 7], ['landing' => 'game', 'landing_id' => 7]],
    'two countries' => [['country' => 'DE'], ['country' => 'US'], null],
    'two landings' => [['landing' => 'feed'], ['landing' => 'game', 'landing_id' => 7], null],
    'paid and unpaid' => [['traffic' => 'unpaid'], ['traffic' => 'paid'], null],
    'paid from a source nothing is paid of' => [['source' => 'google:organic'], ['traffic' => 'paid'], null],
    'paid of a campaign named by its tag, as a banner’s link is' => [['campaign' => 'tag:spring'], ['traffic' => 'paid'], ['traffic' => 'paid', 'campaign' => 'tag:spring']],
    'unpaid of a paid campaign' => [['traffic' => 'unpaid'], ['campaign' => 'paid:31'], null],
]);

it('takes the clicks of one type of paid source for paid traffic, and lets no saved funnel be of them', function () {
    $of = fn (?string $traffic): FunnelAudience => new FunnelAudience(traffic: $traffic);

    expect($of('paid')->within($of('network'))?->traffic)->toBe('network')
        ->and($of('placement')->within($of('paid'))?->traffic)->toBe('placement')
        ->and($of(null)->within($of('network'))?->traffic)->toBe('network')
        ->and($of('network')->within($of('placement')))->toBeNull()
        ->and($of('unpaid')->within($of('network')))->toBeNull()
        ->and($of('network')->within(new FunnelAudience(source: 'reddit:organic')))->toBeNull()
        ->and($of('network')->isPaid())->toBeTrue()
        ->and(fn () => FunnelAudience::fromArray(['traffic' => 'network']))->toThrow(InvalidFunnelException::class);
});

it('is asked of a game’s players from their start of it', function (array $steps, array $asked) {
    $funnel = FunnelDefinition::fromArray(savedFunnel($steps, ['audience' => ['device' => 'mobile']]))->fromGame(5);

    expect($funnel->toArray())->toBe(savedFunnel($asked, ['audience' => ['device' => 'mobile']]));
})->with(function () {
    $start = ['type' => 'game_started', 'game' => 5];
    $signedUp = ['type' => 'signed_up'];

    return [
        'from a landing' => [[['type' => 'landed'], $signedUp], [$start, $signedUp]],
        'from any game' => [[['type' => 'game_started'], ['type' => 'game_finished']], [$start, ['type' => 'game_finished', 'game' => 5]]],
        'to the end of another game' => [[['type' => 'game_started'], ['type' => 'game_finished', 'game' => 6]], [$start, ['type' => 'game_finished', 'game' => 6]]],
        'from this one' => [[$start, $signedUp], [$start, $signedUp]],
        'from one of its versions' => [[['type' => 'landed'], ['type' => 'game_started', 'game' => 5, 'version' => 7], $signedUp], [$start, $signedUp]],
        'by way of the game’s page' => [[['type' => 'landed'], ['type' => 'game_seen'], ['type' => 'game_started'], $signedUp], [$start, $signedUp]],
        'to another game' => [[['type' => 'landed'], ['type' => 'game_started', 'game' => 6], $signedUp], [$start, ['type' => 'game_started', 'game' => 6], $signedUp]],
        'from anything else' => [[['type' => 'voted'], $signedUp], [$start, ['type' => 'voted'], $signedUp]],
        'on to a game after it' => [[['type' => 'game_started'], ['type' => 'after_result', 'did' => 'next_game'], ['type' => 'game_started']], [$start, ['type' => 'after_result', 'did' => 'next_game', 'game' => 5], ['type' => 'game_started']]],
        'to the end of the game after it' => [[['type' => 'game_started'], ['type' => 'result_seen'], ['type' => 'game_started'], ['type' => 'game_finished']], [$start, ['type' => 'result_seen', 'game' => 5], ['type' => 'game_started'], ['type' => 'game_finished']]],
    ];
});

it('says why it can’t be asked of a game’s players', function (array $saved, string $says) {
    expect(fn () => FunnelDefinition::fromArray($saved)->fromGame(5))->toThrow(InvalidFunnelException::class, $says);
})->with(fn (): array => [
    'in any order' => [savedFunnel([['type' => 'landed'], ['type' => 'signed_up']], ['order' => 'any_order']), 'in any order'],
    'to the start of the game' => [savedFunnel([['type' => 'landed'], ['type' => 'game_started']]), 'ends where the game starts'],
    'by a step of one of its versions' => [savedFunnel([['type' => 'landed'], ['type' => 'game_finished', 'game' => 5, 'version' => 7]]), 'in one version of the game'],
    'as many steps as there can be' => [savedFunnel(array_fill(0, 6, ['type' => 'voted'])), 'has 6 steps already'],
]);
