<?php

namespace App\Livewire\Admin;

use App\Enums\TrafficDevice;
use App\Enums\TrafficSourceType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\TrafficSources\CampaignGoalReadings;
use App\Filament\Pages\TrafficSourcesPage;
use App\Models\Funnel;
use App\Models\TrafficCampaign;
use App\Models\TrafficSource;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\AnalyticsVisitsQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Traffic\CampaignGoalsQuery;
use App\Queries\Traffic\CampaignsInStageQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelReport;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Reports\TrafficReportFilter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * Traffic sources → Campaigns, Campaigns by goal: how many of the people each
 * campaign, banner or link brought in the period reached a goal, the share
 * they are of those who entered it, and what one of them cost; of one goal or
 * of two side by side, each a goal chosen for all or every campaign's own.
 *
 * People, counted by the click they entered on, each once (FunnelQuery),
 * while the tab's other tables count visits. Counting takes seconds on a busy
 * site, so the table is drawn at once and its figures come after: those kept
 * (CampaignGoalReadings) with it, the rest one read after another, each
 * request asking for the next (readNext()). Refresh reads them all again. The
 * page draws another table for other days, filters or goals, so nothing chosen
 * there waits for a count or is put back by one; a campaign changed in its
 * panel is drawn anew here (campaigns-changed).
 *
 * @phpstan-import-type Clicks from CampaignGoalReadings
 * @phpstan-import-type Reached from CampaignGoalReadings
 *
 * @phpstan-type Row array{key: string, campaign: int|null, name: string, sub: string, goal: Funnel, own: bool}
 */
final class CampaignGoals extends Component
{
    /** Each campaign judged by its own goal, rather than all by one. */
    public const string OWN = 'own';

    #[Locked]
    public string $period = '';

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    /** @var array<string, int|string|null> the page's filters, as TrafficReportFilter has them */
    #[Locked]
    public array $where = [];

    /** One of CampaignsInStageQuery::STAGES. */
    #[Locked]
    public string $stage = 'all';

    /** A goal's ID, or OWN. */
    #[Locked]
    public string $goal = self::OWN;

    /** Another beside it, or none. */
    #[Locked]
    public string $with = '';

    /** @var array<string, array{rows: array<string, mixed>, at: string}|false> what was read so far, by what it is (wanted()); false for what couldn't be read */
    #[Locked]
    public array $read = [];

    /** The days what was read is of. */
    #[Locked]
    public string $of = '';

    /** The moment Refresh was last pressed at: figures kept from before it don't count. */
    #[Locked]
    public string $since = '';

    /** How many times figures were asked for: another each time, so the next request follows every answer. */
    #[Locked]
    public int $asked = 0;

    /** @var list<Row>|null */
    private ?array $rows = null;

    /** @var array<int, FunnelDefinition|null> what each goal counts among those the page is narrowed to; none it can't let in, or that can't be read */
    private array $counts = [];

    private ?CampaignGoalsQuery $goals = null;

    public function boot(): void
    {
        abort_unless(TrafficSourcesPage::canAccess(), 403);
    }

    /** The next of what is shown and not read yet. */
    public function readNext(): void
    {
        $this->asked++;
        $period = $this->readPeriod();
        $what = $this->unread($period)[0] ?? null;

        if ($what === null) {
            return;
        }

        try {
            $this->read[$what] = $this->reading($what, $period, count: true) ?? false;
        } catch (Throwable $failed) {
            // A goal that can't be counted leaves the others theirs.
            report($failed);
            $this->read[$what] = false;
        }
    }

    public function refreshFigures(): void
    {
        $this->asked++;
        $this->since = CarbonImmutable::now('UTC')->toIso8601String();
        $this->read = [];
    }

    /** Other campaigns may be listed now, or judged by another goal: what is kept of them is taken anew. */
    #[On('campaigns-changed')]
    public function campaignsChanged(): void
    {
        [$this->read, $this->rows, $this->goals, $this->counts] = [[], null, null, []];
    }

