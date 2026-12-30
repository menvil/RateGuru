<?php

namespace App\Livewire\Admin;

use App\Enums\BuiltInGoal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelTemplate;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Queries\Traffic\GoalUsesQuery;
use App\Queries\Traffic\PricedGoalsQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelWords;
use App\Support\Traffic\Money\TrafficMoney;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The list of Analytics → Funnels: the funnels administrators saved, the
 * latest first, then the site's own goals and what was archived, each folded
 * until asked for — with the steps, who enters, and how many entered and got
 * to the end in the page's period, beside the change against the one before.
 *
 * The figures come after the list (ReadsFunnelFigures). The period and what
 * is listed stay as they were given: the page draws another list for others,
 * as one following them would be put back by the answer to a count it asked
 * for before.
 *
 * A funnel is archived, taken out of the archive and deleted here, at the
 * version its row was drawn at; built, edited and copied in the page's editor
 * (FunnelEditor). Every request asks again that the viewer may open Analytics.
 */
final class FunnelList extends Component
{
    use ChangesFunnels;
    use ReadsFunnelFigures;

    /** How many funnels of their own are listed before Show more. */
    public const int PAGE = 25;

    /** `goals` for the goals alone. */
    #[Locked]
    public string $only = '';

    public bool $builtIn = false;

    public bool $archived = false;

    #[Locked]
    public int $shown = self::PAGE;

