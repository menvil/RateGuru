@php
    /* Who entered, group by group (FunnelReport::split()): how many of each got to each step, with their share; the groups add up to everyone. */
    $by = lcfirst($splits[$split]);
@endphp

<x-admin.ui.card flush class="rg-admin-funnel__card" data-testid="funnel-groups">
    <div class="rg-admin-funnel__card-head">
        <div class="rg-admin-funnel__card-about">
            <h3 class="rg-admin-card__title">Breakdown by {{ $by }}</h3>
            <p class="rg-admin-card__description">What the visit people entered on was: how many of each group entered and got to each step, with the share of those who entered whose time is over. The groups add up to everyone. A group of fewer than {{ (int) config('analytics.row_min_denominator') }} people shows no shares.</p>
        </div>
    </div>
    @if ($groups === false)
        <p class="rg-admin-funnel__text">It couldn’t be counted. Refresh to try again.</p>
    @else
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="Breakdown by {{ $by }}" style="--rg-admin-table-columns: minmax(170px, 1.3fr) 96px repeat({{ count($names) - 1 }}, minmax(112px, 1fr)); --rg-admin-table-min-width: {{ 266 + 112 * (count($names) - 1) }}px">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">{{ $splits[$split] }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Entered</div>
                    @foreach (array_slice($names, 1) as $name)
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader" title="{{ $name['line'] }}"><span class="rg-admin-funnel__clip">{{ $loop->iteration + 1 }} · {{ $name['name'] }}</span></div>
                    @endforeach
                </div>
                @if ($groups === null)
                    @foreach (range(1, 3) as $row)
                        <div class="rg-admin-table__row" role="row" aria-busy="true" wire:key="funnel-group-reading-{{ $row }}">
                            @foreach (range(0, count($names)) as $cell)
                                <div @class(['rg-admin-table__cell', 'rg-admin-table__cell--numeric' => $cell > 0]) role="cell"><x-admin.ui.skeleton :width="$cell === 0 ? '96px' : '44px'" height="14px" class="rg-admin-funnel__skeleton" /></div>
                            @endforeach
                        </div>
                    @endforeach
                @else
                    @foreach ([...$groups['rows'], ['label' => 'All who entered', 'meta' => null, 'mark' => null, 'all' => true, ...$groups['all']]] as $row)
                        <div @class(['rg-admin-table__row', 'rg-admin-funnel__all' => isset($row['all'])]) role="row" wire:key="funnel-group-{{ $loop->index }}" data-testid="funnel-group">
                            <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                                <span class="rg-admin-funnel__group">{{ $row['label'] }}</span>
                                @if ($row['meta'] !== null)
                                    <span class="rg-admin-funnel__note">{{ $row['meta'] }}</span>
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">
                                <span>{{ $row['entered'] }}</span>
                                @if ($row['waiting'] !== null)
                                    <span class="rg-admin-funnel__note">{{ $row['waiting'] }}</span>
                                @endif
                            </div>
                            @foreach ($row['steps'] as $step)
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-funnel__cell" role="cell">
                                    <span>{{ $step['people'] }}</span>
                                    <span class="rg-admin-funnel__note">
                                        @if ($loop->last && $row['mark'] !== null)
                                            <x-admin.ui.badge :tone="$row['mark'] === 'best' ? 'success' : 'warning'">{{ ucfirst($row['mark']) }}</x-admin.ui.badge>
                                        @endif
                                        {{ $step['share'] }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                @endif
            </div>
        </div>
    @endif
</x-admin.ui.card>
