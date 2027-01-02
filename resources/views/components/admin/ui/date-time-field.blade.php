@props([
    'label',
    'name' => null,
    'id' => null,
    'value' => '',
    'min' => null,
    'max' => null,
    'timezone' => null,
    'placeholder' => null,
    'hint' => null,
    'error' => null,
    'required' => null,
    'dateOnly' => false,
    'quickPicks' => null,
])

@php
    /*
     * A date and time, chosen in a calendar rather than typed: the prototype's
     * DateTimeField. A trigger with the moment and how far it is from now opens
     * a dialog with quick picks, a month — or, from its title, the months of a
     * year — the time in hours and five-minute steps with a few common times,
     * and the moment as it stands; Apply takes it, Cancel, Escape or a click
     * outside leave the value as it was.
     *
     * The value is the field's own text, Y-m-d\TH:i (or with seconds, kept
     * until the time is changed), a wall-clock moment in `timezone` — the
     * application's by default — as a datetime-local input holds one, and is
     * exposed to wire:model and x-model (x-modelable); min and max, in the same
     * form, bound what Apply takes. What is taken is the server's to validate.
     * A screen's own moments go before the usual quick picks, as `quick-picks`:
     * each a label and, in `at`, its moment in the value's form.
     *
     * With `date-only` it is a day and nothing more, as a date input holds one:
     * the value, min and max are Y-m-d, the trigger shows the day and how many
     * days it is from today — never in the due colour, a past day being as
     * ordinary as a coming one — and the dialog has no time, nor Apply and
     * Cancel: a day clicked, or a quick pick, is taken at once and the dialog
     * closes; Escape or a click outside leave the day as it was. Its quick
     * picks are the ones named in `quick-picks`, from the days below, so each
     * field offers those that make sense for it; a range of days is chosen in
     * the date range field (x-admin.ui.date-range-field) instead.
     *
     * The dialog opens under the trigger, or over it when only there is room
     * for all of it, within the window's bars and whatever panel around the
     * field clips what overflows it — a drawer's scrolling body.
     *
     * Keyboard: Enter, Space or Down on the trigger opens the dialog with focus
     * on the chosen day; the arrows move a day or a week, Home and End to the
     * week's ends, Page Up and Page Down a month (with Shift a year), Enter or
     * Space chooses; Escape closes back to the trigger.
     *
     * What it does is the admin script's (rgAdminDateTimeField,
     * resources/js/admin/date-time-field.js): the field passes it its data.
     */
    $id ??= 'rg-admin-field-'.\Illuminate\Support\Str::slug($name ?? $label);
    $timezone ??= (string) config('app.timezone');
    $dateOnly = (bool) $dateOnly;
    $placeholder ??= $dateOnly ? 'Choose a date' : 'Choose a date and time';

    // The days a date-only field may offer as quick picks, each counted from today in `timezone`.
    $dayPicks = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'tomorrow' => 'Tomorrow',
        'week-ago' => 'A week ago',
        'in-a-week' => 'In a week',
        'month-ago' => 'A month ago',
        'in-a-month' => 'In a month',
        'month-start' => 'Start of month',
        'month-end' => 'End of month',
    ];
    $quickPicks = $dateOnly
        ? array_map(fn (string $pick): array => ['key' => $pick, 'label' => $dayPicks[$pick] ?? throw new \InvalidArgumentException("No quick pick named {$pick}.")], $quickPicks ?? ['today', 'yesterday', 'tomorrow', 'week-ago', 'month-start'])
        : array_map(fn (array $pick): array => ['label' => $pick['label'], 'at' => $pick['at']], $quickPicks ?? []);

    $parse = function (?string $text) use ($timezone, $dateOnly): ?\Carbon\CarbonImmutable {
        foreach ($dateOnly ? ['Y-m-d'] : ['Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
            try {
                $at = \Carbon\CarbonImmutable::createFromFormat('!'.$format, (string) $text, $timezone);
            } catch (\Carbon\Exceptions\InvalidFormatException) {
                continue;
            }

            if ($at !== null && $at->format($format) === $text) {
                return $at;
            }
        }

        return null;
    };

    // The trigger as the browser draws it, so it reads the same before the script runs.
    $now = \Carbon\CarbonImmutable::now($timezone);
    $chosen = $parse($value);
    $long = fn (\Carbon\CarbonImmutable $at): string => $at->format($dateOnly ? 'D d M Y' : ($at->second === 0 ? 'D d M Y · H:i' : 'D d M Y · H:i:s'));
    // Wall-clock seconds, as the browser counts them: a day is always 24 hours.
    $wall = fn (\Carbon\CarbonImmutable $at): int => \Carbon\CarbonImmutable::parse($at->format('Y-m-d H:i:s'), 'UTC')->getTimestamp();
    // The calendar day alone, counted the same way: a day whose midnight daylight saving skips starts at 01:00.
    $day = fn (\Carbon\CarbonImmutable $at): int => \Carbon\CarbonImmutable::parse($at->format('Y-m-d'), 'UTC')->getTimestamp();
    $relative = null;

    if ($chosen !== null && $dateOnly) {
        $days = intdiv($day($chosen) - $day($now), 86400);
        $count = fn (int $number, string $unit): string => $number.' '.$unit.($number === 1 ? '' : 's');
        $span = match (true) {
            abs($days) < 60 => $count(abs($days), 'day'),
            abs($days) < 730 => $count((int) round(abs($days) / 30.4375), 'month'),
            default => $count((int) round(abs($days) / 365.25), 'year'),
        };
        $relative = ['text' => match (true) {
            $days === 0 => 'Today',
            $days === 1 => 'Tomorrow',
            $days === -1 => 'Yesterday',
            $days > 0 => "in {$span}",
            default => "{$span} ago",
        }, 'past' => false];
    } elseif ($chosen !== null) {
        $seconds = $wall($chosen) - $wall($now);
        $minutes = (int) round(abs($seconds) / 60);
        $days = (int) round($minutes / 1440);
        $count = fn (int $number, string $unit): string => $number.' '.$unit.($number === 1 ? '' : 's');
        $span = match (true) {
            $minutes < 60 => "{$minutes} min",
            $minutes < 1440 => ((int) round($minutes / 60)).' h',
            $days < 60 => $count($days, 'day'),
            $days < 730 => $count((int) round($days / 30.4375), 'month'),
            default => $count((int) round($days / 365.25), 'year'),
        };
        $relative = match (true) {
            abs($seconds) < 60 => ['text' => 'Now', 'past' => false],
            $seconds < 0 => ['text' => "{$span} ago · in the past", 'past' => true],
            default => ['text' => "in {$span}", 'past' => false],
        };
    }

    $describedBy = collect([
        $attributes->get('aria-describedby'),
        $error !== null ? "{$id}-error" : ($hint !== null ? "{$id}-hint" : null),
    ])->reject(fn (mixed $id): bool => $id === null || $id === '')->implode(' ');

    $weekdays = ['Monday' => 'Mo', 'Tuesday' => 'Tu', 'Wednesday' => 'We', 'Thursday' => 'Th', 'Friday' => 'Fr', 'Saturday' => 'Sa', 'Sunday' => 'Su'];
    $times = ['09:00', '12:00', '14:00', '18:00', '21:00'];
@endphp

<div
    {{ $attributes->except(['aria-describedby'])->class(['rg-admin-field', 'rg-admin-date-time', 'rg-admin-date-time--date' => $dateOnly]) }}
    data-now="{{ $now->format('Y-m-d\TH:i:s') }}"
    x-data="rgAdminDateTimeField({
        value: @js((string) $value),
        min: @js($min),
        max: @js($max),
        dateOnly: @js($dateOnly),
        quickPicks: @js($quickPicks),
    })"
    x-modelable="value"
    x-on:click.outside="close(false)"
    x-on:focusout="if (open && $event.relatedTarget && ! $root.contains($event.relatedTarget)) close(false)"
    x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); close(true) }"
