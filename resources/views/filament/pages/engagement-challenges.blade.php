@php
    /*
     * Challenges (EngagementChallengesPage): the header band with its figures, and every challenge — when it runs,
     * its prize, members joined — and, with a prize, the seats taken against its seats — done, prizes given or waiting, and its stage — each opening its
     * editor.
     */
    $tones = ['live' => 'success', 'scheduled' => 'info', 'paused' => 'warning', 'closed' => 'outline', 'finished' => 'outline', 'draft' => 'neutral'];
    $columns = '--rg-admin-table-columns: minmax(190px, 1.2fr) minmax(220px, 1.3fr) minmax(170px, 1fr) 110px 100px 100px 110px; --rg-admin-table-min-width: 1060px';
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-challenges-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-challenges-title" class="rg-admin-page-header__title">Challenges</h1>
            <p class="rg-admin-page-header__description">
                A challenge is a campaign members join: its tasks to do within a number of days, a reward for everyone who does them, and a prize — a gift card’s code — for the first ones, as many as it has.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Running now</dt>
                <dd class="rg-admin-stat__value">{{ number_format($live) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Prizes waiting for a check</dt>
                <dd class="rg-admin-stat__value">{{ number_format($waiting) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <div class="rg-admin-table">
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Challenges" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Challenge</div>
                        <div class="rg-admin-table__cell" role="columnheader">When</div>
                        <div class="rg-admin-table__cell" role="columnheader">Prize</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Joined</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Done</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Prizes out</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>
                    @forelse ($rows as $row)
                        <div class="rg-admin-table__row" role="row" wire:key="challenge-{{ $row['href'] }}">
                            <div class="rg-admin-table__cell" role="cell"><a href="{{ $row['href'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $row['name'] }}</a></div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['when'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['prize'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">
                                @if ($row['seats'] !== null)
                                    <div class="rg-admin-table__stack rg-admin-challenges__joined"><span>{{ number_format($row['joined']) }}</span><span class="rg-admin-table__meta rg-admin-table__meta--small">{{ number_format($row['seated']) }}/{{ number_format($row['seats']) }} seats</span></div>
                                @else
                                    {{ number_format($row['joined']) }}
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($row['completed']) }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($row['prized']) }}</div>
                            <div class="rg-admin-table__cell" role="cell"><x-admin.ui.badge :tone="$tones[$row['stage']] ?? 'neutral'">{{ ucfirst($row['stage']) }}</x-admin.ui.badge></div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell">No challenges yet. Create one to start a draft.</div>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
