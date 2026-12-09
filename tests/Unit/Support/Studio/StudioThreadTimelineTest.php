<?php

use App\Support\Studio\StudioThreadTimeline;
use App\Support\StudioAi\StudioRandom;
use Carbon\CarbonImmutable;

/*
 * When each new comment of a thread written around comments already there
 * comes: the comments already there never move, a reply never comes before
 * what it answers nor before the start, and the same draws give the same
 * times.
 */

/** A comment already under the post, by its name, in its branch, at that moment, by that user. */
function timelineAnchor(string $alias, string $root, string $at, int $user = 900): array
{
    return ['alias' => $alias, 'root' => $root, 'created_at' => CarbonImmutable::parse($at, 'UTC'), 'user_id' => $user];
}

/** The moments the timeline gives, as UTC times of day. */
function timelineMoments(CarbonImmutable $start, array $offsets): array
{
    return array_map(fn (int $seconds): string => $start->addSeconds($seconds)->format('H:i:s'), $offsets);
}

it('answers a comment posted at 00:15 from about 00:16 on, however early the start', function () {
    $start = CarbonImmutable::parse('2026-12-01 00:10:00', 'UTC');
    $offsets = StudioThreadTimeline::place(
        $start,
        [timelineAnchor('posted_1', 'comment:1', '2026-12-01 00:15:00')],
        [['key' => 'c1', 'parent' => 'posted_1', 'persona' => 7]],
        StudioRandom::seeded(4),
        21600,
        2_592_000,
    );

    expect($start->addSeconds($offsets['c1'])->greaterThanOrEqualTo(CarbonImmutable::parse('2026-12-01 00:15:45', 'UTC')))->toBeTrue()
        ->and($start->addSeconds($offsets['c1'])->lessThanOrEqualTo(CarbonImmutable::parse('2026-12-01 00:23:00', 'UTC')))->toBeTrue();
});

it('answers a comment after everything already in its branch, and never before the start', function () {
    $start = CarbonImmutable::parse('2026-12-01 01:00:00', 'UTC');
    $offsets = StudioThreadTimeline::place(
        $start,
        [
            timelineAnchor('posted_1', 'comment:1', '2026-12-01 00:15:00'),
            // Its reply, later than the start.
            timelineAnchor('posted_2', 'comment:1', '2026-12-01 01:30:00', 901),
            timelineAnchor('posted_3', 'comment:3', '2026-12-01 00:20:00', 902),
        ],
        [
            ['key' => 'c1', 'parent' => 'posted_1', 'persona' => 7],
            ['key' => 'c2', 'parent' => 'posted_3', 'persona' => 8],
            ['key' => 'c3', 'parent' => 'posted_1', 'persona' => 9],
        ],
        StudioRandom::seeded(11),
        21600,
        2_592_000,
    );

    expect($start->addSeconds($offsets['c1'])->greaterThan(CarbonImmutable::parse('2026-12-01 01:30:00', 'UTC')))->toBeTrue()
        // An answer to a comment of before the start comes after the start.
        ->and($offsets['c2'])->toBeGreaterThanOrEqual(StudioThreadTimeline::REPLY_GAP[0])
        // The second reply in a branch after the first.
        ->and($offsets['c3'])->toBeGreaterThan($offsets['c1']);
});

it('lays the new comments on the post out after the start, each later than the one before, and a reply after its comment', function () {
    $start = CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC');
    $offsets = StudioThreadTimeline::place(
        $start,
        [],
        [
            ['key' => 'c1', 'parent' => null, 'persona' => 1],
            ['key' => 'c2', 'parent' => null, 'persona' => 2],
            ['key' => 'c3', 'parent' => 'c1', 'persona' => 3],
            ['key' => 'c4', 'parent' => null, 'persona' => 4],
            ['key' => 'c5', 'parent' => 'c1', 'persona' => 5],
        ],
        StudioRandom::seeded(3),
        21600,
        2_592_000,
    );

    expect($offsets['c1'])->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(240)
        ->and($offsets['c2'])->toBeGreaterThan($offsets['c1'])
        ->and($offsets['c4'])->toBeGreaterThan($offsets['c2'])
        ->and($offsets['c3'])->toBeGreaterThan($offsets['c1'])
        ->and($offsets['c5'])->toBeGreaterThan($offsets['c3']);
});

