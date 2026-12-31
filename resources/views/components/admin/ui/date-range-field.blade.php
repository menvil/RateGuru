@props([
    'label',
    'id' => null,
    'from' => '',
    'to' => '',
    'min' => null,
    'max' => null,
    'most' => null,
    'openEnd' => false,
    'inline' => false,
    'fromModel' => null,
    'toModel' => null,
    'timezone' => null,
    'placeholder' => null,
    'hint' => null,
    'error' => null,
    'required' => null,
])

@php
    /*
     * A range of whole days, chosen as a booking site has it: one calendar —
     * two months side by side where there is room for them, one where there
     * isn't. The first day clicked starts the range, the next ends it, and a
     * day before the start starts it again from there. While only the start
     * is chosen, the days from it to the one under the pointer or the focus
     * are lightly filled; a range chosen shows its two ends filled and the
     * days between lightly. Choosing the end takes the range at once — there
     * is no Apply, no Cancel and nothing to clear — and Escape or a click
     * outside leave what was taken before.
     *
     * The values are days, Y-m-d: `from` and `to`. `min` and `max` bound the
     * days that may be chosen, and `most` how many days a range may hold at a
     * time: while the end is being chosen, the days past it can't end the
     * range, and the calendar says so. With `from-model` and `to-model` each
     * is bound to a Livewire property as wire:model binds one, deferred to
     * the next request; every range taken is also announced with the
     * `rg-admin-range-chosen` event, its detail { from, to }.
     *
     * `open-end`: the end may be left open, as a price that runs until it is
     * changed. The start is taken the moment it is clicked, the end emptied;
     * closing then keeps a range with no end, and No end empties the end of a
     * range that has one.
     *
     * `inline`: the calendar alone, drawn where it stands — in a panel of its
     * own, as the period picker's — with nothing to open or close; Escape or
     * a click outside it drop a start chosen without an end. Otherwise a
     * trigger with the range and how many days it holds opens the calendar
     * under it, or over it when only there is room for all of it, within the
     * window's bars and whatever panel around the field clips what overflows
     * — a drawer's scrolling body — as the date field places its dialog.
     *
     * The month grids are the date field's own parts (rg-admin-date-time__*),
     * so the two calendars look alike.
     *
     * What it does is the admin script's (rgAdminDateRangeField,
     * resources/js/admin/date-range-field.js): the field passes it its data,
     * and the names of the Livewire properties it is bound to.
     *
     * Keyboard: Enter, Space or Down on the trigger opens the calendar on the
     * range's start; the arrows move a day or a week, Home and End to the
     * week's ends, Page Up and Page Down a month (with Shift a year), Enter or
     * Space chooses the day; Escape closes back to the trigger.
     */
    $id ??= 'rg-admin-field-'.\Illuminate\Support\Str::slug($label);
    $timezone ??= (string) config('app.timezone');
    $openEnd = (bool) $openEnd;
    $inline = (bool) $inline;
    $most = $most === null ? null : (int) $most;
    $placeholder ??= $openEnd ? 'Choose the first day' : 'Choose the days';

    $day = function (mixed $text): ?\Carbon\CarbonImmutable {
        try {
            $at = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', (string) $text, 'UTC');
        } catch (\Carbon\Exceptions\InvalidFormatException) {
            return null;
        }

        return $at !== null && $at->format('Y-m-d') === $text ? $at : null;
    };

    // The trigger as the browser draws it, so it reads the same before the script runs.
    $first = $day($from);
    $last = $first !== null ? $day($to) : null;
    $last = $last !== null && $last->greaterThanOrEqualTo($first) ? $last : null;
    $long = fn (\Carbon\CarbonImmutable $at): string => $at->format('d M Y');
    $shown = match (true) {
        $first === null => $placeholder,
        $last === null => 'From '.$long($first).($openEnd ? ' · no end' : ''),
        $first->equalTo($last) => $long($last),
        default => $first->format($first->year === $last->year ? 'd M' : 'd M Y').' — '.$long($last),
    };
    $length = $last !== null ? (int) $first->diffInDays($last) + 1 : null;
    $lengthText = $length === null ? '' : $length.' '.($length === 1 ? 'day' : 'days');

    $describedBy = collect([
        $attributes->get('aria-describedby'),
        $error !== null ? "{$id}-error" : ($hint !== null ? "{$id}-hint" : null),
    ])->reject(fn (mixed $id): bool => $id === null || $id === '')->implode(' ');

    $weekdays = ['Monday' => 'Mo', 'Tuesday' => 'Tu', 'Wednesday' => 'We', 'Thursday' => 'Th', 'Friday' => 'Fr', 'Saturday' => 'Sa', 'Sunday' => 'Su'];
