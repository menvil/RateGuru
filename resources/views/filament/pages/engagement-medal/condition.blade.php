{{--
    A medal's Condition tab: given by hand only, or by a condition built in the
    condition editor (EngagementConditionEditor, bound to `data.condition`);
    and for a medal in tiers, its five tiers — a threshold and XP each, with
    how many members have each now.
--}}
@php
    use App\Actions\Engagement\SaveEngagementMedalAction;

    $tiers = $data['type'] === 'tiers';
    $columns = '--rg-admin-table-columns: minmax(130px, 1fr) 168px 168px 120px; --rg-admin-table-min-width: 600px';
@endphp

<x-admin.ui.card title="Condition" :description="$tiers ? 'One condition; the tiers below set how far a member must go.' : 'Built from the signals the site counts.'">
    <div class="rg-admin-engagement-medal__fields">
        @if (! $tiers)
            <x-admin.ui.switch
                layout="row"
                label="Given by hand only"
                id="rg-admin-engagement-medal-by-hand"
                :checked="$data['by_hand']"
                on-hint="No condition: an administrator gives it to a member, with a reason that is kept."
                off-hint="Given by the condition below, as members meet it."
                wire:model.live="data.by_hand"
            />
        @endif

        @error('data.condition')
            <p class="rg-admin-condition__error" role="alert">{{ $message }}</p>
        @enderror

        @if (! $data['by_hand'] || $tiers)
            <livewire:admin.engagement-condition-editor wire:model="data.condition" :tiers="$tiers" :tasks="false" :period="null" :key="'condition-'.$medalId" />
        @endif
    </div>
</x-admin.ui.card>

@if ($tiers)
    <div class="rg-admin-table">
        <div class="rg-admin-card__header">
            <h2 class="rg-admin-card__title">Tiers</h2>
            <p class="rg-admin-card__description">The same medal at five thresholds. A member moves up as they go further, and never loses a tier.</p>
        </div>
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="Tiers" style="{{ $columns }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Tier</div>
                    <div class="rg-admin-table__cell" role="columnheader">Threshold</div>
                    <div class="rg-admin-table__cell" role="columnheader">XP for reaching it</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Members now</div>
                </div>
                @foreach ($tierNames as $index => $name)
                    <div class="rg-admin-table__row rg-admin-engagement-levels__row" role="row" wire:key="tier-{{ $index }}">
                        <div class="rg-admin-table__cell" role="cell"><div class="rg-admin-table__primary">{{ $name }}</div></div>
                        <div class="rg-admin-table__cell" role="cell">
                            <x-admin.ui.number-stepper hide-label :label="$name.' threshold'" :id="'rg-admin-engagement-medal-tier-'.$index" :value="$data['tiers'][$index]['threshold'] ?? null" :min="1" :max="1000000" :error="$errors->first('data.tiers.'.$index.'.threshold') ?: null" wire:model="data.tiers.{{ $index }}.threshold" />
                        </div>
                        <div class="rg-admin-table__cell" role="cell">
                            <x-admin.ui.number-stepper hide-label :label="$name.' XP'" :id="'rg-admin-engagement-medal-tier-xp-'.$index" :value="$data['tiers'][$index]['xp'] ?? null" :min="0" :max="SaveEngagementMedalAction::MOST_XP" :error="$errors->first('data.tiers.'.$index.'.xp') ?: null" wire:model="data.tiers.{{ $index }}.xp">
                                <x-slot:unit>XP</x-slot:unit>
                            </x-admin.ui.number-stepper>
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($byTier[$index + 1] ?? 0) }}</div>
                    </div>
                @endforeach
            </div>
        </div>
        @error('data.tiers')
            <p class="rg-admin-condition__error" role="alert">{{ $message }}</p>
        @enderror
        <div class="rg-admin-card__footer">
            Each tier needs a higher threshold than the one before it. A member who reaches Gold at once gets Bronze, Silver and Gold together, with the XP of all three.
        </div>
    </div>
@endif
