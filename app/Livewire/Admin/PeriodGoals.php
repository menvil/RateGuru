<?php

namespace App\Livewire\Admin;

use App\Enums\ComparisonEvidence;
use App\Enums\FunnelStepType;
use App\Enums\GameAudience;
use App\Enums\PeriodMetric;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\Experiments\ExperimentsView;
use App\Filament\Pages\Experiments\PeriodGoalReadings;
use App\Filament\Pages\ExperimentsPage;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Models\GameTrafficPeriod;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Games\ComparisonPeriodsQuery;
use App\Queries\Games\GameMetricsQuery;
use App\Queries\Traffic\CampaignGoalsQuery;
use App\Support\Analytics\ComparedVersion;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Analytics\PeriodVersionFunnel;
use App\Support\Traffic\Reports\TwoProportionTest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * A traffic period's versions compared by any goal of Analytics → Funnels, on
 * its page in Growth → Experiments: how many of the visitors each was given
 * reached it from their start of the game (PeriodGoalQuery), the share they
 * are, how far that is from the reference's and how sure the difference is —
 * by the rule the page's other figures follow (PeriodComparison). The goal
 * need not be the flow's, and a period already over is asked just as well, as
 * long as what would be counted is still kept.
 *
 * Counting takes a while on a busy site, so nothing is counted until a goal
 * is chosen, and the table is drawn before its figures (count()). Which goal
 * it is, the page keeps in its address, told by an event it draws nothing
 * for.
 */
final class PeriodGoals extends Component
{
    #[Locked]
    public int $periodId = 0;

    /** The goal's ID; none until one is chosen. */
    public string $goal = '';

    /** @var array<int, int>|null how many reached it, by version */
    #[Locked]
    public ?array $reached = null;

    #[Locked]
    public string $readAt = '';

    #[Locked]
    public bool $failed = false;

    public function boot(): void
    {
        abort_unless(self::isOffered(), 403);
    }

    /** Whether the viewer may compare by a goal: one who may manage games and open Analytics, while funnels are on. */
    public static function isOffered(): bool
    {
        return ExperimentsPage::canAccess() && GrowthAnalyticsPage::canAccess() && (bool) config('analytics.funnels.enabled');
    }

    public function updatedGoal(CampaignGoalsQuery $goals): void
    {
        $this->goal = ctype_digit($this->goal) && strlen($this->goal) <= 18 && $goals->find((int) $this->goal) !== null ? $this->goal : '';
        $this->forget();
        $this->dispatch('compare-by-goal', goal: $this->goal);
    }

    /** Counts the goal chosen, unless it is kept. */
    public function count(): void
    {
        $this->read(true);
    }

    /** Counts it anew. */
    public function refreshFigures(): void
    {
        $this->forget();
        $this->read(true, CarbonImmutable::now('UTC'));
    }

