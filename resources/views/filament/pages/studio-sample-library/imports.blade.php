@php
    /*
     * The files given to the sample library (TBL-01 in a LAY-02 card): every
     * import still open — queued, reading, ready to review or failed — and
     * the few decided last. Each with its file, where it stands (STS-01, with
     * how far it has been read, how many samples it gave, or why it failed),
     * when it was asked for and by whom; Review for one ready, and Discard for
     * any not decided yet — one still being read stops there.
     */
    $importColumns = '--rg-admin-table-columns: minmax(240px, 1.3fr) minmax(240px, 1.3fr) 190px 200px; --rg-admin-table-min-width: 880px';
@endphp

<x-admin.ui.card title="Imports" description="Each file you add is read by the model into samples, which wait here for your review." flush clip>
    @if ($imports !== [])
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="Imports" style="{{ $importColumns }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">File</div>
                    <div class="rg-admin-table__cell" role="columnheader">State</div>
                    <div class="rg-admin-table__cell" role="columnheader">Added</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Actions</div>
                </div>

                @foreach ($imports as $import)
                    <div class="rg-admin-table__row" role="row" wire:key="studio-sample-import-{{ $import['id'] }}" data-testid="studio-sample-import-{{ $import['id'] }}">
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                            <div class="rg-admin-table__person">
                                <span class="rg-admin-samples__file-icon" aria-hidden="true"><x-admin.ui.icon :name="$import['icon']" :size="16" /></span>
                                <div class="rg-admin-table__stack">
                                    <span class="rg-admin-table__name rg-admin-table__ellipsis" title="{{ $import['name'] }}">{{ $import['name'] }}</span>
                                    <span class="rg-admin-table__meta rg-admin-table__meta--small">{{ $import['type'] }} · #{{ $import['id'] }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                            <div class="rg-admin-table__stack">
                                <span><x-admin.ui.badge :tone="$import['state']['tone']" :dot="$import['state']['dot']">{{ $import['state']['label'] }}</x-admin.ui.badge></span>
                                <span @class(['rg-admin-table__meta', 'rg-admin-table__meta--small', 'rg-admin-samples__failure' => $import['failed']])>{{ $import['note'] }}</span>
                            </div>
                        </div>

                        <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                            <div class="rg-admin-table__stack">
                                <span class="rg-admin-table__nowrap">{{ $import['requested'] }}</span>
                                <span class="rg-admin-table__meta rg-admin-table__meta--small rg-admin-table__ellipsis">{{ $import['by'] }}</span>
                            </div>
                        </div>

                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                            @if ($import['canReview'])
                                <x-admin.ui.button size="sm" variant="primary" wire:click="review({{ $import['id'] }})">Review<span class="rg-admin-sr-only"> {{ $import['name'] }}</span></x-admin.ui.button>
                            @endif
                            @if ($import['canDiscard'])
                                <x-admin.ui.button size="sm" wire:click="askToDiscard({{ $import['id'] }})">Discard<span class="rg-admin-sr-only"> {{ $import['name'] }}</span></x-admin.ui.button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @else
        <x-admin.ui.empty-state icon="upload" title="No imports yet">
            Add samples to upload a file or paste text. Several files can be read at once.
        </x-admin.ui.empty-state>
    @endif
</x-admin.ui.card>
