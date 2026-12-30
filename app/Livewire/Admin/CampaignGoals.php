<?php

namespace App\Livewire\Admin;

use App\Enums\BuiltInGoal;
use App\Enums\TrafficDevice;
use App\Enums\TrafficEvent;
use App\Enums\TrafficSourceStatus;
use App\Enums\TrafficSourceType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\TrafficSources\CampaignGoalReadings;
use App\Filament\Pages\TrafficSourcesPage;
use App\Models\Funnel;
use App\Models\TrafficCampaign;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSetting;
use App\Models\TrafficSource;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\AnalyticsVisitsQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Traffic\CampaignGoalsQuery;
use App\Queries\Traffic\CampaignsInStageQuery;
use App\Queries\Traffic\GoalPostbacksQuery;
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
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * Traffic sources → Campaigns, Campaigns by goal: how many of the people each
 * campaign, banner or link brought in the period reached a goal, the share
 * they are of those who entered it, and what one of them cost, and whether
 * its network is told of its own; of one goal or
 * of two side by side, each a goal chosen for all or every campaign's own.
 *
 * People, counted by the click they entered on, each once (FunnelQuery),
 * while the tab's other tables count visits. Counting takes seconds on a busy
 * site, so the table is drawn at once and its figures come after: the visits
 * and the spend, as they are now, then the goals — those kept
 * (CampaignGoalReadings) at once, the rest one read after another, each
 * request asking for the next (readNext()). Refresh reads them all again. The
 * page draws another table for other days, filters or goals, so nothing chosen
 * there waits for a count or is put back by one; a campaign changed in its
 * panel is drawn anew here (campaigns-changed).
 *
 * @phpstan-import-type Clicks from CampaignGoalReadings
 * @phpstan-import-type Reached from CampaignGoalReadings
 *
 * @phpstan-type Row array{key: string, source: int, campaign: int|null, name: string, sub: string, goal: Funnel, own: bool}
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

    /** @var non-empty-list<Funnel|false|null>|null */
    private ?array $columns = null;

    private ?CampaignGoalsQuery $goals = null;

    /** @var Collection<int, TrafficPostbackRule>|null the postbacks that are on */
    private ?Collection $on = null;

    /** Whether any postback is sent at all, once asked. */
    private ?bool $sends = null;

    public function boot(): void
    {
        abort_unless(TrafficSourcesPage::canAccess() && config('analytics.funnels.enabled'), 403);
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
        [$this->read, $this->rows, $this->columns, $this->goals, $this->counts] = [[], null, null, null, []];
    }

    /** A network's postbacks were saved in its editor: its campaigns are told, or not told, of other goals now. */
    #[On('postbacks-changed')]
    public function postbacksChanged(): void {}

    public function render(): View
    {
        $period = $this->readPeriod();
        $this->gather($period);
        $clicks = $this->clicks();
        $shown = $this->shown();
        $tooLong = self::isTooLong($period);

        return view('livewire.admin.campaign-goals', [
            'columns' => array_map(fn (Funnel|false|null $goal): array => match ($goal) {
                null => ['title' => 'Its own goal', 'head' => 'Reached its goal'],
                false => ['title' => 'A goal no longer offered', 'head' => 'Reached a goal no longer offered'],
                default => ['title' => $goal->name, 'head' => 'Reached “'.$goal->name.'”'],
            }, $this->columns()),
            'notes' => $this->notes($shown, $period),
            'rows' => array_map(fn (array $row): array => $this->drawn($row, $clicks[$row['key']] ?? null, $period), $shown),
            'quiet' => $clicks === null ? 0 : count($this->rows()) - count($shown),
            'narrowed' => $this->stage !== 'all' || $this->where !== [],
            'none' => $this->rows() === [] || ($clicks !== null && $shown === []),
            'failed' => ($this->read['clicks'] ?? null) === false,
            'tooLong' => $tooLong ? (int) config('analytics.max_range_days') : null,
            // Those counted before the moments stopped being read stay, with their time.
            'counts' => app(AnalyticsRollupGate::class)->readsMoments() || array_diff_key(array_filter($this->wanted()), $this->read) === [],
            'waiting' => count($this->unread($period)),
            'readAt' => $this->readAt(),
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
     * The goals the columns are of: null for every campaign's own, false for
     * one that was deleted or made a plain funnel since it was chosen.
     *
     * @return non-empty-list<Funnel|false|null>
     */
    private function columns(): array
    {
        $of = fn (string $goal): Funnel|false|null => $goal === self::OWN ? null : $this->goals()->find((int) $goal) ?? false;

        return $this->columns ??= [$of($this->goal), ...($this->with === '' ? [] : [$of($this->with)])];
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
        $campaignId = isset($this->where['campaign_id']) ? (int) $this->where['campaign_id'] : null;
        $rows = $channel === 'placement' ? [] : app(CampaignsInStageQuery::class)->newest($sourceId, $this->stage, $campaignId)
            ->load(['source:id,name', 'goal'])
            ->map(fn (TrafficCampaign $campaign): array => [
                'key' => CampaignGoalReadings::row($campaign->source_id, $campaign->id),
                'source' => $campaign->source_id,
                'campaign' => $campaign->id,
                'name' => $campaign->listedAs(),
                'sub' => implode(' · ', array_unique([$campaign->source->name, $campaign->external_id])),
                'goal' => $campaign->goal ?? $everyones,
                'own' => $campaign->goal !== null,
            ])->values()->all();

        if ($channel !== 'network' && $this->stage === 'all' && $campaignId === null) {
            foreach (TrafficSource::query()->where('type', TrafficSourceType::Placement)->when($sourceId !== null, fn ($sources) => $sources->whereKey($sourceId))->orderBy('name')->get(['id', 'name', 'place_site']) as $source) {
                $rows[] = ['key' => CampaignGoalReadings::row($source->id, null), 'source' => $source->id, 'campaign' => null, 'name' => $source->name, 'sub' => implode(' · ', array_filter(['Banner or link', $source->place_site])), 'goal' => $everyones, 'own' => false];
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
                    traffic: TrafficSourceType::tryFrom((string) ($this->where['channel'] ?? ''))->value ?? FunnelAudience::PAID,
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
            foreach (match ($goal) {
                null => $own,
                false => [],
                default => [$goal],
            } as $one) {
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

    /** Fills in at once the goals that are kept already. */
    private function gather(AnalyticsPeriod $period): void
    {
        $unread = $this->unread($period);
        $this->read = [...$this->read, ...array_filter(array_map(fn (string $what): ?array => $this->reading($what, $period, count: false), array_combine($unread, $unread)))];
    }

    /**
     * One of what is wanted, as it is kept — or read now. The visits and the
     * spend are never kept: beside the page's other tables they say the same.
     *
     * @return array{rows: array<string, mixed>, at: string}|null
     */
    private function reading(string $what, AnalyticsPeriod $period, bool $count): ?array
    {
        $readings = app(CampaignGoalReadings::class);
        $goal = $this->wanted()[$what] ?? null;
        $rows = $this->rows();

        if ($goal === null) {
            $read = $count ? $readings->clicks(new TrafficReportFilter($period->fromDay, $period->toDay, $this->where)) : null;
        } else {
            $counts = $this->counted($goal);
            $read = $counts === null ? null : $readings->goal($counts, $period, $count, $this->since === '' ? null : CarbonImmutable::parse($this->since));
            $forAll = array_filter($this->columns(), fn (Funnel|false|null $column): bool => $column instanceof Funnel && $column->id === $goal->id) !== [];
            $rows = $forAll ? $rows : array_filter($rows, fn (array $row): bool => $row['goal']->id === $goal->id);
        }

        // Of the campaigns listed alone, and a goal only some of them have of those: what is read is of every one there is, and comes and goes with each request.
        return $read === null ? null : [...$read, 'rows' => array_intersect_key($read['rows'], array_column($rows, 'key', 'key'))];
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
            'goal' => ['id' => $row['goal']->id, 'name' => $row['goal']->name, 'archived' => $row['goal']->isArchived(), 'href' => $this->href($row['goal'])],
            'told' => $row['campaign'] === null ? null : $this->told($row['source'], $row['campaign'], $row['goal']),
            'visits' => $clicks === null ? FunnelReport::NONE : number_format($clicks['visits']),
            'spend' => $spend === null ? FunnelReport::NONE : TrafficMoney::format($spend),
            'cells' => array_map(fn (Funnel|false|null $goal): array => $goal === false ? ['state' => 'none'] : $this->cell($goal ?? $row['goal'], $row['key'], $spend, $period), $this->columns()),
        ];
    }

    /**
     * Whether a campaign's network is told of the goal it is judged by: of
     * the goal itself, of the site's own milestone where that is the same, or
     * only of whatever goal each game has; and why nothing is sent for now,
     * where nothing is.
     *
     * @return array{of: 'goal'|'game'|'nothing', but: string|null}
     */
    private function told(int $sourceId, int $campaignId, Funnel $goal): array
    {
        $on = ($this->on ??= app(GoalPostbacksQuery::class)->on())->where('source_id', $sourceId);
        $of = match (true) {
            $on->contains(fn (TrafficPostbackRule $rule): bool => $rule->event === TrafficEvent::FunnelGoal ? $rule->goal_id === $goal->id && $rule->isFor($campaignId) : $rule->event === TrafficEvent::Account && $goal->built_in === BuiltInGoal::Account) => 'goal',
            $on->contains(fn (TrafficPostbackRule $rule): bool => $rule->event === TrafficEvent::Goal) => 'game',
            default => 'nothing',
        };
        $status = $on->first()?->source?->status;

        return ['of' => $of, 'but' => match (true) {
            $of === 'nothing' => null,
            ! ($this->sends ??= TrafficSetting::current()->postbacks_enabled) => 'All postbacks are off',
            $status !== TrafficSourceStatus::Active => 'The source is '.lcfirst((string) $status?->label()),
            default => null,
        }];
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
     * What has to be known of the goals shown to read their figures rightly,
     * the same of several said once.
     *
     * @param  list<Row>  $shown
     * @return list<array{of: string, note: string}>
     */
    private function notes(array $shown, AnalyticsPeriod $period): array
    {
        $goals = $notes = [];

        foreach ($this->columns() as $goal) {
            foreach (match ($goal) {
                null => array_column($shown, 'goal'),
                false => [],
                default => [$goal],
            } as $one) {
                $goals[$one->id] = $one;
            }
        }

        $funnels = app(FunnelQuery::class);

        foreach ($goals as $goal) {
            foreach ($this->notesOf($goal, $period, $funnels) as $note) {
                $notes[$note][] = $goal->name;
            }
        }

        if (in_array(false, $this->columns(), true)) {
            $notes['It was deleted or is no goal any more. Choose another above.'][] = 'The goal chosen';
        }

        return array_map(fn (string $note, array $of): array => ['of' => implode(', ', $of), 'note' => $note], array_keys($notes), $notes);
    }

    /** @return list<string> */
    private function notesOf(Funnel $goal, AnalyticsPeriod $period, FunnelQuery $funnels): array
    {
        try {
            $goal->counts();
        } catch (InvalidFunnelException $invalid) {
            return ['Can no longer be counted: '.$invalid->getMessage()];
        }

        $counts = $this->counted($goal);

        if ($counts === null) {
            return ['Narrowed to people who don’t come by a paid click, or whom the filters above leave out, so nobody here can reach it.'];
        }

        $notes = [];

        foreach (rescue(fn (): array => $funnels->recordedSince($counts), []) as $step => $day) {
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