    public function render(CampaignGoalsQuery $goals, ComparisonPeriodsQuery $periods, GameMetricsQuery $metrics, AnalyticsRollupGate $gate): View
    {
        $goal = $this->chosen($goals);
        $period = $periods->find($this->periodId);
        abort_if($period === null, 404);
        [$counts, $why] = $goal === null ? [null, null] : self::counts($goal, $period);

        if ($counts !== null && $this->reached === null && ! $this->failed) {
            $this->read(false);
        }

        return view('livewire.admin.period-goals', [
            'options' => [['value' => '', 'label' => 'None', 'trigger' => 'Choose one'], ...array_map(fn (array $choice): array => ['value' => (string) $choice['id'], 'label' => $choice['name']], $goals->choices($goal === null ? [] : [$goal->id]))],
            'name' => $goal?->name,
            'href' => $goal === null ? null : GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'funnel' => $goal->id]),
            'why' => $why,
            'state' => match (true) {
                $counts === null => 'none',
                $this->reached !== null => 'read',
                $this->failed => 'failed',
                ! $gate->readsMoments() => 'waiting',
                default => 'reading',
            },
            'about' => $counts === null ? null : self::about($counts, $period),
            'late' => $counts === null ? [] : FunnelWords::recordedLate($counts, rescue(fn (): array => app(FunnelQuery::class)->recordedSince($counts), []), $period->started_at->utc()->toDateString()),
            'rows' => $this->reached === null ? [] : $this->rows($period, $metrics),
            'versions' => $period->versions->count(),
            'at' => $this->readAt === '' ? null : CarbonImmutable::parse($this->readAt)->utc()->format('H:i'),
        ]);
    }

    private function read(bool $count, ?CarbonImmutable $since = null): void
    {
        $goal = $this->chosen(app(CampaignGoalsQuery::class));
        $period = app(ComparisonPeriodsQuery::class)->find($this->periodId);
        [$counts] = $goal === null || $period === null ? [null] : self::counts($goal, $period);

        if ($counts === null || $period === null) {
            return;
        }

        try {
            $read = app(PeriodGoalReadings::class)->reached($period, $counts, $count, $since);
        } catch (Throwable $failure) {
            report($failure);
            $this->failed = true;

            return;
        }

        if ($read !== null) {
            [$this->reached, $this->readAt] = [$read['versions'], $read['at']];
        }
    }

    private function forget(): void
    {
        [$this->reached, $this->readAt, $this->failed] = [null, '', false];
    }

    private function chosen(CampaignGoalsQuery $goals): ?Funnel
    {
        return $this->goal === '' ? null : $goals->find((int) $this->goal);
    }

    /** @return array{0: FunnelDefinition|null, 1: string|null} what the goal counts from a start of the period's game, or why it can't */
    private static function counts(Funnel $goal, GameTrafficPeriod $period): array
    {
        try {
            $counts = $goal->counts()->fromGame($period->game_id);
        } catch (InvalidFunnelException $invalid) {
            return [null, $invalid->getMessage()];
        }

        $why = self::unread($counts, $period);

        return $why === null ? [$counts, null] : [null, $why];
    }

    /**
     * Why what the goal counts can't be told of the period: nobody it was
     * given to can do it, it ran for longer than is read at a time, or some
     * of what would be counted is deleted by now — which the versions don't
     * lose alike, as a guest's vote goes sooner than a member's.
     */
    private static function unread(FunnelDefinition $counts, GameTrafficPeriod $period): ?string
    {
        $now = CarbonImmutable::now('UTC');
        $began = $period->started_at->utc();
        $most = (int) config('analytics.max_range_days');
        $ran = (int) $began->startOfDay()->diffInDays(($period->ended_at ?? $now)->utc()->startOfDay(), true) + 1;
        $onPosts = array_find($counts->steps, FunnelQuery::isKeptWithPosts(...));
        $isGone = fn (int $days): bool => $began->lessThan($now->subDays($days));
        [$posts, $plays] = [(int) config('traffic.retention_days.visit_details'), min((int) config('games.retention_days.events'), (int) config('traffic.retention_days.visits'))];

        return match (true) {
            $period->audience === GameAudience::Authenticated && array_any($counts->steps, fn (FunnelStep $step): bool => $step->type === FunnelStepType::SignedUp) => 'It has a sign-up in it, and logged-in players have an account already.',
            $ran > $most => 'This period '.($period->ended_at === null ? 'has been running' : 'ran').' for '.$ran.' days, and a goal is counted over '.$most.' at most.',
            $onPosts !== null && $isGone($posts) => '“'.$onPosts->type->label().'” is kept for '.$posts.' days, and this period began before that.',
            $isGone($plays) => 'The plays of a game are kept for '.$plays.' days, and this period began before that.',
            default => null,
        };
    }

    /**
     * What is counted, in words: the steps, how long they have, who enters
     * where that isn't everyone, and that some may still get there.
     */
    private static function about(FunnelDefinition $counts, GameTrafficPeriod $period): string
    {
        $words = new FunnelWords(app(FunnelNamesQuery::class)->of([$counts]));
        $days = $counts->window->days();
        $steps = implode(' → ', array_map(fn (FunnelStep $step): string => $words->line($step), array_slice($counts->steps, 1)));

        return implode(' ', array_filter([
            'From the start of the game: '.$steps.', '.lcfirst($counts->window->label()).'.',
            $counts->audience->isEveryone() ? null : 'Of the visitors, only these can reach it: '.$words->who($counts->audience).'.',
            $days !== null && ($period->ended_at ?? CarbonImmutable::now())->greaterThan(CarbonImmutable::now()->subDays($days)) ? 'Whoever started in the last '.$days.' '.str('day')->plural($days).' may still reach it.' : null,
        ]));
    }

    /** @return list<array{label: string, reference: bool, visitors: string, reached: string, rate: string, change: string|null, tone: string|null, evidence: string|null, note: string|null}> */
    private function rows(GameTrafficPeriod $period, GameMetricsQuery $metrics): array
    {
        $given = $metrics->periodFunnel([$period->id], ExperimentsView::maturedBefore())[$period->id] ?? [];
        $funnels = $period->versions->mapWithKeys(fn ($version): array => [(int) $version->id => new PeriodVersionFunnel(assigned: ($given[(int) $version->id] ?? null)->assigned ?? 0, goal: $this->reached[(int) $version->id] ?? 0)])->all();
        $comparison = ExperimentsView::comparison($period, $period->audience, $funnels);
        $reference = $comparison->reference();

        return array_map(function (ComparedVersion $version) use ($comparison, $reference): array {
            $funnel = $comparison->funnel($version);
            $rate = $comparison->rate($version, PeriodMetric::Goal);
            $delta = $comparison->delta($version, PeriodMetric::Goal);
            $points = $delta === null ? null : round($delta, 1);
            $evidence = $comparison->evidence($version, PeriodMetric::Goal);

            return [
                'label' => $version->label(),
                'reference' => $comparison->compares() && $reference?->id === $version->id,
                'visitors' => number_format($funnel->assigned),
                'reached' => number_format($funnel->goal),
                'rate' => $rate === null ? '—' : number_format($rate, 1).'%',
                'change' => $points === null ? null : ($points < 0 ? '−' : '+').number_format(abs($points), 1).' pp',
                'tone' => $evidence !== ComparisonEvidence::Strong || $points === null ? null : ($points < 0 ? 'bad' : 'good'),
                'evidence' => $evidence?->label(),
                'note' => $evidence === ComparisonEvidence::TooEarly ? 'Fewer than '.TwoProportionTest::MIN_ACCOUNTS.' reached it in one of the two' : null,
            ];
        }, $comparison->versions);
    }
}
