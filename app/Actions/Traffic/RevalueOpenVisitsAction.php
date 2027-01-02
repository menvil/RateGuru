<?php

namespace App\Actions\Traffic;

use App\Actions\Analytics\MarkAnalyticsDayAction;
use App\Models\TrafficVisit;
use App\Services\Traffic\TrafficVisitWorth;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Presets\PresetSchema;
use App\Support\Traffic\Worth\GoalTime;
use App\Support\Traffic\Worth\VisitValue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Brings the worth of the visits still open up to date after the chances
 * were worked out anew, or as they age: new visitors' visits without an
 * account that may still bring one, and those with an account or a goal they
 * brought for as long as any goal can still have time — of the visits the
 * tracker counts; a visit to the rest of the site is worth nothing for good
 * (TrafficVisit::scopeTracked()). In batches by key, each visit locked while it
 * is worked out; a value is written only when it moved, and a visit that
 * closed goes to 0.
 */
final class RevalueOpenVisitsAction
{
    private const int BATCH = 500;

    private const string NOTICEABLE = '0.00005';

    /**
     * How long a visit is still swept after it closed: a night or a few the
     * scheduler missed still bring a closed visit to 0, rather than leaving it
     * outside every later scan with the worth it last had.
     */
    private const int SWEPT_AFTER_CLOSE_DAYS = 7;

    public function __construct(private readonly TrafficVisitWorth $worth, private readonly MarkAnalyticsDayAction $analytics) {}

    public function handle(CarbonImmutable $now): int
    {
        // A visit is open until its own close — a paid click a week after the window it was given, an unpaid visit two weeks after it came —
        // whatever the sources' windows are now; the longest window there can be bounds the scan.
        $coarse = $now->subDays(max(max(PresetSchema::ATTRIBUTION_DAYS) + VisitValue::PAID_CLOSES_AFTER_WINDOW_DAYS, VisitValue::UNPAID_CLOSES_AFTER_DAYS) + self::SWEPT_AFTER_CLOSE_DAYS);
        $paidHeldSince = $now->subDays(VisitValue::PAID_CLOSES_AFTER_WINDOW_DAYS + self::SWEPT_AFTER_CLOSE_DAYS);
        $unpaidSince = $now->subDays(VisitValue::UNPAID_CLOSES_AFTER_DAYS + self::SWEPT_AFTER_CLOSE_DAYS);
        $goalsSince = $now->subDays(max(PresetSchema::ATTRIBUTION_DAYS) + GoalTime::LONGEST_DAYS + self::SWEPT_AFTER_CLOSE_DAYS);
        $recheckedSince = $now->utc()->subDays((int) config('analytics.rollup.recheck_days') - 1)->toDateString();
        $changed = 0;
        $after = 0;

        do {
            $ids = TrafficVisit::query()
                ->tracked()
                ->where('id', '>', $after)
                // The page ran, or the visitor signed up all the same: a click that reached nothing is worth nothing and stays out.
                ->where(fn ($ran) => $ran->whereNotNull('opened_at')->orWhereNotNull('signup_at'))
                ->where('known', false)
                ->where(fn ($open) => $open
                    ->where(fn ($young) => $young->whereNull('account_at')->where('arrived_at', '>=', $coarse)->where(fn ($closing) => $closing
                        ->where(fn ($paid) => $paid->whereNotNull('holds_until')->where('holds_until', '>=', $paidHeldSince))
                        ->orWhere(fn ($unpaid) => $unpaid->whereNull('holds_until')->where('arrived_at', '>=', $unpaidSince))))
                    ->orWhere(fn ($brought) => $brought->where('arrived_at', '>=', $goalsSince)->where(fn ($one) => $one->whereNotNull('account_at')->orWhereHas('goals'))))
                ->orderBy('id')
                ->limit(self::BATCH)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $after = (int) end($ids);

            DB::transaction(function () use ($ids, $now, $recheckedSince, &$changed): void {
                $days = [];

                foreach (TrafficVisit::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get() as $visit) {
                    $values = $this->worth->values($visit, $now);

                    // What it brought stands still until it brings more: any difference is one, however small.
                    $earned = ! TrafficMoney::of($visit->value_real)->isEqualTo(TrafficMoney::of($values['real']));

                    if ($earned || $this->moved($visit->value_expected, $values['expected'])) {
                        TrafficVisit::query()->whereKey($visit->id)->update(['value_real' => $values['real'], 'value_expected' => $values['expected']]);
                        $changed++;

                        // Of a day Analytics reads no more each night, only what is final is worth reading it whole: a chance moves every one of them a little.
                        if ($visit->network_day < $recheckedSince && ($earned || TrafficMoney::of($values['expected'])->isZero())) {
                            $days[$visit->network_day] = true;
                        }
                    }
                }

                foreach (array_keys($days) as $day) {
                    $this->analytics->handle($day, $now);
                }
            });
        } while (count($ids) === self::BATCH);

        return $changed;
    }

    private function moved(mixed $stored, string $worked): bool
    {
        $stored = TrafficMoney::of($stored);
        $worked = TrafficMoney::of($worked);

        // Nothing is nothing: a closed visit's last crumb goes, however small.
        if ($worked->isZero() && ! $stored->isZero()) {
            return true;
        }

        return $stored->minus($worked)->abs()->isGreaterThan(TrafficMoney::of(self::NOTICEABLE));
    }
}