@endphp

<div
    {{ $attributes->except(['aria-describedby'])->class(['rg-admin-field' => ! $inline, 'rg-admin-date-range', 'rg-admin-date-range--inline' => $inline]) }}
    data-now="{{ \Carbon\CarbonImmutable::now($timezone)->format('Y-m-d\TH:i:s') }}"
    @if ($inline) role="group" aria-label="{{ $label }}" @endif
    x-data="rgAdminDateRangeField({
        {{-- Bound to Livewire, the property is the value: the field passes its name alone. --}}
        from: @js($fromModel === null ? (string) $from : null),
        to: @js($toModel === null ? (string) $to : null),
        fromModel: @js($fromModel),
        toModel: @js($toModel),
        min: @js($min),
        max: @js($max),
        most: @js($most),
        openEnd: @js($openEnd),
        inline: @js($inline),
        placeholder: @js($placeholder),
    })"
    @if ($inline)
        x-on:click.outside="reset()"
        x-on:keydown.escape="reset()"
    @else
        x-on:click.outside="close(false)"
        x-on:focusout="if (open && $event.relatedTarget && ! $root.contains($event.relatedTarget)) close(false)"
        x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); close(true) }"
    @endif
>
    @unless ($inline)
        <div class="rg-admin-field__head">
            <label for="{{ $id }}" id="{{ $id }}-label" class="rg-admin-label">{{ $label }}</label>
            @if ($required === true)
                <span class="rg-admin-field__tag rg-admin-field__tag--required">Required</span>
            @elseif ($required === false)
                <span class="rg-admin-field__tag">Optional</span>
            @endif
        </div>
    @endunless

    {{-- The trigger and the calendar hanging from it; drawn in place, the calendar alone. --}}
    @unless ($inline)
        <div class="rg-admin-date-time__control">
            <button
                type="button"
                id="{{ $id }}"
                @class(['rg-admin-date-time__trigger', 'rg-admin-date-time__trigger--invalid' => $error !== null])
                aria-haspopup="dialog"
                aria-expanded="false"
                aria-controls="{{ $id }}-dialog"
                aria-labelledby="{{ $id }}-label {{ $id }}-value"
                @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
                x-ref="trigger"
                x-bind:aria-expanded="open ? 'true' : 'false'"
                x-on:click="open ? close(true) : show()"
                x-on:keydown.arrow-down.prevent="if (! open) show()"
            >
                <x-admin.ui.icon name="calendar" :size="16" class="rg-admin-date-time__icon" />
                <span id="{{ $id }}-value" class="rg-admin-date-time__text">
                    <span
                        @class(['rg-admin-date-time__value', 'rg-admin-date-time__value--empty' => $first === null])
                        x-bind:class="{ 'rg-admin-date-time__value--empty': takenStart === null }"
                        x-text="shown"
                    >{{ $shown }}</span>
                    <span
                        class="rg-admin-date-time__relative"
                        x-show="shownLength !== ''"
                        x-text="shownLength"
                        @if ($lengthText === '') style="display: none" @endif
                    >{{ $lengthText }}</span>
                </span>
                <x-admin.ui.icon name="chevron-down" :size="16" class="rg-admin-date-time__chevron" />
            </button>
    @endunless

        {{-- Drawn by the script alone: the server's markup of it never changes. --}}
        <div
            @if ($inline)
                class="rg-admin-date-range__body"
            @else
                id="{{ $id }}-dialog"
                role="dialog"
                aria-labelledby="{{ $id }}-label"
                class="rg-admin-date-time__popover rg-admin-date-range__popover rg-admin-date-range__body"
                x-bind:class="{ 'rg-admin-date-range__popover--pair': count === 2 }"
                x-ref="dialog"
                x-cloak
                x-show="open"
                {{-- A press anywhere in the calendar keeps the focus where it is, so it stays open. --}}
                x-on:mousedown="$event.preventDefault()"
            @endif
            wire:ignore
        >
            <div class="rg-admin-date-range__months" x-ref="months" x-on:mouseleave="pointer = null">
                <template x-for="(month, index) in visible()" :key="index">
                    <div class="rg-admin-date-range__month">
                        <div class="rg-admin-date-time__nav">
                            <span class="rg-admin-date-range__step">
                                <x-admin.ui.icon-button icon="chevron-left" label="Previous month" variant="ghost" size="sm" x-show="index === 0" x-bind:disabled="! canStep(-1)" x-on:click="step(-1)" />
                            </span>
                            <span class="rg-admin-date-range__title" x-bind:id="'{{ $id }}-month-' + index" x-text="`${months[month.month]} ${month.year}`"></span>
                            <span class="rg-admin-date-range__step">
                                <x-admin.ui.icon-button icon="chevron-right" label="Next month" variant="ghost" size="sm" x-show="index === count - 1" x-bind:disabled="! canStep(1)" x-on:click="step(1)" />
                            </span>
                        </div>

                        <div role="grid" class="rg-admin-date-time__grid" x-bind:aria-labelledby="'{{ $id }}-month-' + index" x-on:keydown="moveFocus($event)">
                            <div role="row" class="rg-admin-date-time__week">
                                @foreach ($weekdays as $weekday => $short)
                                    <span role="columnheader" class="rg-admin-date-time__weekday" aria-label="{{ $weekday }}">{{ $short }}</span>
                                @endforeach
                            </div>
                            <template x-for="(week, row) in weeks(month)" :key="row">
                                <div role="row" class="rg-admin-date-time__week">
                                    <template x-for="(day, column) in week" :key="column">
                                        <div role="gridcell" class="rg-admin-date-time__cell" x-bind:aria-selected="day !== null && (isEdge(day) || (end !== null && isBetween(day))) ? 'true' : 'false'">
                                            <template x-if="day !== null">
                                                <button
                                                    type="button"
                                                    class="rg-admin-date-time__day"
                                                    x-bind:data-day="day"
                                                    x-bind:tabindex="day === focusTarget() ? 0 : -1"
                                                    x-bind:aria-label="dayLabel(day)"
                                                    x-bind:aria-current="isToday(day) ? 'date' : false"
                                                    x-bind:disabled="! reachable(day)"
                                                    x-bind:class="{
                                                        'rg-admin-date-time__day--today': isToday(day),
                                                        'rg-admin-date-range__day--edge': isEdge(day),
                                                        'rg-admin-date-range__day--between': isBetween(day),
                                                        'rg-admin-date-range__day--reach': isReach(day),
                                                    }"
                                                    x-on:mouseenter="pointer = day"
                                                    x-on:focus="pointer = day"
                                                    x-on:click="pick(day)"
                                                    x-text="new Date(day).getUTCDate()"
                                                ></button>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>

            <div class="rg-admin-date-range__foot">
                <p class="rg-admin-date-range__status" aria-live="polite" x-text="status"></p>
                @if ($most !== null)
                    <span class="rg-admin-date-range__limit">Up to {{ $most }} days at a time</span>
                @endif
                @if ($openEnd)
                    <x-admin.ui.button size="sm" variant="ghost" class="rg-admin-date-range__no-end" x-show="end !== null" x-on:click="noEnd()">No end</x-admin.ui.button>
                @endif
            </div>
        </div>
    @unless ($inline)
        </div>

        @if ($error !== null)
            <p id="{{ $id }}-error" class="rg-admin-error">
                <x-admin.ui.icon name="circle-alert" :size="12" />
                {{ $error }}
            </p>
        @elseif ($hint !== null)
            <p id="{{ $id }}-hint" class="rg-admin-hint">{{ $hint }}</p>
        @endif
    @endunless
</div>
