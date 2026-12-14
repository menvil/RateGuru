{{--
    One settings row (FRM-06) of Streaks: what the value is on the left, its
    number stepper (FRM-05) on the right, under the text on a phone. $key is
    the value's key in `data`; $label and $hint say what it is; $max the most
    it may be; $unit what it counts.
--}}
@php
    $path = "data.{$key}";
    $id = 'rg-admin-streaks-'.str_replace('_', '-', $key);
@endphp

<div class="rg-admin-switch-row rg-admin-engagement-levels__setting" wire:key="streak-setting-{{ $key }}">
    <div class="rg-admin-switch-row__text">
        <div class="rg-admin-switch-row__head">
            <span class="rg-admin-switch-row__label" aria-hidden="true">{{ $label }}</span>
        </div>
        <p id="{{ $id }}-about" class="rg-admin-switch-row__hint">{{ $hint }}</p>
    </div>
    <x-admin.ui.number-stepper hide-label :label="$label" :id="$id" :value="$data[$key] ?? null" :min="0" :max="$max" :error="$errors->first($path) ?: null" aria-describedby="{{ $id }}-about" wire:model="{{ $path }}">
        <x-slot:unit>{{ $unit }}</x-slot:unit>
    </x-admin.ui.number-stepper>
</div>
