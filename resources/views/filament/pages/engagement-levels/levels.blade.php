@php
    /*
     * The site's levels, in one table (TBL-01): each level's English name, the
     * XP it starts at — level 1 always at 0, so every member has a level — and
     * the members at it now, with their share. The card scrolls sideways where
     * it is narrower than the grid; the page never does.
     */
    use App\Actions\Engagement\SaveEngagementXpSettingsAction;

    $columns = '--rg-admin-table-columns: 72px minmax(200px, 1.4fr) minmax(220px, 1fr) 110px 90px; --rg-admin-table-min-width: 720px';
@endphp

<div class="rg-admin-table">
    <div class="rg-admin-table__scroll">
        <div class="rg-admin-table__grid" role="table" aria-label="Site levels" style="{{ $columns }}">
            <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                <div class="rg-admin-table__cell" role="columnheader">Level</div>
                <div class="rg-admin-table__cell" role="columnheader">Name</div>
                <div class="rg-admin-table__cell" role="columnheader">From</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Members</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Share</div>
            </div>

            {{-- The levels saved, each with its value in the draft. --}}
            @foreach (array_keys($saved['levels']) as $position)
                @php($path = 'data.levels.'.$position)
                <div class="rg-admin-table__row rg-admin-engagement-levels__row" role="row" wire:key="level-{{ $position }}">
                    <div class="rg-admin-table__cell rg-admin-table__primary" role="cell">{{ $position }}</div>
                    <div class="rg-admin-table__cell" role="cell">
                        <x-admin.ui.text-field
                            hide-label
                            :label="'Level '.$position.' name'"
                            :id="'rg-admin-engagement-levels-name-'.$position"
                            :value="$data['levels'][$position]['name'] ?? ''"
                            maxlength="{{ SaveEngagementXpSettingsAction::NAME_LENGTH }}"
                            autocomplete="off"
                            :error="$errors->first($path.'.name') ?: null"
                            wire:model="{{ $path }}.name"
                        />
                    </div>
                    <div class="rg-admin-table__cell" role="cell">
                        @if ($loop->first)
                            <div class="rg-admin-table__primary">0 XP</div>
                            <div class="rg-admin-table__meta">Every member</div>
                        @else
                            <x-admin.ui.number-stepper
                                hide-label
                                :label="'Level '.$position.' from'"
                                :id="'rg-admin-engagement-levels-from-'.$position"
                                :value="$data['levels'][$position]['threshold'] ?? null"
                                :min="1"
                                :max="SaveEngagementXpSettingsAction::MOST_THRESHOLD"
                                unit="XP"
                                :error="$errors->first($path.'.threshold') ?: null"
                                wire:model="{{ $path }}.threshold"
                            />
                        @endif
                    </div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($atLevel[$position]['members'] ?? 0) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $atLevel[$position]['share'] ?? '—' }}</div>
                </div>
            @endforeach
        </div>
    </div>

    <div class="rg-admin-card__footer">
        Level names are the English reference; other languages are Translation Center’s, in its Levels section once Engagement is on the site. A member’s level is looked at again the next time they get XP, and a level once reached stays.
    </div>
</div>
