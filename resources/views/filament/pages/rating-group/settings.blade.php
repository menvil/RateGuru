@php
    /*
     * The group's settings (LAY-02 card, two columns): the key — made from the
     * label on create, fixed once saved (FRM-04) — the English label and
     * description and the place on post pages (FRM-05), and whether voters
     * see it (FRM-06). Active is sent as it changes, so the group's active
     * options are checked against what an active group needs before Save.
     */
    // What the group's active options are now against it, read on every render: a refusal Save gave goes once
    // Active is switched off, or options are added.
    $activeError = $problems['draftActive'] ?? null;
@endphp

<x-admin.ui.card title="Group" description="English reference text.">
    <div class="rg-admin-rating-group__fields">
        @if ($creating)
            <x-admin.ui.locked-identifier
                label="Key"
                id="rg-admin-rating-group-key"
                :value="$draftKey"
                :generated="$keyGenerated ? 'Generated from label' : null"
                hint="Stable identifier of the group. Fixed once it is created."
                :error="$errors->first('draftKey') ?: null"
                maxlength="120"
                wire:model.blur="draftKey"
            />
        @else
            <x-admin.ui.locked-identifier
                label="Key"
                id="rg-admin-rating-group-key"
                :value="$group->key"
                locked
                locked-note="Fixed after creation"
                hint="Stable identifier of the group."
            />
        @endif

        @if ($creating && $keyGenerated)
            <x-admin.ui.text-field
                label="Label"
                tag="English · reference"
                id="rg-admin-rating-group-label"
                :value="$draftLabel"
                placeholder="e.g. Real or fake"
                :error="$errors->first('draftLabel') ?: null"
                maxlength="{{ $labelLimit }}"
                wire:model.live.debounce.400ms="draftLabel"
            />
        @else
            <x-admin.ui.text-field
                label="Label"
                tag="English · reference"
                id="rg-admin-rating-group-label"
                :value="$draftLabel"
                placeholder="e.g. Real or fake"
                :error="$errors->first('draftLabel') ?: null"
                maxlength="{{ $labelLimit }}"
                wire:model="draftLabel"
            />
        @endif

        <x-admin.ui.textarea
            class="rg-admin-rating-group__wide"
            label="Description"
            id="rg-admin-rating-group-description"
            :value="$draftDescription"
            :limit="$descriptionLimit"
            :required="false"
            hint="What the group asks voters about."
            :error="$errors->first('draftDescription') ?: null"
            wire:model="draftDescription"
        />

        <x-admin.ui.number-stepper
            label="Sort order"
            id="rg-admin-rating-group-sort"
            :value="$draftSort"
            :min="0"
            :max="\App\Filament\Resources\RatingGroups\Pages\EditRatingGroup::MAX_SORT_ORDER"
            hint="Position on the post page."
            :error="$errors->first('draftSort') ?: null"
            wire:model="draftSort"
        />

        @if ($creating)
            <x-admin.ui.switch
                label="Active"
                id="rg-admin-rating-group-active"
                :checked="false"
                on="Shown to voters"
                off="Hidden from voters"
                off-hint="A new group starts inactive. Add its options, then activate it."
                disabled
            />
        @else
            <x-admin.ui.switch
                label="Active"
                id="rg-admin-rating-group-active"
                :checked="$draftActive"
                on="Shown to voters"
                off="Hidden from voters"
                on-hint="Turning it off keeps all votes."
                off-hint="Activate once the options are ready."
                wire:model.live="draftActive"
            />
            @if ($activeError !== null)
                <p class="rg-admin-error" id="rg-admin-rating-group-active-error">
                    <x-admin.ui.icon name="circle-alert" :size="12" />
                    {{ $activeError }}
                </p>
            @endif
        @endif
    </div>
</x-admin.ui.card>
