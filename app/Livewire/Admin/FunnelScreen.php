<?php

namespace App\Livewire\Admin;

use App\Enums\AnalyticsDimension;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\Analytics\AnalyticsReadCache;
use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\Analytics\UnfoldedGame;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelGamesQuery;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Traffic\GoalUsesQuery;
use App\Queries\Traffic\PricedGoalsQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelReport;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Analytics\Funnels\PlaysInside;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * One funnel of Analytics → Funnels: how many entered in the page's period
 * and got to each step, who may still, how long each took and where most are
 * lost — beside the period before when asked —; the game a step starts,
 * unfolded round by round when asked; who entered, split by what
 * the visit they entered on was; what a person at each step cost, of a funnel
 * everyone enters by a paid click; and the funnel beside another, both of the
 * same traffic.
 *
 * Counting takes seconds on a busy site, so the screen is drawn at once and
 * its figures come after, those kept (FunnelReadings) with it, the rest one
 * read after another, each request asking for the next (readNext()). Refresh
 * reads them all again, and goes on where a request that failed left off. A
 * funnel changed is counted anew. What is looked at stays as it was given:
 * the page, whose address names it, draws another screen for anything else,
 * so nothing chosen there waits for a count or is put back by one.
 *
 * @phpstan-import-type Kept from FunnelFigures
 * @phpstan-import-type Split from FunnelReadings
 * @phpstan-import-type Kept from PlaysInside as Plays
 *
 * @phpstan-type Reading array{figures?: Kept, split?: Split, spend?: string|null, estimated?: string|null, plays?: Plays, at: string}
 */
final class FunnelScreen extends Component
{
    use ChangesFunnels;

    /** @var array<string, string> what who entered is split by, the first by nothing */
    public const array SPLITS = ['' => 'None', 'source' => 'Source', 'campaign' => 'Campaign', 'device' => 'Device', 'country' => 'Country', 'landing' => 'Landing page'];

    /** @var array<string, string> whose traffic both funnels compared are of, whichever their own is */
    public const array TRAFFIC = ['' => 'All', FunnelAudience::PAID => 'Paid', FunnelAudience::UNPAID => 'Unpaid'];

    #[Locked]
    public int $funnelId = 0;

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    /** One of SPLITS. */
    #[Locked]
    public string $split = '';

    /** The funnel it is compared with, by its ID, or none. */
    #[Locked]
    public string $with = '';

    /** Whether the period before is shown beside this one. */
    #[Locked]
    public bool $before = false;

    /** One of TRAFFIC. */
    #[Locked]
    public string $traffic = '';

    /** Whether two funnels compared are drawn one over the other rather than side by side. */
    #[Locked]
    public bool $over = false;

    /** The step whose game is unfolded, by its number, with a dash and a version when one was chosen; or none. */
    #[Locked]
    public string $inside = '';

    /** @var array<string, Reading|false> what was read so far, by what it is (wanted()); false for what couldn't be read */
    #[Locked]
    public array $read = [];

    /** What was read is of these days and this version of the funnel. */
    #[Locked]
    public string $of = '';

    /** The moment Refresh was last pressed at: figures kept from before it don't count. */
    #[Locked]
    public string $since = '';

    /** How many times figures were asked for: another each time, so the next request follows every answer. */
    #[Locked]
    public int $asked = 0;

    private ?Funnel $funnel = null;

