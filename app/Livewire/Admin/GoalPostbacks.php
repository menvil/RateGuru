<?php

namespace App\Livewire\Admin;

use App\Enums\GoalPostbackOutcome;
use App\Enums\TrafficSourceStatus;
use App\Enums\TrafficSourceType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\TrafficSourcesPage;
use App\Models\Funnel;
use App\Models\TrafficConversion;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficSetting;
use App\Models\TrafficSource;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Traffic\GoalPostbacksQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Analytics\JourneyTimeline;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * One funnel of Analytics → Funnels that is a goal: which ad networks are
 * told of it, for which of their campaigns and when; how many of their clicks
 * got there in the page's period, and what became of the postback of each;
 * and the latest of them. A postback is added, and changed, in its network's
 * editor in Traffic sources, for those who may open it.
 *
 * Read from what was recorded as each was told (docs/architecture/traffic.md,
 * "Postbacks of a goal"), so it costs no counting: the screen draws it anew
 * for other days and as its figures are refreshed.
 *
 * @phpstan-import-type Outcome from GoalPostbacksQuery
 */
final class GoalPostbacks extends Component
{
    private const int LATEST = 10;

    #[Locked]
    public int $goalId = 0;

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess() && config('analytics.funnels.enabled'), 403);
    }

    /** A postback is switched off with the goal's archiving, on this very screen. */
    #[On('funnels-changed')]
    public function funnelsChanged(): void {}

    public function render(): View
    {
        $goal = Funnel::query()->where('is_goal', true)->find($this->goalId);

        if ($goal === null) {
            return view('livewire.admin.goal-postbacks', ['shown' => false]);
        }

        $period = GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);
        $query = app(GoalPostbacksQuery::class);
        $rules = $query->rules($goal->id)->all();
        $outcomes = $query->outcomes($goal->id, $period->start(), $period->end());
        $latest = $query->latest($goal->id, self::LATEST);
        $manages = TrafficSourcesPage::canAccess();

        return view('livewire.admin.goal-postbacks', [
            'shown' => true,
            'rows' => $this->rows($goal, $rules, $outcomes, $manages),
            'during' => FunnelScreen::during($period),
            'why' => self::why($outcomes),
            'latest' => $latest->map(self::click(...))->all(),
            'off' => ! TrafficSetting::current()->postbacks_enabled,
            'networks' => $manages && ! $goal->isArchived() ? $this->networks($goal, $rules) : null,
        ]);
    }

    /**
     * A row for each postback, those that send first of a network's, and one
     * for each network with clicks told of by one since removed or changed.
     *
     * @param  list<TrafficPostbackRule>  $rules
     * @param  list<Outcome>  $outcomes
     * @return list<array{key: string, campaign: string, network: string, on: bool|null, when: string|null, code: string|null, takes: string|null, href: string|null, reached: int, sent: int, waiting: int, late: int, notSent: int}>
     */
    private function rows(Funnel $goal, array $rules, array $outcomes, bool $manages): array
    {
        // Of two that a click could be of, one on, and then one for its campaign alone, is what it was told by.
        usort($rules, fn (TrafficPostbackRule $one, TrafficPostbackRule $other): int => [$one->source_id, ! $one->enabled, $one->campaign_id === null, $one->id] <=> [$other->source_id, ! $other->enabled, $other->campaign_id === null, $other->id]);
        $counted = [];

        foreach ($outcomes as $outcome) {
            $rule = array_find($rules, fn (TrafficPostbackRule $rule): bool => $rule->source_id === $outcome['source'] && $rule->isFor($outcome['campaign']));
            $key = $rule === null ? 'was-'.$outcome['source'] : (string) $rule->id;
            $of = GoalPostbackOutcome::of($outcome['skip'], $outcome['status']);
            $counted[$key][$of->value] = ($counted[$key][$of->value] ?? 0) + $outcome['clicks'];
        }

        $figures = fn (string $key): array => [
            'key' => $key,
            'reached' => array_sum($counted[$key] ?? []),
            'sent' => $counted[$key][GoalPostbackOutcome::Sent->value] ?? 0,
            'waiting' => $counted[$key][GoalPostbackOutcome::Waiting->value] ?? 0,
            'late' => $counted[$key][GoalPostbackOutcome::Late->value] ?? 0,
            'notSent' => $counted[$key][GoalPostbackOutcome::NotSent->value] ?? 0,
        ];
        $rows = array_map(fn (TrafficPostbackRule $rule): array => [
            ...$figures((string) $rule->id),
            'campaign' => $rule->campaign?->label() ?? 'Every campaign',
            'network' => (string) $rule->source?->name,
            'on' => $rule->enabled,
            'when' => $this->when($goal, $rule),
            'code' => $rule->goal_code,
            'takes' => self::takes($rule->source),
            'href' => $manages ? self::editor($rule->source_id, $goal->id, $rule->campaign_id) : null,
        ], $rules);
        $gone = array_values(array_filter(array_map(strval(...), array_keys($counted)), fn (string $key): bool => str_starts_with($key, 'was-')));
        $names = $gone === [] ? [] : TrafficSource::query()->whereKey(array_map(fn (string $key): int => (int) substr($key, 4), $gone))->pluck('name', 'id')->all();

        foreach ($gone as $key) {
            $rows[] = [...$figures($key), 'campaign' => 'No longer told', 'network' => (string) ($names[(int) substr($key, 4)] ?? ''), 'on' => null, 'when' => null, 'code' => null, 'takes' => null, 'href' => null];
        }

        return $rows;
    }

    /** At which of the goal's steps the network is told. */
    private function when(Funnel $goal, TrafficPostbackRule $rule): string
    {
        if ($rule->goal_step === null) {
            return 'Once it is reached';
        }

        try {
            $counts = $goal->counts();
            $step = $counts->steps[$rule->goal_step - 1] ?? null;
        } catch (InvalidFunnelException) {
            $step = null;
        }

        return 'At step '.$rule->goal_step.($step === null ? '' : ' · '.(new FunnelWords(app(FunnelNamesQuery::class)->of([$counts])))->line($step));
    }

    /** How long after a click its network can be told of it. */
    private static function takes(?TrafficSource $source): ?string
    {
        if ($source === null) {
            return null;
        }

        $hours = min($source->attribution_days * 24, $source->click_id_ttl_hours ?? PHP_INT_MAX);

        return $hours > 72 && $hours % 24 === 0 ? ($hours / 24).' days' : $hours.' h';
    }

    /**
     * Why those not sent weren't, most of them first.
     *
     * @param  list<Outcome>  $outcomes
     * @return array<string, int>
     */
    private static function why(array $outcomes): array
    {
        $why = [];

        foreach ($outcomes as $outcome) {
            $reason = GoalPostbackOutcome::why($outcome['skip'], $outcome['status']);

            if ($reason !== null) {
                $why[$reason] = ($why[$reason] ?? 0) + $outcome['clicks'];
            }
        }

        arsort($why);

        return $why;
    }

    /** @return array{id: int, who: string|null, href: string|null, at: string, took: string|null, from: string, outcome: GoalPostbackOutcome, why: string|null} */
    private static function click(TrafficConversion $conversion): array
    {
        $visit = $conversion->visit;
        $status = $conversion->postbacks->first()?->status;
        $hash = (string) $visit?->visitor_hash;

        return [
            'id' => $conversion->id,
            'who' => $hash === '' ? null : JourneyTimeline::visitorId($hash),
            'href' => $hash === '' ? null : GrowthAnalyticsPage::getUrl(['tab' => 'journeys', 'who' => JourneyTimeline::visitorId($hash, JourneyTimeline::LONG_DIGITS)]),
            'at' => $conversion->occurred_at->utc()->format('j M, H:i'),
            'took' => $visit === null ? null : FunnelWords::duration(max(0, (int) $visit->arrived_at->diffInSeconds($conversion->occurred_at))),
            'from' => implode(' · ', array_filter([$conversion->source?->name, $visit?->campaign?->label()])),
            'outcome' => GoalPostbackOutcome::of($conversion->postback_skip, $status),
            'why' => GoalPostbackOutcome::why($conversion->postback_skip, $status),
        ];
    }

    /**
     * The networks one can be added for, and what each is told already.
     *
     * @param  list<TrafficPostbackRule>  $rules
     * @return list<array{name: string, hint: string|null, href: string}>
     */
    private function networks(Funnel $goal, array $rules): array
    {
        return array_values(TrafficSource::query()->where('type', TrafficSourceType::Network)->where('status', '!=', TrafficSourceStatus::Ended)->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(function (TrafficSource $source) use ($goal, $rules): array {
                $has = array_filter($rules, fn (TrafficPostbackRule $rule): bool => $rule->source_id === $source->id);

                return [
                    'name' => $source->name,
                    'hint' => match (true) {
                        $has === [] => null,
                        array_any($has, fn (TrafficPostbackRule $rule): bool => $rule->campaign_id === null) => 'It has one for every campaign',
                        default => 'It has one for '.count($has).' '.str('campaign')->plural(count($has)),
                    },
                    'href' => self::editor($source->id, $goal->id, null),
                ];
            })->all());
    }

    /** A network's postbacks in Traffic sources, with one of the goal begun for these clicks unless they have theirs. */
    private static function editor(int $sourceId, int $goalId, ?int $campaignId): string
    {
        return TrafficSourcesPage::getUrl(['tab' => 'sources', 'edit' => $sourceId, 'tell' => $goalId.($campaignId === null ? '' : '-'.$campaignId)]);
    }
}
