@php
    /*
     * What each action on the site is worth, in one table (TBL-01): its XP, and
     * how many of a member's day give it — or Once, for what is given once in
     * an account's life. The card scrolls sideways where it is narrower than
     * the grid; the page never does.
     */
    use App\Actions\Engagement\SaveEngagementXpSettingsAction;

    $columns = '--rg-admin-table-columns: minmax(240px, 1fr) 168px 236px; --rg-admin-table-min-width: 644px';
@endphp

<div class="rg-admin-table">
    <div class="rg-admin-table__scroll">
        <div class="rg-admin-table__grid" role="table" aria-label="XP for actions on the site" style="{{ $columns }}">
            <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                <div class="rg-admin-table__cell" role="columnheader">Action</div>
                <div class="rg-admin-table__cell" role="columnheader">XP</div>
                <div class="rg-admin-table__cell" role="columnheader">Daily limit</div>
            </div>

            @foreach ($actions as $row)
                @php
                    $path = 'data.actions.'.$row['key'];
                    // The unit follows the limit as it is stepped: 0 is no limit.
                    $limitUnit = 'Number($wire.$get('.\Illuminate\Support\Js::from($path.'.daily_limit').")) === 0 ? 'No limit' : 'a day'";
                @endphp
                <div class="rg-admin-table__row rg-admin-engagement-levels__row" role="row" wire:key="action-{{ $row['key'] }}">
                    <div class="rg-admin-table__cell" role="cell">
                        <div class="rg-admin-table__primary">{{ $row['label'] }}</div>
                        <div class="rg-admin-table__meta">{{ $row['description'] }}</div>
                    </div>
                    <div class="rg-admin-table__cell" role="cell">
                        <x-admin.ui.number-stepper
                            hide-label
                            :label="$row['label'].' XP'"
                            :id="'rg-admin-engagement-levels-xp-'.$row['key']"
                            :value="$data['actions'][$row['key']]['xp'] ?? null"
                            :min="0"
                            :max="SaveEngagementXpSettingsAction::MOST_XP"
                            :error="$errors->first($path.'.xp') ?: null"
                            wire:model="{{ $path }}.xp"
                        />
                    </div>
                    <div class="rg-admin-table__cell" role="cell">
                        @if ($row['once'])
                            <div class="rg-admin-table__primary rg-admin-engagement-levels__once">Once</div>
                            <div class="rg-admin-table__meta">In an account’s life</div>
                        @else
                            <x-admin.ui.number-stepper
                                hide-label
                                :label="$row['label'].' daily limit'"
                                :id="'rg-admin-engagement-levels-limit-'.$row['key']"
                                :value="$data['actions'][$row['key']]['daily_limit'] ?? null"
                                :min="0"
                                :max="SaveEngagementXpSettingsAction::MOST_DAILY_LIMIT"
                                :error="$errors->first($path.'.daily_limit') ?: null"
                                wire:model="{{ $path }}.daily_limit"
                            >
                                <x-slot:unit :x-text="$limitUnit">{{ (int) ($data['actions'][$row['key']]['daily_limit'] ?? 0) === 0 ? 'No limit' : 'a day' }}</x-slot:unit>
                            </x-admin.ui.number-stepper>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    <div class="rg-admin-card__footer">
        A change applies from now on; XP already given stays. A daily limit counts in each member’s own day, and 0 is no limit. Games and duels give XP on their own tabs.
    </div>
</div>
