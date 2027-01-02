<?php

namespace App\Queries\Traffic;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\TrafficVisit;
use App\Support\Traffic\Worth\ChanceCalculator;
use App\Support\Traffic\Worth\ConfirmationCurve;
use App\Support\Traffic\Worth\VisitValue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The visits the chances are worked out from, in one pass over the last 120
 * days (docs/architecture/traffic.md, "Worth"): new visitors' visits the
 * tracker counts — paid clicks and game visits, never a visit to the rest of
 * the site (TrafficVisit::scopeTracked()) — whose page ran in a browser and
 * that have matured — a paid click 7 days after its
 * window, by when an unconfirmed account is gone; an unpaid visit after 14
 * days — counted by game, source, channel, device, country and rounds
 * answered: how many reached each step and how many of those became a
 * confirmed account, how many accounts posted and came back, and how soon
 * accounts were confirmed. Conditional sums with every value bound.
 */
final class TrafficChanceSampleQuery implements RawSqlPersistenceBoundary
{
    public const int DAYS = 120;

    /** @var non-empty-list<string> what tells one cell of the sample from another */
    public const array KEYS = ['game_id', 'source_id', 'channel', 'device', 'country', 'rounds_answered'];

    /** @return list<array<string, mixed>> */
    public function rows(CarbonImmutable $now): array
    {
        $selects = ['COUNT(*) AS visits', 'SUM(CASE WHEN account_at IS NOT NULL THEN 1 ELSE 0 END) AS accounts'];
        $bindings = [];

        foreach (ChanceCalculator::MILESTONES as $step) {
            $column = $step.'_at';
            $selects[] = "SUM(CASE WHEN {$column} IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_n";
            $selects[] = "SUM(CASE WHEN {$column} IS NOT NULL AND account_at IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_x";
        }

        // How often accounts post and come back: read by an earlier release alone, should a rollback run one again.
        $selects[] = 'SUM(CASE WHEN account_at IS NOT NULL AND signup_at <= ? THEN 1 ELSE 0 END) AS post_n';
        $selects[] = 'SUM(CASE WHEN account_at IS NOT NULL AND signup_at <= ? AND post_published_at IS NOT NULL THEN 1 ELSE 0 END) AS post_x';
        $selects[] = 'SUM(CASE WHEN account_at IS NOT NULL AND signup_at <= ? THEN 1 ELSE 0 END) AS returned_n';
        $selects[] = 'SUM(CASE WHEN account_at IS NOT NULL AND signup_at <= ? AND returned_at IS NOT NULL THEN 1 ELSE 0 END) AS returned_x';
        array_push($bindings, $now->subDays(VisitValue::POST_BONUS_DAYS), $now->subDays(VisitValue::POST_BONUS_DAYS), $now->subDays(VisitValue::RETURN_BONUS_DAYS), $now->subDays(VisitValue::RETURN_BONUS_DAYS));

        foreach (ConfirmationCurve::GRID as $index => $seconds) {
            $selects[] = "SUM(CASE WHEN account_at IS NOT NULL AND account_after_seconds <= ? THEN 1 ELSE 0 END) AS curve_{$index}";
            $bindings[] = $seconds;
        }

        $query = $this->matured($now)->groupBy(...self::KEYS)->select(self::KEYS)->selectRaw(implode(', ', $selects), $bindings);

        // In one order whatever plan the database picks: the same visits give the same cells.
        foreach (self::KEYS as $key) {
            $query->orderBy($key);
        }

        return $query
            ->toBase()
            ->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * New visitors' visits the tracker counts whose page ran, of the last 120
     * days: whatever a goal brings is one of these visits'
     * (TrafficGoalSampleQuery).
     *
     * @return Builder<TrafficVisit>
     */
    public function visits(CarbonImmutable $now): Builder
    {
        return TrafficVisit::query()->tracked()->where('arrived_at', '>=', $now->subDays(self::DAYS))->whereNotNull('opened_at')->where('known', false);
    }

    /**
     * Those of them that have matured.
     *
     * @return Builder<TrafficVisit>
     */
    public function matured(CarbonImmutable $now): Builder
    {
        return $this->visits($now)->where(fn (Builder $matured): Builder => $matured
            ->where(fn (Builder $paid): Builder => $paid->whereNotNull('holds_until')->where('holds_until', '<=', $now->subDays(VisitValue::PAID_CLOSES_AFTER_WINDOW_DAYS)))
            ->orWhere(fn (Builder $unpaid): Builder => $unpaid->whereNull('holds_until')->where('arrived_at', '<=', $now->subDays(VisitValue::UNPAID_CLOSES_AFTER_DAYS))));
    }
}
