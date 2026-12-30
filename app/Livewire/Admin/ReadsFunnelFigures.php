<?php

namespace App\Livewire\Admin;

use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelReport;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * The figures of several funnels listed together (FunnelList, GameFunnels):
 * how many entered each in the page's period and got to its end, beside the
 * change against the period before where it is shown.
 *
 * Counting one funnel takes seconds on a busy site, so a list is drawn at
 * once and its figures come after: those kept (FunnelReadings) with it, the
 * rest a few at a time, each request asking for the next (readNext()), the
 * period's own before those they are compared with. Refresh counts them all
 * again, and goes on where a request that failed left off. A funnel changed
 * is counted anew by itself, its version being part of what its figures are
 * held under. The period stays as it was given: the page draws another list
 * for other days.
 *
 * @phpstan-type Reading array{people: non-empty-list<int>, settled: non-empty-list<int>, open: int, seconds: list<int|null>, waiting: list<int>, at: string}
 */
trait ReadsFunnelFigures
{
    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    /** @var array<string, array{now?: Reading|false, before?: Reading|false}> the figures read so far, by funnel and version; false for those that couldn't be read */
    #[Locked]
    public array $figures = [];

    /** The days the figures are of. */
    #[Locked]
    public string $days = '';

    /** The moment Refresh was last pressed at: figures kept from before it don't count. */
    #[Locked]
    public string $since = '';

    /** How many times figures were asked for: another each time, so the next request follows every answer. */
    #[Locked]
    public int $asked = 0;

    /** @var array<int, FunnelDefinition|InvalidFunnelException> */
    private array $counts = [];

    /** @return list<Funnel> those on screen, in their order */
    abstract private function listed(): array;

    /** Whether the period before is read too. */
    abstract private function comparesBefore(): bool;

    /** The next of the figures not read yet, and those after it while they come quickly. */
    public function readNext(): void
    {
        $this->asked++;
        $period = $this->readPeriod();

        if (! app(AnalyticsRollupGate::class)->readsMoments()) {
            return;
        }

        $readings = app(FunnelReadings::class);
        $began = microtime(true);

        foreach ($this->unread($period) as [$key, $when, $funnel]) {
            try {
                $read = $readings->read($funnel, $period, $when === 'before', $this->refreshedAt());
            } catch (Throwable $failed) {
                // One funnel that can't be counted leaves the others theirs.
                report($failed);
                $read = null;
            }

            $this->figures[$key][$when] = $read === null ? false : self::held($read);

            // Shown before the next is asked for, once it took this long, in seconds.
            if (microtime(true) - $began >= 0.7) {
                return;
            }
        }
    }

    public function refreshFigures(): void
    {
        $this->asked++;
        $this->since = CarbonImmutable::now('UTC')->toIso8601String();
        $this->figures = [];
    }

    /** What a funnel counts, or why it can no longer be read. */
    private function counts(Funnel $funnel): FunnelDefinition|InvalidFunnelException
    {
        try {
            return $this->counts[$funnel->id] ??= $funnel->counts();
        } catch (InvalidFunnelException $invalid) {
            return $this->counts[$funnel->id] = $invalid;
        }
    }

    /**
     * What is listed and not read yet: every funnel's figures of the period,
     * then of the period before.
     *
     * @return list<array{0: string, 1: 'now'|'before', 2: FunnelDefinition}>
     */
    private function unread(AnalyticsPeriod $period): array
    {
        $unread = [];

        foreach (! $this->comparesBefore() || $period->previous() === null ? ['now'] : ['now', 'before'] as $when) {
            foreach ($this->listed() as $funnel) {
                $counts = $this->counts($funnel);

                if ($counts instanceof FunnelDefinition && ! isset($this->figures[self::key($funnel)][$when])) {
                    $unread[] = [self::key($funnel), $when, $counts];
                }
            }
        }

        return $unread;
    }

    /** Fills in at once what is kept already of the figures not read yet. */
    private function gather(AnalyticsPeriod $period): void
    {
        $readings = app(FunnelReadings::class);

        foreach ($this->unread($period) as [$key, $when, $funnel]) {
            $kept = $readings->find($funnel, $period, $when === 'before', $this->refreshedAt());

            if ($kept !== null) {
                $this->figures[$key][$when] = self::held($kept);
            }
        }
    }

    /** The page's period, read for today; figures of other days are let go. */
    private function readPeriod(): AnalyticsPeriod
    {
        $period = GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);
        $days = implode(' ', [$period->fromDay, $period->toDay, $period->previous()?->fromDay, $period->previous()?->toDay]);

        if ($this->days !== $days) {
            [$this->days, $this->figures] = [$days, []];
        }

        return $period;
    }

    /**
     * A funnel's cells: how many entered and got to the end, the share of
     * those whose time is over, and its change in percentage points.
     *
     * @return array<string, mixed>
     */
    private function cells(Funnel $funnel, AnalyticsPeriod $period): array
    {
        $now = $this->figures[self::key($funnel)]['now'] ?? null;
        // Null while it is read, false when it couldn't be.
        $before = $this->figures[self::key($funnel)]['before'] ?? null;

        if (! is_array($now)) {
            return ['state' => $now === null ? 'reading' : 'failed'];
        }

        $fewest = (int) config('analytics.row_min_denominator');
        $figures = FunnelFigures::fromArray($now);
        $earlier = is_array($before) ? FunnelFigures::fromArray($before)->conversion($fewest) : null;

        return [
            'state' => 'read',
            'entered' => number_format($figures->people[0]),
            'converted' => number_format($figures->converted()),
            'share' => FunnelReport::share($figures, $figures->conversion($fewest)),
            // Read after the period's own; of a period with none before it, or one that couldn't be read, nothing to compare with.
            'change' => $period->previous() !== null && $before === null ? null : FunnelReport::points($figures->conversion($fewest), $earlier),
        ];
    }

    /**
     * The moment the oldest of the figures on screen were read at: those of a
     * funnel no longer listed are kept, and on screen no more.
     */
    private function readAt(): ?string
    {
        $at = [];

        foreach ($this->listed() as $funnel) {
            foreach ($this->figures[self::key($funnel)] ?? [] as $read) {
                if (is_array($read)) {
                    $at[] = $read['at'];
                }
            }
        }

        return $at === [] ? null : CarbonImmutable::parse(min($at))->utc()->format('H:i');
    }

    private function refreshedAt(): ?CarbonImmutable
    {
        return $this->since === '' ? null : CarbonImmutable::parse($this->since);
    }

    /**
     * @param  array{figures: FunnelFigures, readAt: CarbonImmutable}  $read
     * @return Reading
     */
    private static function held(array $read): array
    {
        return [...$read['figures']->toArray(), 'at' => $read['readAt']->toIso8601String()];
    }

    private static function key(Funnel $funnel): string
    {
        return $funnel->id.'.'.$funnel->lock_version;
    }
}
