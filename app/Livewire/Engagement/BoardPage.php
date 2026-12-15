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
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A leaderboard's page (docs/architecture/engagement.md, "Leaderboards"): its
 * running period's first places, the viewer's own, how long it has left, and
 * the winners of the periods before. There while Engagement is on, for an
 * active board.
 */
final class BoardPage extends Component
{
    #[Locked]
    public int $boardId = 0;

    public function mount(string $board, EngagementOnSite $onSite): void
    {
        abort_unless($onSite->isOn(), 404);
        $found = EngagementBoard::query()->active()->where('key', $board)->first();
        abort_unless($found !== null, 404);
        $this->boardId = (int) $found->id;
    }

    public function render(SiteBoards $boards, EngagementOnSite $onSite): View
    {
        // Asked again on every request, as mount() asks: a page kept open is not shown once Engagement is switched off,
        // or once its board is no longer active.
        abort_unless($onSite->isOn(), 404);
        $board = EngagementBoard::query()->active()->with('game')->find($this->boardId);
        abort_unless($board !== null, 404);
        $now = CarbonImmutable::now();
        $period = $board->currentPeriod($now);
        $viewer = auth()->user();
        $name = $boards->name($board);

        return view('livewire.engagement.board-page', [
            'board' => $board,
            'name' => $name,
            'game' => $board->game === null ? null : TranslatableField::resolve($board->game->title_translations, (string) $board->game->title),
            'running' => $period !== null,
            'endsIn' => $period === null ? null : SiteBoards::endsIn($board, $period, $now),
            'standings' => $period === null ? ['rows' => [], 'mine' => null, 'players' => 0] : $boards->standings($board, $period, $viewer instanceof User ? $viewer : null),
            'closed' => $boards->closed($board),
        ])->layout('layouts.app', app(AppLayoutData::class)->toArray())->title($name);
    }
}
