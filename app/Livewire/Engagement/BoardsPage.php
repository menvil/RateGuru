<?php

namespace App\Livewire\Engagement;

use App\Models\EngagementBoard;
use App\Models\User;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\SiteBoards;
use App\Support\Translations\TranslatableField;
use App\Support\View\AppLayoutData;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The leaderboards running now (docs/architecture/engagement.md,
 * "Leaderboards"): each with its game, its period and how long it has left,
 * how many play, and the viewer's own place. There while Engagement is on.
 */
final class BoardsPage extends Component
{
    public function mount(EngagementOnSite $onSite): void
    {
        abort_unless($onSite->isOn(), 404);
    }

    public function render(SiteBoards $boards, EngagementOnSite $onSite): View
    {
        // Asked again on every request, as mount() asks: a page kept open is not shown once Engagement is switched off.
        abort_unless($onSite->isOn(), 404);
        $now = CarbonImmutable::now();
        $viewer = auth()->user();
        $running = EngagementBoard::query()->active()->with('game')->orderBy('position')->orderBy('id')->get()
            ->filter(fn (EngagementBoard $board): bool => $board->currentPeriod($now) !== null);

        return view('livewire.engagement.boards-page', [
            'boards' => $running->map(function (EngagementBoard $board) use ($boards, $now, $viewer): array {
                $period = (string) $board->currentPeriod($now);
                $summary = $boards->summary($board, $period, $viewer instanceof User ? $viewer : null);

                return [
                    'key' => $board->key,
                    'name' => $boards->name($board),
                    'game' => $board->game === null ? null : TranslatableField::resolve($board->game->title_translations, (string) $board->game->title),
                    'period' => $board->period,
                    'endsIn' => SiteBoards::endsIn($board, $period, $now),
                    'players' => $summary['players'],
                    'mine' => $summary['place'],
                ];
            })->values()->all(),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title(__('engagement.boards.title'));
    }
}
