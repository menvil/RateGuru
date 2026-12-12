@php
    /*
     * Titles (EngagementTitlesPage): the header band with its figures, and every
     * title — what unlocks it, its kind, how many hold and show it, its status
     * — each opening its page.
     */
    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $columns = '--rg-admin-table-columns: minmax(170px, 1fr) minmax(240px, 1.6fr) 150px 100px 110px 104px; --rg-admin-table-min-width: 940px';
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-titles-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-titles-title" class="rg-admin-page-header__title">Titles</h1>
            <p class="rg-admin-page-header__description">
                A title is status, not points: no XP, no money — a word by the member’s nickname. A member with several picks the one to show.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Titles</dt>
                <dd class="rg-admin-stat__value">{{ number_format(count($rows)) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Members showing a title</dt>
                <dd class="rg-admin-stat__value">{{ number_format($showing) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <div class="rg-admin-table">
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Titles" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Title</div>
                        <div class="rg-admin-table__cell" role="columnheader">Unlocked by</div>
                        <div class="rg-admin-table__cell" role="columnheader">Kind</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Holders</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Showing it</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>
                    @forelse ($rows as $row)
                        <div class="rg-admin-table__row" role="row" wire:key="title-{{ $row['href'] }}">
                            <div class="rg-admin-table__cell" role="cell">
                                <div>
                                    <a href="{{ $row['href'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $row['name'] }}</a>
                                    @if ($row['holder'] !== null)
                                        <div class="rg-admin-quests__wrap">Held by {{ $row['holder'] }}</div>
                                    @endif
                                </div>
                            </div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['by'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['kind'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($row['holders']) }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ $row['shown'] === null ? '—' : number_format($row['shown']) }}</div>
                            <div class="rg-admin-table__cell" role="cell"><x-admin.ui.badge :tone="$tones[$row['status']] ?? 'neutral'">{{ ucfirst($row['status']) }}</x-admin.ui.badge></div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell">No title yet. Create one to start a draft.</div>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