>
    <div class="rg-admin-field__head">
        <label for="{{ $id }}" id="{{ $id }}-label" class="rg-admin-label">{{ $label }}</label>
        @if ($required === true)
            <span class="rg-admin-field__tag rg-admin-field__tag--required">Required</span>
        @elseif ($required === false)
            <span class="rg-admin-field__tag">Optional</span>
        @endif
    </div>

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
                    @class(['rg-admin-date-time__value', 'rg-admin-date-time__value--empty' => $chosen === null])
                    x-bind:class="{ 'rg-admin-date-time__value--empty': chosen === null }"
                    x-text="chosen === null ? @js($placeholder) : long(chosen)"
                >{{ $chosen !== null ? $long($chosen) : $placeholder }}</span>
                <span
                    @class(['rg-admin-date-time__relative', 'rg-admin-date-time__relative--past' => $relative['past'] ?? false])
                    x-bind:class="{ 'rg-admin-date-time__relative--past': chosen !== null && relative(chosen).past }"
                    x-show="chosen !== null"
                    x-text="chosen === null ? '' : relative(chosen).text"
                    @if ($chosen === null) style="display: none" @endif
                >{{ $relative['text'] ?? '' }}</span>
            </span>
            <x-admin.ui.icon name="chevron-down" :size="16" class="rg-admin-date-time__chevron" />
        </button>

        {{-- Drawn by the script alone: the server's markup of it never changes. --}}
        <div
            id="{{ $id }}-dialog"
            role="dialog"
            aria-labelledby="{{ $id }}-label"
            class="rg-admin-date-time__popover"
            x-ref="dialog"
            wire:ignore
            x-cloak
            x-show="open"
            {{-- A press anywhere in the dialog keeps the focus where it is, so the dialog stays open. --}}
            x-on:mousedown="$event.preventDefault()"
        >
            <div class="rg-admin-date-time__presets" role="group" aria-label="Quick picks">
                <template x-for="preset in presets()" :key="preset.label">
                    <button
                        type="button"
                        class="rg-admin-date-time__preset"
                        x-bind:aria-pressed="draft === preset.moment ? 'true' : 'false'"
                        x-bind:disabled="! allowed(preset.moment)"
                        x-on:click="choose(preset.moment)"
                    >
                        <span x-text="preset.label"></span>
                        <x-admin.ui.icon name="check" :size="14" class="rg-admin-date-time__preset-check" />
                    </button>
                </template>
            </div>

            <div class="rg-admin-date-time__main">
                <div class="rg-admin-date-time__calendar">
                    <div class="rg-admin-date-time__nav">
                        <x-admin.ui.icon-button
                            icon="chevron-left"
                            label="Previous month"
                            variant="ghost"
                            size="sm"
                            x-bind:aria-label="choosing === 'days' ? 'Previous month' : 'Previous year'"
                            x-bind:title="choosing === 'days' ? 'Previous month' : 'Previous year'"
                            x-bind:disabled="! canStep(-1)"
                            x-on:click="step(-1)"
                        />
                        <button
                            type="button"
                            id="{{ $id }}-title"
                            class="rg-admin-date-time__title"
                            x-bind:aria-expanded="choosing === 'months' ? 'true' : 'false'"
                            x-bind:aria-label="choosing === 'days' ? `${title}, choose another month or year` : `${title}, back to the days`"
                            x-on:click="toggleMonths()"
                        >
                            <span aria-live="polite" x-text="title"></span>
                            <x-admin.ui.icon name="chevron-down" :size="14" class="rg-admin-date-time__title-chevron" />
                        </button>
                        <x-admin.ui.icon-button
                            icon="chevron-right"
                            label="Next month"
                            variant="ghost"
                            size="sm"
                            x-bind:aria-label="choosing === 'days' ? 'Next month' : 'Next year'"
                            x-bind:title="choosing === 'days' ? 'Next month' : 'Next year'"
                            x-bind:disabled="! canStep(1)"
                            x-on:click="step(1)"
                        />
                    </div>

                    <div role="grid" class="rg-admin-date-time__grid" aria-labelledby="{{ $id }}-title" x-ref="grid" x-show="choosing === 'days'" x-on:keydown="moveFocus($event)">
                        <div role="row" class="rg-admin-date-time__week">
                            @foreach ($weekdays as $weekday => $short)
                                <span role="columnheader" class="rg-admin-date-time__weekday" aria-label="{{ $weekday }}">{{ $short }}</span>
                            @endforeach
                        </div>
                        <template x-for="(week, row) in weeks()" :key="row">
                            <div role="row" class="rg-admin-date-time__week">
                                <template x-for="(day, column) in week" :key="column">
                                    <div role="gridcell" class="rg-admin-date-time__cell" x-bind:aria-selected="day !== null && isChosen(day) ? 'true' : 'false'">
                                        <template x-if="day !== null">
                                            <button
                                                type="button"
                                                class="rg-admin-date-time__day"
                                                x-bind:data-day="day"
                                                x-bind:tabindex="day === focusTarget() ? 0 : -1"
                                                x-bind:aria-label="dayLabel(day)"
                                                x-bind:aria-current="isToday(day) ? 'date' : false"
                                                x-bind:disabled="! dayAllowed(day)"
                                                x-bind:class="{
                                                    'rg-admin-date-time__day--chosen': isChosen(day),
                                                    'rg-admin-date-time__day--today': isToday(day),
                                                    'rg-admin-date-time__day--past': day < dayOf(now()),
                                                }"
                                                x-on:click="pickDay(day)"
                                                x-text="new Date(day).getUTCDate()"
                                            ></button>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>

                    <div class="rg-admin-date-time__months" role="group" x-bind:aria-label="`Months of ${view.year}`" x-show="choosing === 'months'">
                        <template x-for="(name, month) in months" :key="month">
                            <button
                                type="button"
                                class="rg-admin-date-time__month"
                                x-bind:aria-label="`${name} ${view.year}`"
                                x-bind:aria-pressed="month === view.month ? 'true' : 'false'"
                                x-bind:disabled="! monthAllowed(view.year, month)"
                                x-on:click="chooseMonth(month)"
                                x-text="name.slice(0, 3)"
                            ></button>
                        </template>
                    </div>
                </div>

                @unless ($dateOnly)
                <div class="rg-admin-date-time__time" role="group" aria-label="Time">
                    <div class="rg-admin-date-time__clock">
                        <span class="rg-admin-date-time__time-label" aria-hidden="true">Time</span>
                        <x-admin.ui.icon-button icon="minus" label="Hour earlier" variant="ghost" size="sm" x-on:click="stepHour(-1)" />
                        <span class="rg-admin-date-time__digits" x-text="pad(hour)">00</span>
                        <x-admin.ui.icon-button icon="plus" label="Hour later" variant="ghost" size="sm" x-on:click="stepHour(1)" />
                        <span class="rg-admin-date-time__digits" aria-hidden="true">:</span>
                        <x-admin.ui.icon-button icon="minus" label="5 minutes earlier" variant="ghost" size="sm" x-on:click="stepMinute(-1)" />
                        <span class="rg-admin-date-time__digits" x-text="pad(minute)">00</span>
                        <x-admin.ui.icon-button icon="plus" label="5 minutes later" variant="ghost" size="sm" x-on:click="stepMinute(1)" />
                    </div>
                    <div class="rg-admin-date-time__times">
                        @foreach ($times as $time)
                            @php([$hour, $minute] = array_map(intval(...), explode(':', $time)))
                            <button
                                type="button"
                                class="rg-admin-date-time__chip"
                                aria-pressed="false"
                                x-bind:aria-pressed="isTime({{ $hour }}, {{ $minute }}) ? 'true' : 'false'"
                                x-on:click="setTime({{ $hour }}, {{ $minute }})"
                            >{{ $time }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="rg-admin-date-time__footer">
                    <p
                        class="rg-admin-date-time__summary"
                        aria-live="polite"
                        x-bind:class="{
                            'rg-admin-date-time__summary--past': draft !== null && allowed(draft) && relative(draft).past,
                            'rg-admin-date-time__summary--invalid': draft !== null && ! allowed(draft),
                        }"
                        x-text="summary"
                    ></p>
                    <div class="rg-admin-date-time__actions">
                        <x-admin.ui.button size="sm" x-on:click="close(true)">Cancel</x-admin.ui.button>
                        <x-admin.ui.button size="sm" variant="primary" x-bind:disabled="draft === null || ! allowed(draft)" x-on:click="apply()">Apply</x-admin.ui.button>
                    </div>
                </div>
                @endunless
            </div>
        </div>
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
