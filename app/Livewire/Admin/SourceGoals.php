<?php

namespace App\Livewire\Admin;

use App\Enums\TrafficDevice;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelReport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Analytics → Overview, Traffic sources with a goal chosen: how many of each
 * source's people reached it, and the share they are of those who entered it.
 *
 * The table is the page's, its other figures read with it; a goal takes
 * seconds to count on a busy site, so this counts it apart (FunnelReadings)
 * and hands the figures to the column (`source-goals`), where each cell waits
 * for its own. Under the table it says what is counted, and when it was. The
 * page draws another one for other days, another device, goal or sources.
 *
 * @phpstan-import-type Kept from FunnelFigures
 */
final class SourceGoals extends Component
{
    #[Locked]
    public int $goal = 0;

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    #[Locked]
    public string $device = '';

    /** @var list<string> the sources listed (AnalyticsSource), an empty one for the visits before sources were recorded */
    #[Locked]
    public array $sources = [];

    /** @var array{of: string, sources: array<string, Kept>, rest: Kept, all: Kept, at: string}|array{} what was read, and the days it is of */
    #[Locked]
    public array $read = [];

    #[Locked]
    public bool $failed = false;

    /** The moment Refresh was last pressed at: figures kept from before it don't count. */
    #[Locked]
    public string $since = '';

    /** How many times figures were asked for: another each time, so the next request follows every answer. */
    #[Locked]
    public int $asked = 0;

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess() && config('analytics.funnels.enabled'), 403);
    }

    public function readFigures(): void
    {
        $this->asked++;
        $period = $this->readPeriod();

        try {
            $this->take($period, count: true);
            $this->failed = $this->read === [];
        } catch (Throwable $failed) {
            report($failed);
            $this->failed = true;
        }
    }

    public function refreshFigures(): void
    {
        $this->asked++;
        $this->since = CarbonImmutable::now('UTC')->toIso8601String();
        [$this->read, $this->failed] = [[], false];
    }

    public function render(): View
    {
        $period = $this->readPeriod();
        $goal = $this->goal();
        $counts = $goal === null ? null : $this->counts($goal);
        $reads = app(AnalyticsRollupGate::class)->readsMoments();

        if ($this->read === [] && ! $this->failed) {
            $this->take($period, count: false);
        }

        $waits = $this->read === [] && ! $this->failed && $reads && $counts !== null;

        return view('livewire.admin.source-goals', [
            'name' => $goal?->name,
            'href' => $goal === null ? null : GrowthAnalyticsPage::getUrl(array_filter(['tab' => 'funnels', 'funnel' => (string) $goal->id, 'period' => $this->period, 'from' => $this->from, 'to' => $this->to], fn (string $value): bool => $value !== '')),
            'state' => match (true) {
                $counts === null => 'uncounted',
                ! $reads && $this->read === [] => 'unread',
                $this->failed => 'failed',
                $waits => 'reading',
                default => 'read',
            },
            'figures' => $waits ? null : $this->cells(),
            'readAt' => $this->read === [] ? null : CarbonImmutable::parse($this->read['at'])->utc()->format('H:i'),
        ]);
    }

    /** Takes what is kept of the figures, or — asked to — counts them now. */
    private function take(AnalyticsPeriod $period, bool $count): void
    {
        $goal = $this->goal();
        $counts = $goal === null ? null : $this->counts($goal);
        $read = $counts === null ? null : app(FunnelReadings::class)->sources($counts, $period, $this->sources, $count, $this->since === '' ? null : CarbonImmutable::parse($this->since));
        $this->read = $read === null ? [] : [...$read['figures'], 'of' => self::days($period), 'at' => $read['readAt']->toIso8601String()];
    }

    private function goal(): ?Funnel
    {
        return Funnel::query()->where('is_goal', true)->find($this->goal);
    }

    /** What the goal counts of the device chosen; none when it is of another one alone, or can no longer be read. */
    private function counts(Funnel $goal): ?FunnelDefinition
    {
        try {
            return $goal->counts()->among(new FunnelAudience(device: TrafficDevice::tryFrom($this->device)));
        } catch (InvalidFunnelException) {
            return null;
        }
    }

    /**
     * Each cell of the column, by its row: a source, the others, all.
     *
     * @return array<string, array{reached: string, share: string}>
     */
    private function cells(): array
    {
        $cell = function (?array $kept): array {
            if ($kept === null) {
                return ['reached' => FunnelReport::NONE, 'share' => ''];
            }

            /** @var Kept $kept */
            $figures = FunnelFigures::fromArray($kept);

            return ['reached' => number_format($figures->converted()), 'share' => FunnelReport::share($figures, $figures->conversion((int) config('analytics.row_min_denominator')))];
        };
        $cells = ['rest' => $cell($this->read['rest'] ?? null), 'all' => $cell($this->read['all'] ?? null)];

        foreach ($this->sources as $source) {
            $cells['of '.$source] = $cell($this->read['sources']['of '.$source] ?? null);
        }

        return $cells;
    }

    /** The page's days, read for today; what was read of other ones is let go. */
    private function readPeriod(): AnalyticsPeriod
    {
        $period = GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);

        if ($this->read !== [] && $this->read['of'] !== self::days($period)) {
            $this->read = [];
        }

        return $period;
    }

    private static function days(AnalyticsPeriod $period): string
    {
        return $period->fromDay.' '.$period->toDay;
    }
}
