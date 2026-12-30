@php
    /*
     * A traffic period's versions compared by a goal of Analytics → Funnels
     * (PeriodGoals), under the period's own table: the goal chosen, what it
     * counts in words, and for each version how many of its visitors reached
     * it. Nothing is counted until one is chosen.
     */
@endphp

<div class="rg-admin-experiments__by-goal" data-testid="period-goals">
    <x-admin.ui.card title="Compare by any goal" description="Any goal of Analytics → Funnels, counted from the moment a visitor started the game: a sign-up, a post, a return on another day. The goal the flow has stays as it is.">
        <x-slot:aside>
            <x-admin.ui.filter-dropdown id="rg-admin-period-goal" class="rg-admin-traffic__campaign-filter rg-admin-goal-filter" label="Goal" :value="$this->goal" :options="$options" wire:model.live="goal" data-testid="period-goal" />
        </x-slot:aside>

        @if ($why !== null)
            <x-admin.ui.inline-notice tone="info" data-testid="period-goal-why">“{{ $name }}” can’t be counted here. {{ $why }}</x-admin.ui.inline-notice>
        @elseif ($state === 'none')
            <p class="rg-admin-experiments__by-goal-text">Choose a goal to see which version brings more of it.</p>
        @elseif ($state === 'waiting')
            <x-admin.ui.inline-notice tone="info">The steps of the visits are being brought up to date, so no goal can be counted for now.</x-admin.ui.inline-notice>
        @else
            <p class="rg-admin-experiments__by-goal-text">{{ $about }}</p>
            @foreach ($late as $note)
                <x-admin.ui.inline-notice tone="info">{{ $note }}</x-admin.ui.inline-notice>
            @endforeach
            @if ($state === 'failed')
                <x-admin.ui.inline-notice tone="danger">
                    It couldn’t be counted.
                    <x-slot:actions>
                        <x-admin.ui.button size="sm" wire:click="refreshFigures">Count again</x-admin.ui.button>
                    </x-slot:actions>
                </x-admin.ui.inline-notice>
            @elseif ($state === 'reading')
                <div aria-busy="true" x-init="$wire.count()" wire:key="period-goal-reading-{{ $this->goal }}-{{ $asked }}" data-testid="period-goal-reading">
                    @for ($row = 0; $row < $versions; $row++)
                        <x-admin.ui.skeleton width="100%" height="36px" class="rg-admin-experiments__by-goal-skeleton" />
                    @endfor
                </div>
            @else
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid rg-admin-experiments__by-goal-table" role="table" aria-label="Versions compared by “{{ $name }}”">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Version</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Visitors</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Reached it</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Of visitors</div>
                            <div class="rg-admin-table__cell" role="columnheader">Difference</div>
                        </div>
                        @foreach ($rows as $row)
                            <div class="rg-admin-table__row" role="row" wire:key="period-goal-{{ $row['label'] }}" data-testid="period-goal-row">
                                <div class="rg-admin-table__cell" role="cell">
                                    <span class="rg-admin-experiments__version">
                                        <span class="rg-admin-experiments__version-label">{{ $row['label'] }}</span>
                                        @if ($row['reference'])
                                            <x-admin.ui.badge tone="outline">Reference</x-admin.ui.badge>
                                        @endif
                                    </span>
                                </div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-experiments__figure" role="cell">{{ $row['visitors'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-experiments__figure" role="cell">{{ $row['reached'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-experiments__rate" role="cell">{{ $row['rate'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                                    @if ($row['evidence'] === null)
                                        <span class="rg-admin-experiments__rate--none">—</span>
                                    @else
                                        <span @class(['rg-admin-experiments__by-goal-change', 'rg-admin-experiments__sub--'.$row['tone'] => $row['tone'] !== null])>{{ $row['change'] === null ? '' : $row['change'].' · ' }}{{ $row['evidence'] }}</span>
                                        @if ($row['note'] !== null)
                                            <span class="rg-admin-table__meta">{{ $row['note'] }}</span>
                                        @endif
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <p class="rg-admin-experiments__by-goal-foot">
                    <span>Each visitor counts once. Only plays on a recorded visit can reach it. Figures read {{ $at }} UTC.</span>
                    <x-admin.ui.button size="sm" variant="ghost" icon="refresh-cw" wire:click="refreshFigures">Refresh</x-admin.ui.button>
                    <x-admin.ui.button size="sm" variant="ghost" icon="target" :href="$href" data-testid="period-goal-open">Open the goal</x-admin.ui.button>
                </p>
            @endif
        @endif
    </x-admin.ui.card>
</div>
