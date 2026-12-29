@php
    /* This funnel beside another (FunnelReport::beside()), step by step by their place, both of the same days and the same traffic: side by side, or one bar over the other. */
@endphp

<x-admin.ui.card flush class="rg-admin-funnel__card" data-testid="funnel-comparison">
    <div class="rg-admin-funnel__card-head">
        <div class="rg-admin-funnel__card-about">
            <h3 class="rg-admin-card__title">Compared with “{{ $comparison['other']['name'] }}”</h3>
            <p class="rg-admin-card__description">Both {{ $days['in'] }}, with {{ $traffic === '' ? 'all traffic' : $traffic.' traffic only' }} in place of each one’s own. Steps are matched by their place. Shares are of those whose time is over. The difference is this one’s share of the first step less the other’s, in percentage points.</p>
        </div>
        <div class="rg-admin-funnel__tools">
            <div x-data="{ over: @js($over ? '1' : '') }" x-init="$watch('over', (over) => $dispatch('look-at-funnel', { over }))">
                <x-admin.ui.segmented label="How they are shown" id="rg-admin-funnel-over" :options="['' => 'Side by side', '1' => 'Overlaid']" :value="$over ? '1' : ''" x-model="over" data-testid="funnel-over" />
            </div>
            <div x-data="{ traffic: @js($traffic) }" x-init="$watch('traffic', (traffic) => $dispatch('look-at-funnel', { traffic }))">
                <x-admin.ui.segmented label="Traffic of both" id="rg-admin-funnel-both-traffic" :options="$traffics" :value="$traffic" x-model="traffic" data-testid="funnel-traffic" />
            </div>
            {{-- Gone with the comparison, it leaves the focus to the menu that began it. --}}
            <x-admin.ui.button variant="ghost" size="sm" icon="x" x-on:click="focused = '#rg-admin-funnel-with'; $dispatch('look-at-funnel', { with: '' })" data-testid="funnel-with-stop">Stop comparing</x-admin.ui.button>
        </div>
    </div>

    <div class="rg-admin-funnel__sides">
        @foreach (['one', 'other'] as $side)
            <div class="rg-admin-funnel__side" data-testid="funnel-side">
                <span class="rg-admin-funnel__swatch rg-admin-funnel__swatch--{{ $side }}" aria-hidden="true"></span>
                <span>
                    <span class="rg-admin-funnel__group">{{ $comparison[$side]['name'] }}</span>
                    <span class="rg-admin-funnel__note">
                        @if ($comparison[$side]['entered'] === null)
                            {{ $comparison['failed'] ? 'Couldn’t be counted' : 'Counting…' }}
                        @else
                            {{ $comparison[$side]['window'] }} · {{ $comparison[$side]['entered'] }} entered · {{ $comparison[$side]['converted'] }} got to the end ({{ lcfirst($comparison[$side]['share']) }}){{ $comparison[$side]['waiting'] === null ? '' : ' · '.$comparison[$side]['waiting'] }}
                        @endif
                    </span>
                </span>
            </div>
        @endforeach
        @if ($comparison['change'] !== null)
            <div class="rg-admin-funnel__side" data-testid="funnel-side-change">
                <span>
                    <span class="rg-admin-funnel__group">@include('livewire.admin.funnel-screen.points', ['points' => $comparison['change']])</span>
                    <span class="rg-admin-funnel__note">at the end</span>
                </span>
            </div>
        @endif
    </div>

    @foreach (['one', 'other'] as $side)
        @if ($comparison[$side]['nobody'])
            <x-admin.ui.inline-notice tone="info" strip>“{{ $comparison[$side]['name'] }}” has nobody{{ $traffic === '' ? '' : ' of '.$traffic.' traffic' }} in these days.</x-admin.ui.inline-notice>
        @endif
    @endforeach

    @if ($comparison['rows'] === null)
        @unless ($comparison['failed'])
            <p class="rg-admin-funnel__text" aria-busy="true"><x-admin.ui.skeleton width="60%" height="14px" class="rg-admin-funnel__skeleton" /></p>
        @endunless
    @elseif (! $over)
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="Two funnels side by side" style="--rg-admin-table-columns: 52px minmax(190px, 1fr) minmax(190px, 1fr) 110px; --rg-admin-table-min-width: 560px">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Step</div>
                    <div class="rg-admin-table__cell" role="columnheader"><span class="rg-admin-funnel__clip">{{ $comparison['one']['name'] }}</span></div>
                    <div class="rg-admin-table__cell" role="columnheader"><span class="rg-admin-funnel__clip">{{ $comparison['other']['name'] }}</span></div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Difference</div>
                </div>
                @foreach ($comparison['rows'] as $row)
                    <div class="rg-admin-table__row" role="row" wire:key="funnel-beside-{{ $row['number'] }}" data-testid="funnel-beside">
                        <div class="rg-admin-table__cell" role="cell"><span class="rg-admin-funnel__number">{{ $row['number'] }}</span></div>
                        @foreach (['one', 'other'] as $side)
                            <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                                @if ($row[$side] === null)
                                    <span class="rg-admin-funnel__note">No such step</span>
                                @else
                                    <span class="rg-admin-funnel__group">{{ $row[$side]['line'] }}</span>
                                    <span class="rg-admin-funnel__note">{{ $row[$side]['people'] }} · {{ $row[$side]['share'] }}</span>
                                @endif
                            </div>
                        @endforeach
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">@include('livewire.admin.funnel-screen.points', ['points' => $row['change']])</div>
                    </div>
                @endforeach
            </div>
        </div>
    @else
        <ol class="rg-admin-funnel__overlaid" data-testid="funnel-overlaid">
            @foreach ($comparison['rows'] as $row)
                <li class="rg-admin-funnel__over" wire:key="funnel-over-{{ $row['number'] }}">
                    <span class="rg-admin-funnel__over-names">
                        <span class="rg-admin-funnel__number" aria-hidden="true">{{ $row['number'] }}</span>
                        <span>
                            <span class="rg-admin-funnel__group">{{ $row['one']['line'] ?? 'No such step' }}</span>
                            <span class="rg-admin-funnel__note">{{ $row['other']['line'] ?? 'No such step' }}</span>
                        </span>
                    </span>
                    <span class="rg-admin-analytics__track rg-admin-funnel__over-track" aria-hidden="true">
                        @foreach (['one', 'other'] as $side)
                            @if (($row[$side]['width'] ?? 0.0) > 0)
                                <span class="rg-admin-funnel__over-{{ $side }}" style="width: {{ $row[$side]['width'] }}%"></span>
                            @endif
                        @endforeach
                    </span>
                    <span class="rg-admin-funnel__over-figures">
                        <span class="rg-admin-funnel__group">{{ $row['one']['share'] ?? '—' }}</span>
                        <span class="rg-admin-funnel__note">{{ $row['other']['share'] ?? '—' }}</span>
                    </span>
                    <span class="rg-admin-funnel__over-figures">@include('livewire.admin.funnel-screen.points', ['points' => $row['change']])</span>
                </li>
            @endforeach
        </ol>
    @endif
</x-admin.ui.card>
