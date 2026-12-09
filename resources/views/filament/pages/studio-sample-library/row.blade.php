@php
    /*
     * One sample of the library (TBL-01): its text exactly as written, with
     * the file it came from — and, once removed, when — under it; its kind,
     * its language, its labels axis by axis, its words and whether it has an
     * emoji; Remove from library, or Restore for a removed one.
     */
@endphp

<div class="rg-admin-table__row" role="row" wire:key="studio-sample-{{ $row['id'] }}" data-testid="studio-sample-{{ $row['id'] }}">
    <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
        <div class="rg-admin-table__stack">
            <span class="rg-admin-samples__text">{{ $row['text'] }}</span>
            <span class="rg-admin-table__meta rg-admin-table__meta--small rg-admin-table__ellipsis">
                From {{ $row['from'] }}@if ($row['removed'] !== null) · removed {{ $row['removed'] }}@endif
            </span>
        </div>
    </div>

    <div class="rg-admin-table__cell" role="cell">{{ $row['kind'] }}</div>

    <div class="rg-admin-table__cell" role="cell"><span class="rg-admin-mono">{{ $row['language'] }}</span></div>

    <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
        @if ($row['labels'] !== [])
            <dl class="rg-admin-samples__labels">
                @foreach ($row['labels'] as $labels)
                    <div class="rg-admin-samples__label-row">
                        <dt class="rg-admin-samples__axis">{{ $labels['axis'] }}</dt>
                        <dd class="rg-admin-samples__values">{{ $labels['values'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @else
            <span class="rg-admin-table__none">No labels</span>
        @endif
    </div>

    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">
        <div class="rg-admin-table__stack">
            <span>{{ number_format($row['words']) }}</span>
            @if ($row['emoji'])
                <span class="rg-admin-table__meta rg-admin-table__meta--small">Emoji</span>
            @endif
        </div>
    </div>

    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
        @if ($row['removed'] === null)
            <x-admin.ui.button size="sm" icon="archive" wire:click="removeSample({{ $row['id'] }})">Remove from library<span class="rg-admin-sr-only"> sample {{ $row['id'] }}</span></x-admin.ui.button>
        @else
            <x-admin.ui.button size="sm" icon="archive-restore" wire:click="restoreSample({{ $row['id'] }})">Restore<span class="rg-admin-sr-only"> sample {{ $row['id'] }}</span></x-admin.ui.button>
        @endif
    </div>
</div>
