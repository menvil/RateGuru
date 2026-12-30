@php
    /*
     * Versions of a game beside each other (GameStepsView), a row for each
     * step or thing done: a bar for each version, then its share, its count
     * and how far it is from the first version's; or that it has no such step.
     */
@endphp

<div class="rg-admin-table__scroll">
    <div class="rg-admin-table__grid rg-admin-games__steps-compared" role="table" aria-label="{{ $label }}" style="--rg-admin-table-columns: minmax(150px, 1.1fr) minmax(120px, 1.3fr) repeat({{ count($versions) }}, minmax(112px, 0.8fr)); --rg-admin-table-min-width: {{ 290 + 124 * count($versions) }}px">
        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
            <div class="rg-admin-table__cell" role="columnheader">{{ $head }}</div>
            <div class="rg-admin-table__cell" role="columnheader"><span class="sr-only">Share</span></div>
            @foreach ($versions as $index => $version)
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-table__cell--padded" role="columnheader">
                    <span class="rg-admin-games__version"><span class="rg-admin-games__version-key rg-admin-games__version-key--{{ $index + 1 }}" aria-hidden="true"></span>{{ $version['label'] }}</span>
                    <span class="rg-admin-games__version-sub">{{ $version['sub'] }}</span>
                </div>
            @endforeach
        </div>
        @foreach ($rows as $row)
            <div class="rg-admin-table__row" role="row" data-testid="{{ $testid }}-{{ $row['key'] }}">
                <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                    <div class="rg-admin-table__primary">{{ $row['label'] }}</div>
                    @if ($row['sub'] !== null)
                        <div class="rg-admin-table__meta">{{ $row['sub'] }}</div>
                    @endif
                </div>
                <div class="rg-admin-table__cell" role="cell">
                    <span class="rg-admin-games__version-bars" aria-hidden="true">
                        @foreach ($row['cells'] as $index => $cell)
                            <span @class(['rg-admin-games__bar', 'rg-admin-games__bar--none' => $cell === null])><span class="rg-admin-games__version-key--{{ $index + 1 }}" style="width: {{ $cell['bar'] ?? 0 }}%"></span></span>
                        @endforeach
                    </span>
                </div>
                @foreach ($row['cells'] as $cell)
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-table__cell--padded" role="cell">
                        @if ($cell === null)
                            <span class="rg-admin-table__meta">No such step</span>
                        @else
                            {{ $cell['share'] }}
                            <span class="rg-admin-table__meta">{{ $cell['count'] }}@if ($cell['change'] !== null) · <span @class(['rg-admin-games__change--good' => $cell['change']['tone'] === 'up' && $judged, 'rg-admin-games__change--bad' => $cell['change']['tone'] === 'down' && $judged, 'rg-admin-games__change--sure' => $cell['change']['tone'] !== '' && ! $judged])>{{ $cell['change']['text'] }}</span>@endif</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>
</div>