    public function render(): View
    {
        $period = $this->readPeriod();
        $this->gather($period);
        $clicks = $this->clicks();
        $shown = $this->shown();
        $tooLong = self::isTooLong($period);

        return view('livewire.admin.campaign-goals', [
            'columns' => array_map(fn (?Funnel $goal): array => ['name' => $goal?->name, 'about' => $goal === null ? null : $this->notes($goal, $period)], $this->columns()),
            'rows' => array_map(fn (array $row): array => $this->drawn($row, $clicks[$row['key']] ?? null, $period), $shown),
            'quiet' => $clicks === null ? 0 : count($this->rows()) - count($shown),
            'none' => $this->rows() === [] || ($clicks !== null && $shown === []),
            'failed' => ($this->read['clicks'] ?? null) === false,
            'tooLong' => $tooLong ? (int) config('analytics.max_range_days') : null,
            'counts' => app(AnalyticsRollupGate::class)->readsMoments(),
            'waiting' => count($this->unread($period)),
            'readAt' => $this->readAt(),
            'stage' => $this->stage,
        ]);
    }

    /** The goals as they are now, each looked up once a request. */
    private function goals(): CampaignGoalsQuery
    {
        return $this->goals ??= app(CampaignGoalsQuery::class);
    }

    /** Whether the days are more than a goal is counted over at a time. */
    private static function isTooLong(AnalyticsPeriod $period): bool
    {
        return $period->days() > (int) config('analytics.max_range_days');
    }

    /**
     * The goals the columns are of; null for every campaign's own.
     *
     * @return non-empty-list<Funnel|null>
     */
    private function columns(): array
    {
        $columns = [$this->goal === self::OWN ? null : $this->goals()->find((int) $this->goal)];

        if ($this->with !== '') {
            $columns[] = $this->with === self::OWN ? null : $this->goals()->find((int) $this->with);
        }

        return $columns;
    }

    /**
     * The campaigns the tab lists, those of the page's filters alone, and
     * under every stage the banners and links bought with none.
     *
     * @return list<Row>
     */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $sourceId = isset($this->where['source_id']) ? (int) $this->where['source_id'] : null;
        $channel = $this->where['channel'] ?? null;

        // Unpaid traffic has no campaign here.
        if (array_key_exists('source_id', $this->where) && $sourceId === null) {
            return $this->rows = [];
        }

        $everyones = $this->goals()->everyones();
        $rows = $channel === 'placement' ? [] : app(CampaignsInStageQuery::class)->newest($sourceId, $this->stage)
            ->load(['source:id,name', 'goal'])
            ->when(isset($this->where['campaign_id']), fn ($campaigns) => $campaigns->where('id', (int) $this->where['campaign_id']))
            ->map(fn (TrafficCampaign $campaign): array => [
                'key' => CampaignGoalReadings::row($campaign->source_id, $campaign->id),
                'campaign' => $campaign->id,
                'name' => $campaign->label(),
                'sub' => implode(' · ', array_unique([$campaign->source->name, $campaign->external_id])),
                'goal' => $campaign->goal ?? $everyones,
                'own' => $campaign->goal !== null,
            ])->values()->all();

        if ($channel !== 'network' && $this->stage === 'all' && ! isset($this->where['campaign_id'])) {
            foreach (TrafficSource::query()->where('type', TrafficSourceType::Placement)->when($sourceId !== null, fn ($sources) => $sources->whereKey($sourceId))->orderBy('name')->get(['id', 'name', 'place_site']) as $source) {
                $rows[] = ['key' => CampaignGoalReadings::row($source->id, null), 'campaign' => null, 'name' => $source->name, 'sub' => implode(' · ', array_filter(['Banner or link', $source->place_site])), 'goal' => $everyones, 'own' => false];
            }
        }

