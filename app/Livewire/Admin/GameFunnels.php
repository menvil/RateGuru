<?php

namespace App\Livewire\Admin;

use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelNamesQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelWords;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The funnels and goals of Analytics → Funnels a game's analytics lists: of
 * those administrators saved and didn't archive, every one with a step in a
 * game — narrowed to this one first, then in any — with its steps, how many
 * entered in the period and how many got to the end. Nothing is changed here:
 * each opens on its own screen, and a new one with this game in the editor.
 *
 * The figures come after the list (ReadsFunnelFigures).
 */
final class GameFunnels extends Component
{
    use ReadsFunnelFigures;

    /** How many are listed before Show more. */
    public const int PAGE = 10;

    #[Locked]
    public int $gameId = 0;

    #[Locked]
    public int $shown = self::PAGE;

    /** @var list<Funnel>|null */
    private ?array $funnels = null;

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess() && config('analytics.funnels.enabled'), 403);
    }

    public function showMore(): void
    {
        $this->shown += self::PAGE;
    }

    public function render(): View
    {
        $period = $this->readPeriod();
        $reads = app(AnalyticsRollupGate::class)->readsMoments();

        if ($reads) {
            $this->gather($period);
        }

        $listed = $this->listed();
        $words = new FunnelWords(app(FunnelNamesQuery::class)->of(array_filter(array_map($this->counts(...), $listed), fn (mixed $counts): bool => $counts instanceof FunnelDefinition)));
        $days = array_filter($period->isCustom() ? ['from' => $period->fromDay, 'to' => $period->toDay] : ['period' => $period->preset]);

        return view('livewire.admin.game-funnels', [
            'rows' => array_map(fn (Funnel $funnel): array => $this->row($funnel, $words, $period, $reads, $days), $listed),
            'more' => count($this->withGames()) - count($listed),
            'range' => $period->range(),
            'reads' => $reads,
            'waiting' => $reads ? count($this->unread($period)) : 0,
            'readAt' => $this->readAt(),
            'newUrl' => GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'build' => 'game-'.$this->gameId, ...$days]),
        ]);
    }

    /** @return list<Funnel> */
    private function listed(): array
    {
        return array_slice($this->withGames(), 0, $this->shown);
    }

    private function comparesBefore(): bool
    {
        return false;
    }

    /** @return list<Funnel> those with a step of this game, then those with one of any, each the latest first */
    private function withGames(): array
    {
        if ($this->funnels === null) {
            $of = [[], []];

            foreach (Funnel::query()->offered()->whereNull('built_in')->orderByDesc('id')->get() as $funnel) {
                $counts = $this->counts($funnel);
                $games = $counts instanceof FunnelDefinition ? array_map(fn (FunnelStep $step): ?int => $step->numberOf('game'), array_filter($counts->steps, fn (FunnelStep $step): bool => $step->type->isGames())) : [];

                if (in_array($this->gameId, $games, true)) {
                    $of[0][] = $funnel;
                } elseif (in_array(null, $games, true)) {
                    $of[1][] = $funnel;
                }
            }

            $this->funnels = array_merge(...$of);
        }

        return $this->funnels;
    }

    /**
     * @param  array<string, string>  $days
     * @return array<string, mixed>
     */
    private function row(Funnel $funnel, FunnelWords $words, AnalyticsPeriod $period, bool $reads, array $days): array
    {
        /** @var FunnelDefinition $counts nothing else is listed (withGames()) */
        $counts = $this->counts($funnel);

        return [
            'id' => $funnel->id,
            'name' => $funnel->name,
            'goal' => $funnel->is_goal,
            'steps' => array_map(fn (FunnelStep $step): array => [...$words->step($step), 'line' => $words->line($step)], $counts->steps),
            'own' => array_any($counts->steps, fn (FunnelStep $step): bool => $step->type->isGames() && $step->numberOf('game') === $this->gameId),
            'figures' => $reads ? $this->cells($funnel, $period) : ['state' => 'none'],
            'href' => GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'funnel' => $funnel->id, ...$days]),
        ];
    }
}
