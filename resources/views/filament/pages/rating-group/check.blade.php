@php
    /*
     * The group's active options against what an active group takes — from
     * RatingGroup::FEWEST_OPTIONS to MOST_OPTIONS (STS-04, editor size) — and
     * what that means: valid with room for more, at the most, or outside —
     * which blocks Save only while the group would be active. Notices are
     * FBK-02; outside is a warning, since danger is kept for irreversible
     * dialogs.
     */
    $min = \App\Models\RatingGroup::FEWEST_OPTIONS;
    $max = \App\Models\RatingGroup::MOST_OPTIONS;
    $missing = max(0, $min - $active);
    $extra = max(0, $active - $max);
    $room = max(0, $max - $active);

    [$tone, $icon, $text] = match (true) {
        $creating => ['info', 'info', 'A new group starts without options. Add them once it is created; it can be active once it has '.$min.'–'.$max.'.'],
        $extra > 0 => ['warning', 'circle-x', 'More active options than a group takes. '.($draftActive ? 'Saving is blocked until you archive or deactivate '.$extra.'.' : 'Archive or deactivate '.$extra.' before the group is active.')],
        $missing > 0 => ['warning', 'circle-x', 'Too few active options. '.($draftActive ? 'Saving is blocked until you activate '.$missing.' more.' : 'Activate '.$missing.' more before the group is active.')],
        $room === 0 => ['info', 'info', 'At the most a group takes. New options are created inactive.'],
        default => ['success', 'circle-check', 'Valid. '.$room.' more '.\Illuminate\Support\Str::plural('option', $room).' can be activated.'],
    };
@endphp

<div class="rg-admin-card__body rg-admin-rating-group__check">
    <div class="rg-admin-section-label">
        <h2 class="rg-admin-section-label__text">Active options check</h2>
        <span class="rg-admin-section-label__rule" aria-hidden="true"></span>
        <span class="rg-admin-section-label__trailing">{{ $active }} active · {{ $min }}–{{ $max }} allowed</span>
    </div>

    <x-admin.ui.range-slots size="editor" :active="$active" :min="$min" :max="$max" />

    <x-admin.ui.inline-notice :tone="$tone" :icon="$icon">{{ $text }}</x-admin.ui.inline-notice>
</div>
