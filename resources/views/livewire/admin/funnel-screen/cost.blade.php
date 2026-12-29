@php
    /* What was paid for a person who got to each step (FunnelReport::cost()): all that was spent on who enters, by how many got there. */
@endphp

<x-admin.ui.card flush class="rg-admin-funnel__card" data-testid="funnel-cost">
    <div class="rg-admin-funnel__card-head">
        <div class="rg-admin-funnel__card-about">
            <h3 class="rg-admin-card__title">What each step costs</h3>
            <p class="rg-admin-card__description">What the paid clicks {{ $days['in'] }} cost, shared out among the people who got to each step.{{ ($spent['past'] ?? null) === null ? '' : ' Every click counts, one that never got as far as “'.$spent['past'].'” too.' }}</p>
        </div>
    </div>
    @if ($spent['rows'] === null)
        <p class="rg-admin-funnel__text">{{ $spent['failed'] ? 'What they cost couldn’t be read. Refresh to try again.' : 'Counting…' }}</p>
    @else
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="What each step costs" style="--rg-admin-table-columns: minmax(180px, 1fr) 96px 120px; --rg-admin-table-min-width: 396px">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Step</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">People</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Cost of one</div>
                </div>
                @foreach ($spent['rows'] as $row)
                    <div class="rg-admin-table__row" role="row" wire:key="funnel-cost-{{ $row['number'] }}" data-testid="funnel-cost-row">
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                            <span class="rg-admin-funnel__group">{{ $row['number'] }} · {{ $row['name'] }}</span>
                            @if ($row['of'] !== null)
                                <span class="rg-admin-funnel__note">{{ $row['of'] }}</span>
                            @endif
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $row['people'] }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-funnel__group" role="cell">{{ $row['cost'] }}</div>
                    </div>
                @endforeach
            </div>
        </div>
        <p class="rg-admin-funnel__text" data-testid="funnel-cost-sum">{{ $spent['spend'] }} spent{{ $spent['estimated'] === null ? '' : ', '.$spent['estimated'].' of it estimated,' }} brought {{ $spent['entered'] ?? 'nobody' }} in here{{ $spent['converted'] === null ? '' : ' and '.$spent['converted'].' to the last step, '.$spent['each'].' each' }}. What a network reported that no click took is left out.</p>
    @endif
</x-admin.ui.card>
