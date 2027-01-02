@props([
    'label',
    'id',
    'value' => null,
    'min' => null,
    'max' => null,
    'hint' => null,
    'error' => null,
    'range' => null,
    'unit' => null,
    // Read-only where nothing may be changed: the field and both buttons.
    'disabled' => false,
    'hideLabel' => false,
])

@php
    /*
     * FRM-05. A whole number with a minus and a plus: 40 high, 132 wide, the
     * buttons 36 wide and named after the field (“Decrease sort order”). The
     * number is typed straight in: focusing it selects it, so what is typed
     * replaces it, and ↑ and ↓ step it as the buttons do. A step starts from
     * what the field holds, stays within min and max, and tells the input it
     * changed, so wire:model or x-model sees a step as it sees typing.
     * Attributes go to the input (wire:model="sortOrder"); a whole number
     * typed is the server's to validate; a field that sends its number itself
     * instead is marked data-rg-drawn, to show what the server then draws
     * (resources/js/admin/drawn-fields.js). Anything else — the field emptied to
     * type another number, a sign alone — is never told to wire:model, which
     * would unset an `int` property: the field waits for a number, and left
     * without one gets back the last number it held.
     *
     * Optional: `range`, the bounds said at the right of the label (“0–40”),
     * and `unit`, what the number counts, after the control (“comments”) —
     * a slot instead where the unit follows the number, its attributes going
     * to it (x-text="… ? 'No limit' : 'a day'"). `hide-label` keeps the label
     * for assistive technology only, where a column header or a settings
     * row says it on screen; an `aria-describedby` given joins the field's
     * own hint or error.
     *
     * What it does is the admin script's (rgAdminNumberStepper,
     * resources/js/admin/number-stepper.js): the stepper passes it its min
     * and max.
     */
    $describedBy = collect([
        $attributes->get('aria-describedby'),
        $error !== null ? "{$id}-error" : ($hint !== null ? "{$id}-hint" : null),
    ])->reject(fn (mixed $part): bool => $part === null || $part === '')->implode(' ');
    $name = \Illuminate\Support\Str::lower($label);
    $unitAttributes = $unit instanceof \Illuminate\View\ComponentSlot ? $unit->attributes : new \Illuminate\View\ComponentAttributeBag;
@endphp

<div class="rg-admin-field rg-admin-stepper-field">
    @if ($range !== null && ! $hideLabel)
        <div class="rg-admin-stepper-field__head">
            <label for="{{ $id }}" class="rg-admin-label">{{ $label }}</label>
            <span class="rg-admin-stepper-field__range">{{ $range }}</span>
        </div>
    @else
        <label for="{{ $id }}" @class(['rg-admin-label', 'rg-admin-sr-only' => $hideLabel])>{{ $label }}</label>
    @endif

    <div class="rg-admin-stepper-field__row">
        <div
            @class(['rg-admin-stepper', 'rg-admin-stepper--invalid' => $error !== null])
            x-data="rgAdminNumberStepper({ min: @js($min), max: @js($max) })"
        >
            <button type="button" class="rg-admin-stepper__button" aria-label="Decrease {{ $name }}" title="Decrease {{ $name }}" x-on:click="step(-1)" @disabled($disabled)>
                <x-admin.ui.icon name="minus" :size="14" />
            </button>
            <input
                id="{{ $id }}"
                @disabled($disabled)
                type="text"
                inputmode="numeric"
                value="{{ $value }}"
                class="rg-admin-stepper__control"
                autocomplete="off"
                title="Type a number, or step it with − and + or the arrow keys"
                x-ref="input"
                x-on:focus="$el.select(); justFocused = true; committed = $el.value; if (whole($el.value)) kept = $el.value"
                x-on:mouseup="if (justFocused) $event.preventDefault(); justFocused = false"
                x-on:blur="justFocused = false; if (! whole($el.value)) restore($el)"
                {{-- At the input, these run before wire:model's own listeners, so a field that holds no number tells it nothing. --}}
                x-on:input.capture="if (whole($el.value)) { kept = $el.value } else { $event.stopImmediatePropagation() }"
                {{-- A number typed, then something else: the field goes back to the number, and a change-only listener, which heard neither, is told it. --}}
                x-on:change.capture="if (! whole($el.value)) { $event.stopImmediatePropagation(); restore($el); if ($el.value !== committed) $el.dispatchEvent(new Event('change', { bubbles: true })) } else { committed = $el.value }"
                {{-- Given the number the server drew (data-rg-drawn): that is the one to go back to. --}}
                x-on:rg-drawn="kept = committed = $el.value"
                x-on:keydown.arrow-up.prevent="step(1)"
                x-on:keydown.arrow-down.prevent="step(-1)"
                @if ($error !== null) aria-invalid="true" @endif
                @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                {{ $attributes->except('aria-describedby') }}
            />
            <button type="button" class="rg-admin-stepper__button" aria-label="Increase {{ $name }}" title="Increase {{ $name }}" x-on:click="step(1)" @disabled($disabled)>
                <x-admin.ui.icon name="plus" :size="14" />
            </button>
        </div>
        @if ($unit !== null)
            <span {{ $unitAttributes->class(['rg-admin-stepper-field__unit']) }}>{{ $unit }}</span>
        @endif
    </div>

    @if ($error !== null)
        <p id="{{ $id }}-error" class="rg-admin-error">
            <x-admin.ui.icon name="circle-alert" :size="12" />
            {{ $error }}
        </p>
    @elseif ($hint !== null)
        <p id="{{ $id }}-hint" class="rg-admin-hint">{{ $hint }}</p>
    @endif
</div>
