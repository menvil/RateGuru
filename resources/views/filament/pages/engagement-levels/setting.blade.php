{{--
    One settings row (FRM-06): what the value pays on the left, its number
    stepper (FRM-05) on the right, under the text on a phone. The stepper is
    named by its own label, kept for assistive technology, and described by
    the row's hint; the text on screen says the same and is not read twice.

    $key is the value's key in `data.{$group}`; $label and $hint say what it
    pays; $max is the most it may be; $unit what it counts, and $none, when
    given, what 0 means instead (“No cap”).
--}}
@php
    $path = "data.{$group}.{$key}";
    $id = "rg-admin-engagement-levels-{$group}-".str_replace('_', '-', $key);
    $none ??= null;
    $value = $data[$group][$key] ?? null;
    // The unit follows the number as it is stepped, where 0 means none.
    $unitText = $none === null ? \Illuminate\Support\Js::from($unit)->toHtml() : 'Number($wire.$get('.\Illuminate\Support\Js::from($path).')) === 0 ? '.\Illuminate\Support\Js::from($none).' : '.\Illuminate\Support\Js::from($unit);
@endphp

<div class="rg-admin-switch-row rg-admin-engagement-levels__setting" wire:key="setting-{{ $group }}-{{ $key }}">
    <div class="rg-admin-switch-row__text">
        <div class="rg-admin-switch-row__head">
            <span class="rg-admin-switch-row__label" aria-hidden="true">{{ $label }}</span>
        </div>
        <p id="{{ $id }}-about" class="rg-admin-switch-row__hint">{{ $hint }}</p>
    </div>
    <x-admin.ui.number-stepper
        hide-label
        :label="$label"
        :id="$id"
        :value="$value"
        :min="0"
        :max="$max"
        :error="$errors->first($path) ?: null"
        aria-describedby="{{ $id }}-about"
        wire:model="{{ $path }}"
    >
        <x-slot:unit :x-text="$unitText">{{ $none !== null && (int) $value === 0 ? $none : $unit }}</x-slot:unit>
    </x-admin.ui.number-stepper>
</div>
