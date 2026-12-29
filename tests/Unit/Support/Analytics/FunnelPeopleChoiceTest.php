<?php

use App\Support\Analytics\Funnels\FunnelCrowd;
use App\Support\Analytics\Funnels\FunnelPeopleChoice;

/*
 * What is looked at in the people of a funnel's step, as the page's address
 * says it: read as far as it can mean something, told back in as few words,
 * and the list it is of.
 */

it('reads what an address says, and leaves out what it can’t mean', function (mixed $given, ?array $told) {
    expect(FunnelPeopleChoice::read($given)?->toArray())->toBe($told);
})->with([
    'a step alone' => [['step' => '2'], ['step' => '2']],
    'everything' => [
        ['step' => 3, 'end' => '1', 'by' => 'country', 'source' => 'paid:4', 'device' => 'mobile', 'country' => 'DE', 'landing' => 'post', 'day' => '2026-11-04', 'page' => '12'],
        ['step' => '3', 'end' => '1', 'by' => 'country', 'source' => 'paid:4', 'device' => 'mobile', 'country' => 'DE', 'landing' => 'post', 'day' => '2026-11-04', 'page' => '12'],
    ],
    'as it opens' => [['step' => '1', 'end' => '', 'by' => 'source', 'page' => '1'], ['step' => '1']],
    'what is not known of a visit' => [['step' => '1', 'source' => FunnelCrowd::UNKNOWN, 'country' => FunnelCrowd::UNKNOWN, 'landing' => FunnelCrowd::UNKNOWN, 'day' => FunnelCrowd::UNKNOWN], ['step' => '1', 'source' => FunnelCrowd::UNKNOWN, 'country' => FunnelCrowd::UNKNOWN]],
    'nothing any of it can be' => [['step' => '1', 'end' => 'yes', 'by' => 'weather', 'source' => ['x'], 'device' => 'fridge', 'country' => 'de', 'landing' => 'moon', 'day' => '2026-02-30', 'page' => '-3', 'other' => 'x'], ['step' => '1']],
    'a day that is none' => [['step' => '1', 'day' => 'yesterday'], ['step' => '1']],
    'a day with something after it' => [['step' => '1', 'day' => "2026-11-04\0"], ['step' => '1']],
    'a page past any' => [['step' => '1', 'page' => '99999'], ['step' => '1']],
    'no step' => [['by' => 'country'], null],
    'the seventh step' => [['step' => '7'], null],
    'a step that is no number' => [['step' => '1 or 1=1'], null],
    'no choice at all' => ['2', null],
    'nothing' => [null, null],
]);

it('is of those who got to the end at the last step, and of nobody past it', function () {
    $third = FunnelPeopleChoice::read(['step' => '3', 'device' => 'mobile']);

    expect($third->within(4)->end)->toBeFalse()
        ->and($third->within(3)->end)->toBeTrue()
        ->and($third->within(3)->only)->toBe(['device' => 'mobile'])
        ->and($third->within(2))->toBeNull();
});

it('names the list it is of', function () {
    $stopped = FunnelPeopleChoice::read(['step' => '2', 'country' => 'DE', 'day' => '2026-11-04']);

    expect($stopped->crowd(4))->toEqual(new FunnelCrowd(2, stopped: true, country: 'DE', day: '2026-11-04'))
        ->and($stopped->of(true)->crowd(4))->toEqual(new FunnelCrowd(4, stopped: false));
});

it('narrows the list from its first page on, and changes what the people are told apart by where it is', function () {
    $looked = FunnelPeopleChoice::read(['step' => '2', 'device' => 'mobile', 'page' => '4']);

    expect($looked->narrowed('country', 'DE')->toArray())->toBe(['step' => '2', 'device' => 'mobile', 'country' => 'DE'])
        ->and($looked->narrowed('device', '')->toArray())->toBe(['step' => '2'])
        ->and($looked->narrowed('device', 'fridge')->toArray())->toBe(['step' => '2'])
        ->and($looked->narrowed('step', '5')->toArray())->toBe(['step' => '2', 'device' => 'mobile'])
        ->and($looked->toldApartBy('landing')->toArray())->toBe(['step' => '2', 'by' => 'landing', 'device' => 'mobile', 'page' => '4'])
        ->and($looked->toldApartBy(['x'])->toArray())->toBe($looked->toArray())
        ->and($looked->at('6')->page)->toBe(6)
        ->and($looked->at('none')->page)->toBe(1)
        ->and($looked->everyone()->toArray())->toBe(['step' => '2'])
        ->and($looked->of(true)->toArray())->toBe(['step' => '2', 'end' => '1']);
});