    private ?Funnel $another = null;

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess(), 403);
    }

    /** Opened, its figures are read ahead for whoever opens it next. */
    public function mount(): void
    {
        app(AnalyticsReadCache::class)->openedFunnel($this->funnelId);
    }

    /** The next of what is shown and not read yet, on its own: none that takes long keeps back what is counted already. */
    public function readNext(): void
    {
        $this->asked++;
        $period = $this->readPeriod();

        if ($this->funnel() === null || ! app(AnalyticsRollupGate::class)->readsMoments()) {
            return;
        }

        $what = $this->unread($period)[0] ?? null;

        if ($what === null) {
            return;
        }

        try {
            $this->read[$what] = $this->reading($what, $period, count: true) ?? false;
        } catch (Throwable $failed) {
            // One figure that can't be read leaves the others theirs.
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

    #[On('funnels-changed')]
    public function funnelsChanged(): void
    {
        [$this->funnel, $this->another] = [null, null];
    }

    /** Deleted from its own screen: the page goes back to the list, with Undo. */
    protected function funnelDeleted(): void
    {
        $this->dispatch('open-funnel', id: '');
    }

    public function render(): View
    {
        $funnel = $this->funnel();
        $counts = $funnel === null ? null : $this->counts($funnel);

        // Deleted, or changed to what can't be read, since the page was drawn.
        if ($funnel === null || $counts === null) {
            return view('livewire.admin.funnel-screen', ['funnel' => null]);
        }

        $period = $this->readPeriod();
        $reads = app(AnalyticsRollupGate::class)->readsMoments();

        if ($reads) {
            $this->gather($period);
        }

        $another = $this->another();
        $anotherCounts = $another === null ? null : $this->counts($another);
        $words = new FunnelWords(app(FunnelNamesQuery::class)->of(array_filter([$counts, $anotherCounts])));
        $report = new FunnelReport($counts, $words, self::fewest());
        $now = $this->figures('now');
        $compares = ! $this->compared() ? null : $period->previous();
        $since = $now === null ? [] : rescue(fn (): array => app(FunnelQuery::class)->recordedSince($counts));
        // Not known from when on each step was recorded, the period before can't be told from one it wasn't in.
        $failedBefore = $compares !== null && ($since === null || ($this->read['before'] ?? null) === false);
        $compares = $since === null ? null : $compares;
        $since ??= [];
        $blind = $compares === null ? null : self::blind($since, $compares);

        $uses = app(GoalUsesQuery::class);
        $campaigns = $uses->campaigns([$funnel->id])[$funnel->id] ?? [];
        $networks = $uses->networks([$funnel->id])[$funnel->id] ?? [];
        $flows = $uses->flows([$funnel->id])[$funnel->id] ?? [];

        return view('livewire.admin.funnel-screen', [
            'funnel' => [
                'id' => $funnel->id,
                'version' => $funnel->lock_version,
                'name' => $funnel->name,
                'goal' => $funnel->is_goal,
                'builtIn' => $funnel->built_in !== null,
                'reached' => $funnel->built_in?->reached(),
                'archived' => $funnel->isArchived(),
                'campaigns' => $campaigns === [] ? null : GoalUsesQuery::named($campaigns),
                'networks' => $networks === [] ? null : GoalUsesQuery::named($networks),
                'flows' => $flows === [] ? null : GoalUsesQuery::named($flows),
                'price' => ($price = app(PricedGoalsQuery::class)->prices()[$funnel->id] ?? null) === null ? null : TrafficMoney::exact($price),
                'keptFor' => GoalUsesQuery::keeps($campaigns, $networks, $flows, isset($uses->prices()[$funnel->id]), $funnel->isArchived()),
                'inOrder' => $counts->order === FunnelOrder::InOrder,
                'window' => $counts->window->label(),
                'who' => $words->narrowed($counts->audience) ?: ['Everyone'],
            ],
            'reads' => $reads,
            'days' => ['in' => self::during($period), 'range' => $period->range(), 'before' => $period->previous() === null ? null : $period->comparison()],
            'names' => $report->names(),
            'now' => $now,
            'failed' => ($this->read['now'] ?? null) === false,
            'failedBefore' => $failedBefore,
            'report' => $report,
            'earlier' => $compares === null ? null : $this->figures('before'),
            'blind' => $blind,
            'steps' => $now === null || $another !== null ? [] : $report->steps($now, $compares === null ? null : $this->figures('before'), $blind),
            'unfolds' => $now === null ? [] : array_values(array_filter(range(1, count($counts->steps)), fn (int $step): bool => $now->people[$step - 1] > 0 && FunnelGamesQuery::canUnfold($counts, $step))),
            'unfolded' => $this->unfolded($counts, $period),
            'notes' => $now === null ? [] : self::notes($counts, $words, $now, $since, $blind, $period, alone: $another === null),
            'changed' => $now === null || $compares === null ? FunnelReport::points(null, null) : FunnelReport::points($now->conversion(self::fewest()), $blind === null ? $this->figures('before')?->conversion(self::fewest()) : null),
            'splits' => self::SPLITS,
            'traffics' => self::TRAFFIC,
            'groups' => $this->split === '' ? null : $this->groups($report, $counts),
            'comparison' => $another === null || $anotherCounts === null ? null : $this->comparison($another, $anotherCounts, $counts, $words),
            'offered' => $this->offered(),
            'spent' => $counts->audience->isPaid() ? $this->spent($report, $counts, $words, $now) : null,
            'postbacks' => ! $funnel->is_goal || ! config('analytics.funnels.enabled') ? null : [
                'given' => ['goalId' => $funnel->id, 'period' => $this->period, 'from' => $this->from, 'to' => $this->to],
                // Drawn anew for other days, for the goal changed, and as the figures are refreshed.
                'key' => 'goal-postbacks-'.md5(implode(' ', [$funnel->id, $this->of, $this->since])),
            ],
            'waiting' => $reads ? count($this->unread($period)) : 0,
            'readAt' => $this->readAt(),
        ]);
    }

    /** The period as a sentence says it. */
    public static function during(AnalyticsPeriod $period): string
    {
        return match (true) {
            $period->isCustom() => 'in these days',
            $period->preset === ReportPeriod::ALL => 'at any time',
            preg_match('/^\d+d$/D', $period->preset) === 1 => 'in the '.lcfirst($period->label()),
            // Today, yesterday, this month and last month.
            default => lcfirst($period->label()),
        };
    }

    /**
     * What the screen shows, in the order it is read: its figures; the game
     * unfolded; those of the two funnels compared, or of the period before;
     * who entered; and
     * what they cost. Each is named with all it depends on beside the days
     * and the funnel itself.
     *
     * @return list<string>
     */
    private function wanted(): array
    {
        $another = $this->another();
        $funnel = $this->funnel();

        return array_values(array_filter([
            'now',
            $another === null && $funnel !== null && ($step = $this->unfolds($this->counts($funnel))) !== null ? 'inside '.$step : null,
            ...($another === null ? [] : ['one '.$this->traffic, 'other '.$this->traffic.' '.$another->id.'.'.$another->lock_version]),
            $this->compared() ? 'before' : null,
            $this->split === '' ? null : 'split '.$this->split,
            $another === null && $funnel !== null && $this->counts($funnel)?->audience->isPaid() ? 'spend' : null,
        ]));
    }

    /** Whether the period before is read: asked for, and only while no other funnel is compared. */
    private function compared(): bool
    {
        return $this->before && $this->another() === null;
    }

    /** @return list<string> */
    private function unread(AnalyticsPeriod $period): array
    {
        $wanted = array_filter($this->wanted(), fn (string $what): bool => ! isset($this->read[$what]) && ($what !== 'before' || $period->previous() !== null));

        return array_values($wanted);
    }

    /** Fills in at once what is kept already of what isn't read yet. */
    private function gather(AnalyticsPeriod $period): void
    {
        foreach ($this->unread($period) as $what) {
            $kept = $this->reading($what, $period, count: false);

            if ($kept !== null) {
                $this->read[$what] = $kept;
            }
        }
    }

    /**
     * One of what is wanted, as it is kept — or counted now.
     *
     * @return Reading|null
     */
    private function reading(string $what, AnalyticsPeriod $period, bool $count): ?array
    {
        $readings = app(FunnelReadings::class);
        $since = $this->since === '' ? null : CarbonImmutable::parse($this->since);
        $funnel = $this->funnel();
        $counts = $funnel === null ? null : $this->counts($funnel);
        [$kind, $of] = [...explode(' ', $what), ''];

        if ($kind === 'other') {
            $another = $this->another();
            $counts = $another === null ? null : $this->counts($another);
        }

        if ($counts === null) {
            return null;
        }

        if ($kind === 'split') {
            $by = AnalyticsDimension::from($of);
            $read = $count ? $readings->split($counts, $period, $by, $since) : $readings->findSplit($counts, $period, $by, $since);

            return $read === null ? null : ['split' => $read['split'], 'at' => $read['readAt']->toIso8601String()];
        }

        if ($kind === 'inside') {
            $read = $count ? $readings->inside($counts, $period, (int) $of, $since) : $readings->findInside($counts, $period, (int) $of, $since);

            return $read === null ? null : ['plays' => $read['plays']->toArray(), 'at' => $read['readAt']->toIso8601String()];
        }

        if ($kind === 'spend') {
            $read = $count ? $readings->spend($counts->audience, $period, $since) : $readings->findSpend($counts->audience, $period, $since);

            return $read === null ? null : ['spend' => $read['spend'], 'estimated' => $read['estimated'], 'at' => $read['readAt']->toIso8601String()];
        }

        $counts = in_array($kind, ['one', 'other'], true) ? $counts->withTraffic($of === '' ? null : $of) : $counts;
        $read = $count ? $readings->read($counts, $period, $kind === 'before', $since) : $readings->find($counts, $period, $kind === 'before', $since);

        return $read === null ? null : ['figures' => $read['figures']->toArray(), 'at' => $read['readAt']->toIso8601String()];
    }

    private function figures(string $what): ?FunnelFigures
    {
        $read = $this->read[$what] ?? null;

        return is_array($read) && isset($read['figures']) ? FunnelFigures::fromArray($read['figures']) : null;
    }

    /** The step whose game is unfolded; none that starts no game, as the funnel is now. */
    private function unfolds(?FunnelDefinition $counts): ?int
    {
        $step = (int) strtok($this->inside, '-');

        return $counts !== null && $step > 0 && FunnelGamesQuery::canUnfold($counts, $step) ? $step : null;
    }

    /**
     * The game unfolded, as it is drawn (UnfoldedGame), under which step; or
     * that it is being read, couldn't be, or is of no version still there.
     *
     * @return array<string, mixed>|null
     */
    private function unfolded(FunnelDefinition $counts, AnalyticsPeriod $period): ?array
    {
        $step = $this->unfolds($counts);

        if ($step === null) {
            return null;
        }

        $read = $this->read['inside '.$step] ?? null;

        if (! is_array($read) || ! isset($read['plays'])) {
            return ['step' => $step, 'state' => $read === false ? 'failed' : 'reading'];
        }

        $chosen = explode('-', $this->inside)[1] ?? null;
        $game = UnfoldedGame::read(PlaysInside::fromArray($read['plays']), $chosen === null ? null : (int) $chosen, $period, self::fewest());

        return ['step' => $step, 'state' => $game === null ? 'gone' : 'read', ...$game ?? []];
    }

    /**
     * Who entered, by the dimension chosen; null while it is read.
     *
     * @return array{rows: list<array<string, mixed>>, all: array<string, mixed>}|false|null
     */
    private function groups(FunnelReport $report, FunnelDefinition $counts): array|false|null
    {
        $read = $this->read['split '.$this->split] ?? null;

        if (! is_array($read) || ! isset($read['split'])) {
            return $read === false ? false : null;
        }

        $split = $read['split'];
        $values = array_values(array_filter(array_column($split['rows'], 'value'), is_string(...)));
        $called = app(FunnelNamesQuery::class)->values(AnalyticsDimension::from($this->split), $values);
        $unknown = ['label' => $this->split === 'campaign' ? 'No campaign' : 'Not recorded', 'meta' => null];
        $all = FunnelFigures::none(count($counts->steps));
        $groups = [];

        foreach ($split['rows'] as $row) {
            $figures = FunnelFigures::fromArray($row['figures']);
            $all = $all->plus($figures);
            $groups[] = [...($row['value'] === null ? $unknown : $called[$row['value']]), 'figures' => $figures];
        }

        if ($split['rest'] !== null) {
            $rest = FunnelFigures::fromArray($split['rest']);
            $all = $all->plus($rest);
            $groups[] = ['label' => 'All others', 'meta' => $split['others'] === 0 ? null : number_format($split['others']).($split['more'] ? ' or more' : ' more'), 'figures' => $rest];
        }

        return $report->split($groups, $all);
    }

    /**
     * The funnel beside the one chosen, both of the traffic chosen; the
     * figures null while they are read.
     *
     * @return array<string, mixed>
     */
    private function comparison(Funnel $another, FunnelDefinition $theirs, FunnelDefinition $ours, FunnelWords $words): array
    {
        $traffic = $this->traffic === '' ? null : $this->traffic;
        $one = new FunnelReport($ours->withTraffic($traffic), $words, self::fewest());
        $other = new FunnelReport($theirs->withTraffic($traffic), $words, self::fewest());
        $these = $this->figures('one '.$this->traffic);
        $key = 'other '.$this->traffic.' '.$another->id.'.'.$another->lock_version;
        $those = $this->figures($key);
        $side = fn (string $name, FunnelDefinition $counts, FunnelReport $report, ?FunnelFigures $figures): array => [
            'name' => $name,
            'window' => $counts->window->label(),
            'entered' => $figures === null ? null : number_format($figures->people[0]),
            'converted' => $figures === null ? null : number_format($figures->converted()),
            'waiting' => $figures === null ? null : FunnelReport::waiting($figures->open),
            'share' => $figures === null ? null : $report->conversion($figures),
            'nobody' => $figures !== null && $figures->people[0] === 0,
        ];

        return [
            'one' => $side((string) $this->funnel()?->name, $ours, $one, $these),
            'other' => $side($another->name, $theirs, $other, $those),
            'rows' => $these === null || $those === null ? null : $one->beside($these, $other, $those),
            'change' => $these === null || $those === null ? null : FunnelReport::points($these->conversion(self::fewest()), $those->conversion(self::fewest())),
            'failed' => ($this->read['one '.$this->traffic] ?? null) === false || ($this->read[$key] ?? null) === false,
        ];
    }

    /**
     * What a person at each step cost; the rows null while it is read, and
     * nothing at all where nothing was spent and nobody came.
     *
     * @return array<string, mixed>|null
     */
    private function spent(FunnelReport $report, FunnelDefinition $counts, FunnelWords $words, ?FunnelFigures $now): ?array
    {
        $read = $this->read['spend'] ?? null;
        $spend = is_array($read) ? ($read['spend'] ?? null) : null;

        if ($read === false || $now === null || $spend === null) {
            return ['rows' => null, 'failed' => $read === false || ($this->read['now'] ?? null) === false];
        }

        if ($now->people[0] === 0 && TrafficMoney::of($spend)->isZero()) {
            return null;
        }

        $estimated = TrafficMoney::of($read['estimated'] ?? null);

        return [
            'rows' => $report->cost($now, $spend),
            'failed' => false,
            // Clicks that never got to a first step further on were paid for as well.
            'past' => $counts->steps[0]->type === FunnelStepType::Landed ? null : $words->line($counts->steps[0]),
            'spend' => TrafficMoney::format($spend),
            'estimated' => $estimated->isZero() ? null : TrafficMoney::format($estimated),
            'entered' => $now->people[0] === 0 ? null : number_format($now->people[0]).($now->people[0] === 1 ? ' person' : ' people'),
            'converted' => $now->converted() === 0 ? null : number_format($now->converted()),
            'each' => FunnelReport::costOfOne($spend, $now->converted()),
        ];
    }

    /**
     * What has to be said of the figures for them to be read rightly.
     *
     * @param  list<string|null>  $since  the first day each step was recorded on
     * @param  bool  $alone  whether its own bars are on screen: beside another funnel, each says itself who still has time
     * @return list<array{tone: string, text: string}>
     */
    private static function notes(FunnelDefinition $counts, FunnelWords $words, FunnelFigures $now, array $since, ?int $blind, AnalyticsPeriod $period, bool $alone): array
    {
        $notes = [];
        $entered = 'entered '.match ($counts->window->days()) {
            null => 'in the last '.(int) config('analytics.session_minutes').' minutes',
            1 => 'in the last 24 hours',
            default => 'in the last '.$counts->window->days().' days',
        };

        if ($now->people[0] === 0) {
            return [['tone' => 'info', 'text' => 'Nobody did the first step, “'.$words->line($counts->steps[0]).'”, in these days'.($counts->audience->isEveryone() ? '' : ' among those the funnel lets in').'. Choose a longer period'.($counts->audience->isEveryone() ? '.' : ', or let more people in.')]];
        }

        if ($alone && $now->isTooEarly()) {
            $notes[] = ['tone' => 'warning', 'text' => 'Too early for shares: everyone who entered did so within the time the funnel gives, and may still go on. The bars show how far they have got so far. Choose a longer period, or give the funnel less time.'];
        } elseif ($alone && $now->open > 0) {
            $one = $now->open === 1;
            $notes[] = ['tone' => 'info', 'text' => number_format($now->open).' '.($one ? 'person' : 'people').' '.$entered.' and '.($one ? 'has' : 'have').' time left: the hatched part of each bar, not counted as lost. Shares are of the '.number_format($now->settled[0]).' whose time is over.'];
        }

        foreach ($since as $step => $day) {
            // Of a step recorded from later on than the one before anybody can do it: those who entered sooner never had the chance.
            if ($step > 0 && ($day === null || $day > max($period->fromDay, $since[0] ?? $period->fromDay))) {
                $notes[] = ['tone' => 'warning', 'text' => $day === null
                    ? '“'.$words->line($counts->steps[$step]).'”: nothing like it was recorded yet, so nobody can have got there.'
                    : '“'.$counts->steps[$step]->type->label().'” was first recorded on '.self::day($day).'. If it could be done before then, those who entered sooner may have done it unrecorded, and from there on the funnel reads low.'];
            }
        }

        if ($blind !== null) {
            $notes[] = ['tone' => 'info', 'text' => 'Nothing to compare from “'.$words->line($counts->steps[$blind]).'” on: nothing like it was recorded '.($since[$blind] === null ? 'yet' : 'before '.self::day($since[$blind])).', so '.$period->comparison().' can’t be counted in full.'];
        }

        return $notes;
    }

    private static function day(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->format('j M Y');
    }

    /**
     * The first step nothing was recorded of yet as the period before began:
     * what was counted of it since is less than there was. Null when each
     * was.
     *
     * @param  list<string|null>  $since
     */
    private static function blind(array $since, AnalyticsPeriod $before): ?int
    {
        foreach ($since as $step => $day) {
            if ($day === null || $day > $before->fromDay) {
                return $step;
            }
        }

        return null;
    }

    /** @return array{own: list<array<string, mixed>>, goals: list<array<string, mixed>>, builtIn: list<array<string, mixed>>} what it can be compared with */
    private function offered(): array
    {
        $offered = ['own' => [], 'goals' => [], 'builtIn' => []];

        foreach (Funnel::query()->offered()->whereKeyNot($this->funnelId)->orderBy('name')->get() as $funnel) {
            $counts = $this->counts($funnel);

            if ($counts !== null) {
                $offered[match (true) {
                    $funnel->built_in !== null => 'builtIn',
                    $funnel->is_goal => 'goals',
                    default => 'own',
                }][] = ['id' => $funnel->id, 'name' => $funnel->name, 'steps' => implode(' → ', array_map(fn ($step): string => $step->type->label(), $counts->steps))];
            }
        }

        return $offered;
    }

    private function funnel(): ?Funnel
    {
        return $this->funnel ??= Funnel::query()->find($this->funnelId);
    }

    /** The funnel it is compared with; none once it is deleted, or changed to what can't be read. */
    private function another(): ?Funnel
    {
        $another = $this->with === '' ? null : $this->another ??= Funnel::query()->whereKeyNot($this->funnelId)->find((int) $this->with);

        return $another !== null && $this->counts($another) !== null ? $another : null;
    }

    private function counts(Funnel $funnel): ?FunnelDefinition
    {
        try {
            return $funnel->counts();
        } catch (InvalidFunnelException) {
            return null;
        }
    }

    /** The page's period, read for today; what was read of other days, or of the funnel before it was changed, is let go. */
    private function readPeriod(): AnalyticsPeriod
    {
        $period = GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);
        $of = $period->fromDay.' '.$period->toDay.' '.(int) $this->funnel()?->lock_version;

        if ($this->of !== $of) {
            [$this->of, $this->read] = [$of, []];
        }

        return $period;
    }

    /** The moment the oldest of what is on screen was read at. */
    private function readAt(): ?string
    {
        $at = array_column(array_filter(array_intersect_key($this->read, array_flip($this->wanted())), is_array(...)), 'at');

        return $at === [] ? null : CarbonImmutable::parse(min($at))->utc()->format('H:i');
    }

    private static function fewest(): int
    {
        return (int) config('analytics.row_min_denominator');
    }
}