it('keeps a persona that already wrote in the thread a couple of minutes from its last comment', function () {
    $start = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');
    $offsets = StudioThreadTimeline::place(
        $start,
        [timelineAnchor('posted_1', 'comment:1', '2026-12-01 00:00:00', 900), timelineAnchor('posted_2', 'comment:2', '2026-12-01 00:30:00', 7)],
        [['key' => 'c1', 'parent' => 'posted_1', 'persona' => 7]],
        StudioRandom::seeded(5),
        21600,
        2_592_000,
    );

    expect($offsets['c1'])->toBeGreaterThanOrEqual(30 * 60 + StudioThreadTimeline::PERSONA_GAP);
});

it('shortens the gaps of a long thread to its spread', function () {
    $slots = array_map(fn (int $index): array => ['key' => 'c'.$index, 'parent' => null, 'persona' => $index], range(1, 40));
    $start = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');

    $loose = StudioThreadTimeline::place($start, [], $slots, StudioRandom::seeded(9), 0, 2_592_000);
    $spread = StudioThreadTimeline::place($start, [], $slots, StudioRandom::seeded(9), 3600, 2_592_000);

    expect(max($loose))->toBeGreaterThan(3600)
        ->and(max($spread))->toBeLessThanOrEqual(3600)
        ->and(array_values($spread))->toBe(array_values(array_unique($spread)));
});

it('leaves out a comment that would come past the latest moment the plan leaves — never moving a reply before what it answers — and every reply under it', function () {
    $start = CarbonImmutable::parse('2038-01-19 00:00:00', 'UTC');
    $offsets = StudioThreadTimeline::place(
        $start,
        [timelineAnchor('posted_1', 'comment:1', '2038-01-19 02:00:00')],
        [
            ['key' => 'c1', 'parent' => null, 'persona' => 1],
            // Its comment was posted two hours after the start: no answer fits the hour left.
            ['key' => 'c2', 'parent' => 'posted_1', 'persona' => 2],
        ],
        StudioRandom::seeded(1),
        21600,
        3600,
    );

    expect(array_keys($offsets))->toBe(['c1'])
        ->and($offsets['c1'])->toBeLessThanOrEqual(3600);

    $late = StudioThreadTimeline::place(
        $start,
        [],
        [['key' => 'c1', 'parent' => null, 'persona' => 1], ['key' => 'c2', 'parent' => 'c1', 'persona' => 2]],
        StudioRandom::seeded(1),
        0,
        10,
    );

    expect($late)->toBe([]);
});

it('keeps a persona two minutes from its own last comment, the new ones on the post among them', function () {
    $start = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');
    $offsets = StudioThreadTimeline::place(
        $start,
        [],
        [
            ['key' => 'c1', 'parent' => null, 'persona' => 7],
            ['key' => 'c2', 'parent' => null, 'persona' => 7],
            ['key' => 'c3', 'parent' => 'c2', 'persona' => 7],
        ],
        StudioRandom::seeded(2),
        21600,
        2_592_000,
    );

    expect($offsets['c2'] - $offsets['c1'])->toBeGreaterThanOrEqual(StudioThreadTimeline::PERSONA_GAP)
        ->and($offsets['c3'] - $offsets['c2'])->toBeGreaterThanOrEqual(StudioThreadTimeline::PERSONA_GAP);
});

it('gives the same times for the same draws', function () {
    $start = CarbonImmutable::parse('2026-12-01 00:10:00', 'UTC');
    $anchors = [timelineAnchor('posted_1', 'comment:1', '2026-12-01 00:15:00')];
    $slots = [['key' => 'c1', 'parent' => null, 'persona' => 1], ['key' => 'c2', 'parent' => 'posted_1', 'persona' => 2], ['key' => 'c3', 'parent' => 'c1', 'persona' => 3]];

    expect(timelineMoments($start, StudioThreadTimeline::place($start, $anchors, $slots, StudioRandom::seeded(42), 21600, 2_592_000)))
        ->toBe(timelineMoments($start, StudioThreadTimeline::place($start, $anchors, $slots, StudioRandom::seeded(42), 21600, 2_592_000)));
});