    /** @var Collection<int, Funnel>|null */
    private ?Collection $funnels = null;

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess(), 403);
    }

    public function toggleBuiltIn(): void
    {
        $this->builtIn = ! $this->builtIn;
    }

    public function toggleArchived(): void
    {
        $this->archived = ! $this->archived;
    }

    public function showMore(): void
    {
        $this->shown += self::PAGE;
    }

    #[On('funnels-changed')]
    public function funnelsChanged(): void
    {
        $this->funnels = null;
    }

    public function render(): View
    {
        $period = $this->readPeriod();
        $reads = app(AnalyticsRollupGate::class)->readsMoments();
        $groups = $this->groups();

        if ($reads) {
            $this->gather($period);
        }

        $listed = $this->listed();
        $words = new FunnelWords(app(FunnelNamesQuery::class)->of(array_filter(array_map(fn (Funnel $funnel): FunnelDefinition|InvalidFunnelException => $this->counts($funnel), $listed), fn (FunnelDefinition|InvalidFunnelException $counts): bool => $counts instanceof FunnelDefinition)));
        $goalUses = app(GoalUsesQuery::class);
        $ids = array_map(fn (Funnel $funnel): int => $funnel->id, $listed);
        $uses = $goalUses->campaigns($ids);
        $networks = $goalUses->networks($ids);
        $flows = $goalUses->flows($ids);
        $kept = $goalUses->prices();
        $prices = app(PricedGoalsQuery::class)->prices();
        $row = fn (Funnel $funnel): array => $this->row($funnel, $words, $period, $reads, $uses[$funnel->id] ?? [], $networks[$funnel->id] ?? [], $flows[$funnel->id] ?? [], $prices[$funnel->id] ?? null, isset($kept[$funnel->id]));
        $goalsOnly = $this->only === 'goals';
        $site = array_values(array_filter($groups['builtIn'], fn (Funnel $goal): bool => ! $goal->built_in?->isOfGame()));
        $game = array_values(array_filter($groups['builtIn'], fn (Funnel $goal): bool => (bool) $goal->built_in?->isOfGame()));

        return view('livewire.admin.funnel-list', [
            'goalsOnly' => $goalsOnly,
            'own' => array_map($row, $groups['own']),
            'more' => $groups['more'],
            'builtInCount' => count(BuiltInGoal::cases()),
            'builtInOpen' => $goalsOnly || $this->builtIn,
            'builtInGroups' => $groups['builtIn'] === [] ? [] : [
                ['title' => 'For the whole site · '.count($site), 'text' => 'They start at any arrival or at a sign-up.', 'rows' => array_map($row, $site)],
                ['title' => 'In a game · '.count($game), 'text' => 'They start when a game starts, whichever it is.', 'rows' => array_map($row, $game)],
            ],
            'archivedCount' => $groups['archivedCount'],
            'archivedRows' => array_map($row, $groups['archived']),
            'templates' => FunnelTemplate::cases(),
            'reads' => $reads,
            // One more request for as long as something is left to read.
            'waiting' => $reads ? count($this->unread($period)) : 0,
            'readAt' => $this->readAt(),
            'compared' => $period->previous() === null ? null : $period->comparison(),
        ]);
    }

    /**
     * What to list, of goals alone when asked: a page of the administrators'
     * own, and of the site's and the archived those unfolded.
     *
     * @return array{own: list<Funnel>, more: int, builtIn: list<Funnel>, archived: list<Funnel>, archivedCount: int}
     */
    private function groups(): array
    {
        $this->funnels ??= Funnel::query()->orderByDesc('id')->get();
        $goalsOnly = $this->only === 'goals';
        $of = fn (Closure $which): array => array_values($this->funnels->filter(fn (Funnel $funnel): bool => $which($funnel) && (! $goalsOnly || $funnel->is_goal))->all());
        $own = $of(fn (Funnel $funnel): bool => $funnel->built_in === null && ! $funnel->isArchived());
        $archived = $of(fn (Funnel $funnel): bool => $funnel->built_in === null && $funnel->isArchived());
        $builtIn = $goalsOnly || $this->builtIn ? $of(fn (Funnel $funnel): bool => $funnel->built_in !== null) : [];
        $order = array_flip(array_map(fn (BuiltInGoal $goal): string => $goal->value, BuiltInGoal::cases()));
        usort($builtIn, fn (Funnel $one, Funnel $other): int => ($order[$one->built_in?->value] ?? 0) <=> ($order[$other->built_in?->value] ?? 0));

        return [
            'own' => array_slice($own, 0, $this->shown),
            'more' => max(0, count($own) - $this->shown),
            'builtIn' => $builtIn,
            'archived' => $this->archived ? $archived : [],
            'archivedCount' => count($archived),
        ];
    }

    /** @return list<Funnel> */
    private function listed(): array
    {
        $groups = $this->groups();

        return [...$groups['own'], ...$groups['builtIn'], ...$groups['archived']];
    }

    private function comparesBefore(): bool
    {
        return true;
    }

    /**
     * @param  list<string>  $campaigns  those judged by it
     * @param  list<string>  $networks  those with a postback of it
     * @param  list<string>  $flows  those of games that have it
     * @param  string|null  $price  what reaching it is worth, of a goal that has a price
     * @param  bool  $priced  whether that price was given it, so it can be taken off
     * @return array<string, mixed>
     */
    private function row(Funnel $funnel, FunnelWords $words, AnalyticsPeriod $period, bool $reads, array $campaigns, array $networks, array $flows, ?string $price, bool $priced): array
    {
        $counts = $this->counts($funnel);
        $row = [
            'id' => $funnel->id,
            'version' => $funnel->lock_version,
            'name' => $funnel->name,
            'goal' => $funnel->is_goal,
            'builtIn' => $funnel->built_in !== null,
            'archived' => $funnel->isArchived(),
            'told' => $networks !== [],
            'meta' => ($funnel->built_in !== null ? 'Counts when '.$funnel->built_in->reached() : 'Saved '.$funnel->updated_at->format('d M Y'))
                .($campaigns === [] ? '' : ' · Goal of '.count($campaigns).' '.Str::plural('campaign', count($campaigns)))
                .($flows === [] ? '' : ' · Goal of '.count($flows).' '.Str::plural('flow', count($flows)).' of a game')
                .($networks === [] ? '' : ' · '.Str::plural('Postback', count($networks)).' to '.implode(', ', $networks))
                .($price === null ? '' : ' · Worth '.TrafficMoney::exact($price)),
            'keptFor' => GoalUsesQuery::keeps($campaigns, $networks, $flows, $priced, $funnel->isArchived()),
        ];

        if ($counts instanceof InvalidFunnelException) {
            return [...$row, 'broken' => 'It can no longer be counted: '.$counts->getMessage(), 'steps' => [], 'order' => '—', 'window' => '—', 'who' => '—', 'figures' => ['state' => 'none']];
        }

        return [
            ...$row,
            'broken' => null,
            'steps' => array_map(fn ($step): array => [...$words->step($step), 'line' => $words->line($step)], $counts->steps),
            'order' => $counts->order === FunnelOrder::InOrder ? 'In order' : 'Any order',
            'window' => $counts->window->short(),
            'who' => $words->who($counts->audience),
            'figures' => $reads ? $this->cells($funnel, $period) : ['state' => 'none'],
        ];
    }
}
