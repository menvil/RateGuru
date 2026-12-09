<?php

namespace App\Support\Studio;

use App\Support\StudioAi\StudioRandom;
use Carbon\CarbonImmutable;

/**
 * When each new comment of a thread written around comments already there
 * comes (docs/architecture/studio-plans.md, "Comments for a published
 * post"), worked out by the code, never by the model — pure: it reads
 * nothing and writes nothing, and the same random draws give the same times.
 *
 * The comments already there are fixed anchors: they never move. From the
 * start the administrator set:
 *
 * - the new comments on the post follow one another with live gaps, the
 *   first a little after the start, each next one a little further apart;
 * - a reply comes after what it answers, with a live gap, and after
 *   everything before it in its branch: a reply to a comment already there
 *   never before that comment nor its replies — a comment posted at 00:15
 *   is answered from about 00:16, however early the start — and never
 *   before the start; a reply to a new comment after that comment and the
 *   replies before it;
 * - a Persona that already wrote in the thread — a comment already there,
 *   or one of the new ones, on the post or a reply — writes again no sooner
 *   than a couple of minutes after its last;
 * - when the new comments run longer than the spread, the gaps between
 *   those on the post are shortened to fit it, and the replies placed again;
 * - nothing past the latest moment the plan leaves (`$latestOffset`): a new
 *   comment that would come later is left out, never moved earlier — so a
 *   reply never comes before what it answers — and so is everything
 *   answering it.
 *
 * The start itself is no earlier than the post — the plan's checks hold it
 * there — so nothing comes before the post either. Times come out as
 * seconds after the start, the plan's own measure.
 */
final class StudioThreadTimeline
{
    /** The least and most gap before a reply, in seconds. */
    public const REPLY_GAP = [45, 480];

    /** How long a Persona waits before it writes in the thread again, in seconds. */
    public const PERSONA_GAP = 120;

    /**
     * @param  list<array{alias: string, root: string, created_at: CarbonImmutable, user_id: int}>  $anchors  the comments already there; `root` the name of the comment on the post their branch is under
     * @param  list<array{key: string, parent: string|null, persona: int}>  $slots  the new comments in the thread's order; `parent` a new comment's key or an anchor's name
     * @param  int  $spread  about how long the new comments spread over, in seconds
     * @param  int  $latestOffset  the latest a comment may come, in seconds after the start
     * @return array<string, int> each new comment's moment, in seconds after the start; none for one that would come past the latest
     */
    public static function place(CarbonImmutable $start, array $anchors, array $slots, StudioRandom $random, int $spread, int $latestOffset): array
    {
        // The draws are made once, so shortening the gaps keeps every other choice.
        $rootGaps = [];
        $replyGaps = [];
        $roots = 0;

        foreach ($slots as $slot) {
            if ($slot['parent'] === null) {
                $rootGaps[$slot['key']] = $roots === 0
                    ? $random->int(30, 240)
                    : $random->int((int) (60 * (1 + $roots / 2)), 300 * (1 + $roots));
                $roots++;
            } else {
                $replyGaps[$slot['key']] = $random->int(self::REPLY_GAP[0], self::REPLY_GAP[1]);
            }
        }

        $at = self::laidOut($start, $anchors, $slots, $rootGaps, $replyGaps, 1.0);
        $answersNew = fn (array $slot): bool => $slot['parent'] === null || ! array_key_exists($slot['parent'], self::byAlias($anchors));
        $newest = max([0, ...array_map(fn (array $slot): int => $answersNew($slot) ? $at[$slot['key']] - $start->getTimestamp() : 0, $slots)]);

        if ($spread > 0 && $newest > $spread) {
            $at = self::laidOut($start, $anchors, $slots, $rootGaps, $replyGaps, $spread / $newest);
        }

        $offsets = [];

        foreach ($slots as $slot) {
            $offset = $at[$slot['key']] - $start->getTimestamp();

            if ($offset <= max(0, $latestOffset)) {
                $offsets[$slot['key']] = max(0, $offset);
            }
        }

        return $offsets;
    }

    /**
     * @param  list<array{alias: string, root: string, created_at: CarbonImmutable, user_id: int}>  $anchors
     * @param  list<array{key: string, parent: string|null, persona: int}>  $slots
     * @param  array<string, int>  $rootGaps
     * @param  array<string, int>  $replyGaps
     * @return array<string, int> each new comment's moment, as a timestamp
     */
    private static function laidOut(CarbonImmutable $start, array $anchors, array $slots, array $rootGaps, array $replyGaps, float $scale): array
    {
        $begin = $start->getTimestamp();
        $byAlias = self::byAlias($anchors);
        $branchLast = [];
        $personaLast = [];

        foreach ($anchors as $anchor) {
            $created = $anchor['created_at']->getTimestamp();
            $branchLast[$anchor['root']] = max($branchLast[$anchor['root']] ?? $created, $created);
            $personaLast[$anchor['user_id']] = max($personaLast[$anchor['user_id']] ?? $created, $created);
        }

        $at = [];
        $cursor = $begin;

        foreach ($slots as $slot) {
            if ($slot['parent'] === null) {
                $cursor += max(1, (int) round($rootGaps[$slot['key']] * $scale));

                if (isset($personaLast[$slot['persona']])) {
                    $cursor = max($cursor, $personaLast[$slot['persona']] + self::PERSONA_GAP);
                }

                $at[$slot['key']] = $cursor;
                $branchLast['new:'.$slot['key']] = $cursor;
                $personaLast[$slot['persona']] = max($personaLast[$slot['persona']] ?? $cursor, $cursor);
            }
        }

        foreach ($slots as $slot) {
            $parent = $slot['parent'];

            if ($parent === null) {
                continue;
            }

            if (isset($byAlias[$parent])) {
                $anchor = $byAlias[$parent];
                $branch = $anchor['root'];
                $base = max($begin, $anchor['created_at']->getTimestamp(), $branchLast[$branch] ?? $begin);
            } else {
                $branch = 'new:'.$parent;
                $base = max($begin, $at[$parent] ?? $begin, $branchLast[$branch] ?? $begin);
            }

            $moment = $base + $replyGaps[$slot['key']];

            if (isset($personaLast[$slot['persona']])) {
                $moment = max($moment, $personaLast[$slot['persona']] + self::PERSONA_GAP);
            }

            $at[$slot['key']] = $moment;
            $branchLast[$branch] = $moment;
            $personaLast[$slot['persona']] = max($personaLast[$slot['persona']] ?? $moment, $moment);
        }

        return $at;
    }

    /**
     * @param  list<array{alias: string, root: string, created_at: CarbonImmutable, user_id: int}>  $anchors
     * @return array<string, array{alias: string, root: string, created_at: CarbonImmutable, user_id: int}>
     */
    private static function byAlias(array $anchors): array
    {
        $byAlias = [];

        foreach ($anchors as $anchor) {
            $byAlias[$anchor['alias']] = $anchor;
        }

        return $byAlias;
    }
}
