@php
    /*
     * Quests (EngagementQuestsPage): the header band with its figures and the kinds as tabs with their counts, and the quests of the kind
     * open, each opening its editor.
     */
    use App\Models\EngagementQuest;

    $tones = ['active' => 'success', 'draft' => 'neutral', 'archived' => 'outline'];
    $columns = '--rg-admin-table-columns: minmax(170px, 1fr) minmax(240px, 1.6fr) minmax(150px, 0.9fr) minmax(160px, 1fr) 120px 104px; --rg-admin-table-min-width: 1040px';
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-quests-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-quests-title" class="rg-admin-page-header__title">Quests</h1>
            <p class="rg-admin-page-header__description">
                Quests are offered in advance and ask for a specific action. Personal quests are offered only to members who match a condition, to steer them to parts of the site they have not tried.
            </p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Completed, 7 days</dt>
                <dd class="rg-admin-stat__value">{{ number_format($completed) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Members who played from a quest, 7 days</dt>
                <dd class="rg-admin-stat__value">{{ number_format($fromGames) }}</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Quests by kind" :active="$kind" :items="$kinds" />

        <div class="rg-admin-table">
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="{{ EngagementQuest::KINDS[$kind] }} quests" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Quest</div>
                        <div class="rg-admin-table__cell" role="columnheader">Tasks</div>
                        <div class="rg-admin-table__cell" role="columnheader">Reward</div>
                        <div class="rg-admin-table__cell" role="columnheader">{{ $kind === EngagementQuest::PERSONAL ? 'Offered to' : 'When' }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Completed, 7 days</div>
                        <div class="rg-admin-table__cell" role="columnheader">Status</div>
                    </div>
                    @forelse ($rows as $row)
                        <div class="rg-admin-table__row" role="row" wire:key="quest-{{ $row['href'] }}">
                            <div class="rg-admin-table__cell" role="cell"><a href="{{ $row['href'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $row['name'] }}</a></div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['tasks'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['reward'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">{{ $row['when'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($row['done']) }}</div>
                            <div class="rg-admin-table__cell" role="cell"><x-admin.ui.badge :tone="$tones[$row['status']] ?? 'neutral'">{{ ucfirst($row['status']) }}</x-admin.ui.badge></div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell">No {{ strtolower(EngagementQuest::KINDS[$kind]) }} quests yet. Create one to start a draft.</div>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
