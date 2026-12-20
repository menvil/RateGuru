@props([
    'label',
    'id',
    'checked' => false,
    'on' => 'On',
    'off' => 'Off',
    'onHint' => null,
    'offHint' => null,
    'disabled' => false,
    'layout' => 'field',
    // What is wrong with the setting as it is: said under the switch, which it describes and marks invalid.
    'error' => null,
])

@php
    /*
     * FRM-06. An on/off setting that applies when its form is saved: a 36×20
     * track with a 16 knob, ink when on and gray-300 when off, the state in
     * words beside it (`on` / `off`) and a hint for each state under it.
     *
     * A real button with role="switch" and aria-checked, named by its label;
     * a disabled switch is really disabled, at 50%, and its hint says why.
     * The state is the component's own, exposed to wire:model and x-model
     * (x-modelable): wire:model="isActive". A switch that removes access
     * asks first when turned off; that is the screen's to do.
     *
     * `layout="row"` lays it out as a settings row: the label and the hint on
     * the left — the `note` slot beside the label, for a badge or a remark —
     * and the state in words and the switch on the right.
     */
    if (! in_array($layout, ['field', 'row'], true)) {
        throw new InvalidArgumentException("Unknown admin switch layout [{$layout}].");
    }

    $checked = (bool) $checked;
    $hasHint = $onHint !== null || $offHint !== null;
    $describedBy = implode(' ', array_filter([$hasHint ? $id.'-hint' : null, $error !== null ? $id.'-error' : null]));
@endphp

@if ($layout === 'row')
<div
    {{ $attributes->class(['rg-admin-switch-row']) }}
    x-data="{ checked: @js($checked) }"
    x-modelable="checked"
>
    <div class="rg-admin-switch-row__text">
        <div class="rg-admin-switch-row__head">
            <label for="{{ $id }}" class="rg-admin-switch-row__label">{{ $label }}</label>
            {{ $note ?? '' }}
        </div>
        @if ($hasHint)
            <p id="{{ $id }}-hint" class="rg-admin-switch-row__hint" x-text="checked ? @js($onHint ?? '') : @js($offHint ?? '')">{{ $checked ? $onHint : $offHint }}</p>
        @endif
    </div>
    <span class="rg-admin-switch-row__state" aria-hidden="true" x-text="checked ? @js($on) : @js($off)">{{ $checked ? $on : $off }}</span>
    <button
        type="button"
        id="{{ $id }}"
        role="switch"
        class="rg-admin-switch"
        aria-checked="{{ $checked ? 'true' : 'false' }}"
        x-bind:aria-checked="checked ? 'true' : 'false'"
        @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        @if ($error !== null) aria-invalid="true" @endif
        @disabled($disabled)
        x-on:click="checked = ! checked"
    >
        <span class="rg-admin-switch__knob" aria-hidden="true"></span>
    </button>
    @if ($error !== null)
        <p class="rg-admin-error" id="{{ $id }}-error">
            <x-admin.ui.icon name="circle-alert" :size="12" />
            {{ $error }}
        </p>
    @endif
</div>
@else

<div
    {{ $attributes->class(['rg-admin-field', 'rg-admin-switch-field']) }}
    x-data="{ checked: @js($checked) }"
    x-modelable="checked"
>
    <label for="{{ $id }}" class="rg-admin-label">{{ $label }}</label>

    <div class="rg-admin-switch-field__control">
        <button
            type="button"
            id="{{ $id }}"
            role="switch"
            class="rg-admin-switch"
            aria-checked="{{ $checked ? 'true' : 'false' }}"
            x-bind:aria-checked="checked ? 'true' : 'false'"
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
            @if ($error !== null) aria-invalid="true" @endif
            @disabled($disabled)
            x-on:click="checked = ! checked"
        >
            <span class="rg-admin-switch__knob" aria-hidden="true"></span>
        </button>
        <span class="rg-admin-switch-field__state" aria-hidden="true" x-text="checked ? @js($on) : @js($off)">{{ $checked ? $on : $off }}</span>
    </div>

    @if ($onHint !== null || $offHint !== null)
        <p id="{{ $id }}-hint" class="rg-admin-hint" x-text="checked ? @js($onHint ?? '') : @js($offHint ?? '')">{{ $checked ? $onHint : $offHint }}</p>
    @endif

    @if ($error !== null)
        <p class="rg-admin-error" id="{{ $id }}-error">
            <x-admin.ui.icon name="circle-alert" :size="12" />
            {{ $error }}
        </p>
    @endif
</div>
@endif
