<?php

namespace App\Actions\Analytics;

use App\Models\TrafficVisit;
use App\Models\TrafficVisitStay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Something was done in a browser a paid click still holds: a page ran, a
 * post was opened, voted on or shared. No visit is recorded of it — the
 * browser's steps go to the click — and a page without a game leaves the
 * click itself as it was, so its network hears what it always did. That the
 * visitor was there is kept beside it: a row a stay (`traffic_visit_stays`),
 * from the first thing done to the last with no silence of
 * `analytics.session_minutes` between, as `last_seen_at` says of a visit the
 * site records itself.
 *
 * A stay can begin with a return: the click's day is marked then to be read
 * again (MarkAnalyticsDayAction). What fails here is reported and stops
 * nothing the visitor does.
 *
 * Two requests at once can begin two stays where there was one: they lie
 * within a silence of each other, and whoever reads them takes them for one
 * (VisitSteps).
 */
final class RecordHeldBrowserStayAction
{
    public function __construct(private readonly MarkAnalyticsDayAction $analytics) {}

    public function handle(TrafficVisit $click, CarbonImmutable $now): void
    {
        if ($click->holds_until === null || $click->holds_until->lessThan($now)) {
            return;
        }

        // Once whatever the caller writes is: its failure is not theirs, and it locks nothing of the click's before them.
        DB::afterCommit(function () use ($click, $now): void {
            try {
                DB::transaction(fn () => $this->record($click, $now->utc()->startOfSecond()));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function record(TrafficVisit $click, CarbonImmutable $now): void
    {
        $stays = fn (): Builder => TrafficVisitStay::query()->where('visit_id', $click->id);
        $going = $now->subMinutes((int) config('analytics.session_minutes'));

        if ($stays()->where('last_at', '>=', $going)->where('last_at', '<', $now)->update(['last_at' => $now]) > 0) {
            return;
        }

        // Of the same second, or of one that ran later and was recorded first; one begun meanwhile that ends sooner doesn't say it.
        if ($stays()->where('began_at', '<=', $now)->where('last_at', '>=', $now)->exists()) {
            return;
        }

        if (TrafficVisitStay::query()->insertOrIgnore(['visit_id' => $click->id, 'began_at' => $now, 'last_at' => $now]) > 0) {
            $this->analytics->handle($click->network_day, $now);
        }
    }
}
