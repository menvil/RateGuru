<?php

namespace App\Actions\Analytics;

use App\Models\AnalyticsCell;
use App\Models\AnalyticsCellAccount;
use App\Models\AnalyticsFirstPostCell;
use App\Models\AnalyticsFunnelCell;
use App\Models\AnalyticsLandingPostCell;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsPostCell;
use App\Queries\Analytics\AnalyticsCellsQuery;
use App\Queries\Analytics\AnalyticsRollupGate;
use Illuminate\Support\Facades\DB;

/**
 * Writes the cells of one network day's people again (analytics_cells,
 * docs/architecture/analytics.md, "The cells of each day's people"), from the
 * day's rows of analytics_visits, in one transaction: each browser of the day
 * a set takes that has no number yet is given the next one (analytics_pids);
 * the day's cells and accounts are deleted and read again at every level
 * (AnalyticsCellsQuery), and each post's people of the day with them, the
 * accounts of the day by the post their session opened first, the people of
 * each registration step (analytics_funnel_cells) and of each post landed on
 * (analytics_landing_post_cells). Only on
 * PostgreSQL with the roaringbitmap extension; elsewhere it does nothing.
 * Called after the day's rows are written (RefreshAnalyticsDayAction).
 */
final class RefreshAnalyticsCellsAction
{
    public function __construct(private readonly AnalyticsRollupGate $gate, private readonly AnalyticsCellsQuery $cells) {}

    /** @return bool whether the day's cells were written: false where they are not kept */
    public function handle(string $day): bool
    {
        if (! $this->gate->cellsKept()) {
            return false;
        }

        DB::transaction(function () use ($day): void {
            AnalyticsPid::query()->insertUsing(['visitor_key', 'pid'], $this->cells->freshNumbers($day));

            AnalyticsCell::query()->where('network_day', $day)->delete();
            AnalyticsCellAccount::query()->where('network_day', $day)->delete();
            AnalyticsPostCell::query()->where('network_day', $day)->delete();
            AnalyticsFirstPostCell::query()->where('network_day', $day)->delete();
            AnalyticsFunnelCell::query()->where('network_day', $day)->delete();
            AnalyticsLandingPostCell::query()->where('network_day', $day)->delete();

            AnalyticsCell::query()->insertUsing(AnalyticsCellsQuery::cellColumns(), $this->cells->cells($day));
            AnalyticsCellAccount::query()->insertUsing(AnalyticsCellsQuery::accountColumns(), $this->cells->accounts($day));
            AnalyticsPostCell::query()->insertUsing(AnalyticsCellsQuery::postCellColumns(), $this->cells->postCells($day));
            AnalyticsFirstPostCell::query()->insertUsing(AnalyticsCellsQuery::firstPostCellColumns(), $this->cells->firstPostCells($day));
            AnalyticsFunnelCell::query()->insertUsing(AnalyticsCellsQuery::funnelCellColumns(), $this->cells->funnelCells($day));
            AnalyticsLandingPostCell::query()->insertUsing(AnalyticsCellsQuery::landingPostCellColumns(), $this->cells->landingPostCells($day));
        });

        return true;
    }
}
