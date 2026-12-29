<?php

namespace App\Livewire\Admin;

use App\Filament\Pages\Analytics\FunnelReadings;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * What a funnel being built counts in the page's period, under its editor
 * (FunnelEditor): how many entered and got to the end, and to each step. Read
 * once it is on screen, in a request of its own, so an answer that takes
 * seconds never holds up the editor; a funnel changed is another one of
 * these, drawn in its place. The figures are kept as the list's are
 * (FunnelReadings), so the funnel saved is on the list with them.
 */
final class FunnelPreview extends Component
{
    /** @var array<string, mixed> what is counted, as FunnelDefinition::toArray() gives it */
    #[Locked]
    public array $counts = [];

    #[Locked]
    public bool $goal = false;

    #[Locked]
    public string $period = AnalyticsPeriod::DEFAULT;

    #[Locked]
    public string $from = '';

    #[Locked]
    public string $to = '';

    public function boot(): void
    {
        abort_unless(GrowthAnalyticsPage::canAccess(), 403);
    }

    public function placeholder(): View
    {
        return view('livewire.admin.funnel-preview', ['text' => 'Counting…', 'steps' => [], 'waiting' => true]);
    }

    public function render(): View
    {
        $period = GrowthAnalyticsPage::readPeriod($this->period, $this->from, $this->to);

        try {
            $read = app(FunnelReadings::class)->read(FunnelDefinition::fromArray($this->counts), $period);
        } catch (Throwable $failed) {
            // Too slow to be counted, say: it is built and saved all the same.
            report($failed);

            return self::said('It couldn’t be counted. It can be saved all the same.');
        }

        if ($read === null) {
            return self::said('It can’t be counted for now: the steps of the visits are being brought up to date. It can be saved all the same.');
        }

        $figures = $read['figures'];
        $share = $figures->conversion((int) config('analytics.row_min_denominator'));
        $done = $this->goal ? 'reached the goal' : 'got to the end';

        return view('livewire.admin.funnel-preview', [
            'text' => $period->label().': '.match (true) {
                $figures->people[0] === 0 => 'nobody entered.',
                $figures->isTooEarly() => number_format($figures->people[0]).' entered, '.number_format($figures->converted()).' '.$done.' so far. Too early for a share: everyone still has time.',
                default => number_format($figures->people[0]).' entered, '.number_format($figures->converted()).' '.$done.($share === null ? '' : ' ('.number_format(100 * $share, 1).'%)').($figures->open > 0 ? '; '.number_format($figures->open).' still '.($figures->open === 1 ? 'has' : 'have').' time' : '').'.',
            },
            'steps' => $figures->people[0] === 0 ? [] : array_map(number_format(...), $figures->people),
            'waiting' => false,
        ]);
    }

    /** Words alone, in place of figures. */
    private static function said(string $text): View
    {
        return view('livewire.admin.funnel-preview', ['text' => $text, 'steps' => [], 'waiting' => false]);
    }
}
