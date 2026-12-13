@php
    /*
     * Leaderboards (EngagementBoardsPage): the header band with its figure, and
     * every board — what it ranks by, its period, how many play now, its awards
     * and status — each opening its page.
     */
    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $columns = '--rg-admin-table-columns: minmax(200px, 1.2fr) minmax(170px, 1fr) minmax(190px, 1.1fr) 100px minmax(200px, 1.3fr) 104px; --rg-admin-table-min-width: 1060px';
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-boards-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-boards-title" class="rg-admin-page-header__title">Leaderboards</h1>
            <p class="rg-admin-page-header__description">
                A board ranks members by one measure over a period of UTC days. When a period closes, places are fixed and become a signal for medals.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Active</dt>
                <dd class="rg-admin-stat__value">{{ number_format($active) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <div class="rg-admin-table">
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Leaderboards" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Board</div>
                        <div class="rg-admin-table__cell" role="columnheader">Ranks by</div>
                        <div class="rg-admin-table__cell" role="columnheader">Period</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Members playing</div>
                        <div class="rg-admin-table__cell" role="columnheader">Awards</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>
                    @forelse ($rows as $row)
                        <div class="rg-admin-table__row" role="row" wire:key="board-{{ $row['href'] }}">
                            <div class="rg-admin-table__cell" role="cell">
                                <div>
                                    <a href="{{ $row['href'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $row['name'] }}</a>
                                    <div class="rg-admin-quests__wrap">{{ $row['scope'] }}</div>
                                </div>
                            </div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['measure'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['period'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ $row['players'] === null ? '—' : number_format($row['players']) }}</div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['awards'] }}</div>
                            <div class="rg-admin-table__cell" role="cell"><x-admin.ui.badge :tone="$tones[$row['status']] ?? 'neutral'">{{ ucfirst($row['status']) }}</x-admin.ui.badge></div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell">No leaderboard yet. Create one to start a draft.</div>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