        return $this->rows = $rows;
    }

    /**
     * Those with a visit or a price in these days, most spent on first; all
     * of them until that is known.
     *
     * @return list<Row>
     */
    private function shown(): array
    {
        $clicks = $this->clicks();

        if ($clicks === null) {
            return ($this->read['clicks'] ?? null) === false ? $this->rows() : [];
        }

        $shown = array_values(array_filter($this->rows(), fn (array $row): bool => ($clicks[$row['key']]['visits'] ?? 0) > 0 || ! TrafficMoney::of($clicks[$row['key']]['spend'] ?? null)->isZero()));
        usort($shown, fn (array $one, array $other): int => TrafficMoney::of($clicks[$other['key']]['spend'])->compareTo(TrafficMoney::of($clicks[$one['key']]['spend']))
            ?: $clicks[$other['key']]['visits'] <=> $clicks[$one['key']]['visits']);

        return $shown;
    }

    /** @return array<string, Clicks>|null the visits and the spend of each row, once they are read */
    private function clicks(): ?array
    {
        /** @var array{rows: array<string, Clicks>, at: string}|false|null $read */
        $read = $this->read['clicks'] ?? null;

        return is_array($read) ? $read['rows'] : null;
    }

    /**
     * What a goal counts among the people of the page's filters; null when
     * it lets none of them in, or can no longer be read.
     */
    private function counted(Funnel $goal): ?FunnelDefinition
    {
        if (! array_key_exists($goal->id, $this->counts)) {
            $game = isset($this->where['game_id']) ? (int) $this->where['game_id'] : null;

            try {
                $this->counts[$goal->id] = $goal->counts()->among(new FunnelAudience(
                    traffic: FunnelAudience::PAID,
                    source: isset($this->where['source_id']) ? 'paid:'.(int) $this->where['source_id'] : null,
                    campaign: isset($this->where['campaign_id']) ? CampaignKey::paid((int) $this->where['campaign_id']) : null,
                    device: TrafficDevice::tryFrom((string) ($this->where['device'] ?? '')),
                    country: isset($this->where['country']) ? (string) $this->where['country'] : null,
                    landing: $game === null ? null : 'game',
                    landingId: $game,
                ));
            } catch (InvalidFunnelException) {
                $this->counts[$goal->id] = null;
            }
        }

        return $this->counts[$goal->id];
    }

    /**
     * What the table shows, in the order it is read: the visits and the
     * spend, then the goals of its columns, each campaign's own among them.
     *
     * @return array<string, Funnel|null> by its name, a goal's with the version it is counted at
     */
    private function wanted(): array
    {
        $wanted = $this->rows() === [] ? [] : ['clicks' => null];
        // Which goals the campaigns have is known with the campaigns; nothing is counted for none of them.
        $own = array_column($this->shown(), 'goal');

        foreach ($own === [] ? [] : $this->columns() as $goal) {
            foreach ($goal === null ? $own : [$goal] as $one) {
                $wanted[self::name($one)] = $one;
            }
        }

        return $wanted;
    }

    private static function name(Funnel $goal): string
    {
        return 'goal '.$goal->id.'.'.$goal->lock_version;
    }

    /** @return list<string> */
    private function unread(AnalyticsPeriod $period): array
    {
        $goals = ! self::isTooLong($period) && app(AnalyticsRollupGate::class)->readsMoments();
        $unread = [];

        foreach ($this->wanted() as $what => $goal) {
            if (! isset($this->read[$what]) && ($goal === null || ($goals && $this->counted($goal) !== null))) {
                $unread[] = $what;
            }
        }

        return $unread;
    }

    /** Fills in at once what is kept already: which goals there are to look for is known with the campaigns' visits. */
    private function gather(AnalyticsPeriod $period): void
    {
        do {
            $kept = array_filter(array_map(fn (string $what): ?array => $this->reading($what, $period, count: false), array_combine($unread = $this->unread($period), $unread)));
            $this->read = [...$this->read, ...$kept];
        } while (isset($kept['clicks']));
    }

    /**
     * One of what is wanted, as it is kept — or read now.
     *
     * @return array{rows: array<string, mixed>, at: string}|null
     */
    private function reading(string $what, AnalyticsPeriod $period, bool $count): ?array
    {
        $readings = app(CampaignGoalReadings::class);
        $since = $this->since === '' ? null : CarbonImmutable::parse($this->since);
        $goal = $this->wanted()[$what] ?? null;

        if ($goal === null) {
            $read = $readings->clicks(new TrafficReportFilter($period->fromDay, $period->toDay, $this->where), $count, $since);
        } else {
            $counts = $this->counted($goal);
            $read = $counts === null ? null : $readings->goal($counts, $period, $count, $since);
        }

        // Of the campaigns listed alone: what is read is of every one there is, and comes and goes with each request.
        return $read === null ? null : [...$read, 'rows' => array_intersect_key($read['rows'], array_column($this->rows(), 'key', 'key'))];
    }

    /**
     * A row as it is drawn.
     *
     * @param  Row  $row
     * @param  Clicks|null  $clicks
     * @return array<string, mixed>
     */
    private function drawn(array $row, ?array $clicks, AnalyticsPeriod $period): array
    {
        $spend = $clicks['spend'] ?? null;

        return [
            ...$row,
            'goal' => ['name' => $row['goal']->name, 'archived' => $row['goal']->isArchived(), 'href' => $this->href($row['goal'])],
            'visits' => $clicks === null ? FunnelReport::NONE : number_format($clicks['visits']),
            'spend' => $spend === null ? FunnelReport::NONE : TrafficMoney::format($spend),
            'cells' => array_map(fn (?Funnel $goal): array => $this->cell($goal ?? $row['goal'], $row['key'], $spend, $period), $this->columns()),
        ];
    }

    /**
     * How many of a row's people reached a goal, the share they are of those
     * who entered it, and what one cost: of all that was spent on the row.
     *
     * @return array{state: 'read'|'reading'|'failed'|'none', reached?: string, waiting?: string|null, share?: string, cost?: string}
     */
    private function cell(Funnel $goal, string $key, ?string $spend, AnalyticsPeriod $period): array
    {
        if ($this->counted($goal) === null || self::isTooLong($period)) {
            return ['state' => 'none'];
        }

        $read = $this->read[self::name($goal)] ?? null;

        if (! is_array($read)) {
            return ['state' => match (true) {
                $read === false => 'failed',
                ! app(AnalyticsRollupGate::class)->readsMoments() => 'none',
                default => 'reading',
            }];
        }

        /** @var Reached $reached nobody of a row none of its people entered by */
        $reached = $read['rows'][$key] ?? ['entered' => 0, 'reached' => 0, 'enteredOver' => 0, 'reachedOver' => 0, 'open' => 0];
        $figures = new FunnelFigures([$reached['entered'], $reached['reached']], [$reached['enteredOver'], $reached['reachedOver']], $reached['open']);

        return [
            'state' => 'read',
            'reached' => number_format($reached['reached']),
            'waiting' => FunnelReport::waiting($figures->open),
            'share' => FunnelReport::share($figures, $figures->conversion((int) config('analytics.row_min_denominator'))),
            'cost' => $spend === null || TrafficMoney::of($spend)->isZero() ? FunnelReport::NONE : FunnelReport::costOfOne($spend, $reached['reached']),
        ];
    }

    /**
     * What has to be known of a goal chosen for all to read its column
     * rightly.
     *
     * @return list<string>
     */
    private function notes(Funnel $goal, AnalyticsPeriod $period): array
    {
        try {
            $goal->counts();
        } catch (InvalidFunnelException $invalid) {
            return ['It can no longer be counted: '.$invalid->getMessage()];
        }

        $counts = $this->counted($goal);

        if ($counts === null) {
            return ['It is narrowed to people the filters above leave out, so nobody here can reach it.'];
        }

        $notes = [];

        foreach (rescue(fn (): array => app(FunnelQuery::class)->recordedSince($counts), []) as $step => $day) {
            if ($step > 0 && ($day === null || $day > $period->fromDay)) {
                $label = $counts->steps[$step]->type->label();
                $notes[] = $day === null
                    ? '“'.$label.'” was never recorded yet, so nobody can have reached it.'
                    : '“'.$label.'” was first recorded on '.CarbonImmutable::parse($day, 'UTC')->format('j M Y').': of those who came sooner some may have done it unrecorded.';
            }
        }

        return $notes;
    }

    /** The goal's own screen, over the same days. */
    private function href(Funnel $goal): string
    {
        return GrowthAnalyticsPage::getUrl(array_filter(['tab' => 'funnels', 'funnel' => (string) $goal->id, 'period' => $this->period, 'from' => $this->from, 'to' => $this->to], fn (string $value): bool => $value !== ''));
    }

    /** The page's days, read for today; what was read of other ones is let go. */
    private function readPeriod(): AnalyticsPeriod
    {
        $kept = (int) config('traffic.retention_days.visits');
        $period = AnalyticsPeriod::read($this->period, $this->from, $this->to, CarbonImmutable::now('UTC'), $kept, $kept, fn (): ?string => app(AnalyticsVisitsQuery::class)->firstDay());

        if ($this->of !== $period->fromDay.' '.$period->toDay) {
            [$this->of, $this->read] = [$period->fromDay.' '.$period->toDay, []];
        }

        return $period;
    }

    /** The moment the oldest of what is on screen was read at. */
    private function readAt(): ?string
    {
        $at = array_column(array_filter(array_intersect_key($this->read, $this->wanted()), is_array(...)), 'at');

        return $at === [] ? null : CarbonImmutable::parse(min($at))->utc()->format('H:i');
    }
}
