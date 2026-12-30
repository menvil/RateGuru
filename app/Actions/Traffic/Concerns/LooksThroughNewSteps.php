<?php

namespace App\Actions\Traffic\Concerns;

use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * How the goals people reached are looked for right after the moments were
 * written (RecordGoalsReachedAction, TellGoalsReachedAction,
 * MarkFlowGoalsReachedAction): whoever took a step since the last time is
 * looked at again, a few hundred people at a time. How far it got is kept, so
 * a pass cut short goes on from there; and one a goal couldn't be asked in is
 * made again, until it was tried for half an hour: then it goes on without.
 */
trait LooksThroughNewSteps
{
    /** How many passes in a row the same moments are looked through while a goal fails: one a minute. */
    public const int TRIES = 30;

    /** How many of the moments written since are looked through at a time. */
    private const int MOMENTS = 5000;

    /** How many people a goal is asked of at a time. */
    private const int PEOPLE = 200;

    /**
     * @param  string  $place  the column of AnalyticsRollupState the last moment looked through is kept in
     * @param  string  $tries  and the one how many times in a row the next were in vain is
     * @param  CarbonImmutable|null  $since  from when on goals are looked for, the first time; null while none is
     * @param  float  $deadline  until so late (microtime())
     * @param  Closure(non-empty-list<int>): (array<int, Throwable>|null)  $look  looks for them of these people: each goal that failed, or null when the moments can't be read any more
     */
    private function lookThrough(string $place, string $tries, ?CarbonImmutable $since, float $deadline, Closure $look): void
    {
        $state = AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID);
        $kept = $state->first([$place, $tries]);
        $after = $kept?->getAttribute($place);

        if ($since === null) {
            // Begun anew once goals are looked for again: what was done in between isn't theirs.
            $after === null ?: $state->update([$place => null, $tries => 0]);

            return;
        }

        if ($after === null) {
            $after = self::before($since);
            $state->update([$place => $after]);
        }

        $tried = (int) $kept?->getAttribute($tries);

        do {
            $moments = AnalyticsMoment::query()->where('id', '>', $after)->orderBy('id')->limit(self::MOMENTS)->toBase()->get(['id', 'person_key']);

            if ($moments->isEmpty()) {
                return;
            }

            $failed = [];

            foreach ($moments->pluck('person_key')->map(fn (mixed $person): int => (int) $person)->unique()->values()->chunk(self::PEOPLE) as $people) {
                $failures = $look(array_values($people->all()));

                if ($failures === null) {
                    // The steps stopped being read meanwhile: from here on again once they are.
                    return;
                }

                $failed += $failures;
            }

            array_map(report(...), $failed);

            if ($failed !== [] && ++$tried < self::TRIES) {
                $state->update([$tries => $tried]);

                return;
            }

            $tried = 0;
            $after = (int) $moments->last()->id;
            $state->update([$place => $after, $tries => 0]);
        } while ($moments->count() === self::MOMENTS && microtime(true) < $deadline);
    }

    /** The last moment before those of a day on — of the day before, too: a network's own day can be behind. */
    private static function before(CarbonImmutable $at): int
    {
        $first = AnalyticsMoment::query()->where('day', '>=', $at->utc()->subDay()->toDateString())->min('id');

        return $first === null ? (int) AnalyticsMoment::query()->max('id') : (int) $first - 1;
    }
}
