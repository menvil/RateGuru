import {
    DAY_LENGTH,
    MONTHS,
    WEEKDAYS,
    dayOf,
    daysAway,
    daysIn,
    formatDay,
    momentAway,
    monthAllowed,
    monthWeeks,
    pad,
    parseDay,
    parseMoment,
    placeDialog,
    shiftMonths,
    stamp,
    yearAllowed,
} from './calendar.js';

// The quick picks a date-only field may offer, each a day counted from today.
export function dayPicks(today) {
    const date = new Date(today);
    const first = (by) => Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + by, 1);
    const at = (days) => today + days * DAY_LENGTH;

    return {
        today,
        yesterday: at(-1),
        tomorrow: at(1),
        'week-ago': at(-7),
        'in-a-week': at(7),
        'month-ago': shiftMonths(today, -1),
        'in-a-month': shiftMonths(today, 1),
        'month-start': first(0),
        'month-end': first(1) - DAY_LENGTH,
    };
}

// The quick picks of a field with a time, from the moment it is now.
export function momentPicks(now) {
    const today = dayOf(now);
    const at = (days, hour) => today + days * DAY_LENGTH + hour * 3_600_000;

    return [
        { label: 'Now', moment: now - (((now % 60_000) + 60_000) % 60_000) },
        { label: 'Today 18:00', moment: at(0, 18) },
        { label: 'Tomorrow 09:00', moment: at(1, 9) },
        { label: 'In 2 days', moment: at(2, 14) },
        { label: 'A week ago', moment: at(-7, 14) },
        { label: 'A month ago', moment: shiftMonths(today, -1) + 14 * 3_600_000 },
    ];
}

// The minute five minutes on from `minute`, or back: on to the next multiple of five, back to the last one before it.
export const fiveMinutesOn = (minute, by) => (by > 0 ? minute - (minute % 5) + 5 : (minute % 5 !== 0 ? minute - (minute % 5) : minute - 5));

// A moment as the trigger and the summary read it: "Mon 26 Oct 2026 · 14:00", or the day alone.
export function longMoment(at, dateOnly) {
    const date = new Date(at);
    const seconds = date.getUTCSeconds() !== 0 ? `:${pad(date.getUTCSeconds())}` : '';
    const day = `${WEEKDAYS[date.getUTCDay()].slice(0, 3)} ${pad(date.getUTCDate())} ${MONTHS[date.getUTCMonth()].slice(0, 3)} ${date.getUTCFullYear()}`;

    return dateOnly ? day : `${day} · ${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}${seconds}`;
}

/*
 * The date and time field (x-admin.ui.date-time-field): a trigger over a dialog with quick picks, a month — or the
 * months of a year — and the time; Apply takes the moment chosen. A date-only field takes a day the moment it is
 * clicked. `value` is the field's text, exposed to wire:model and x-model by the field's x-modelable; the field
 * passes value, min, max, dateOnly and quickPicks — the days a date-only field offers, or a field with a time's own
 * moments, offered before the usual ones — and the moment the server drew it in its data-now.
 */
export function dateTimeField(config) {
    return {
        value: config.value,
        min: config.min,
        max: config.max,
        dateOnly: config.dateOnly,
        quickPicks: config.quickPicks,
        minimum: null,
        maximum: null,
        serverNow: null,
        loadedAt: Date.now(),
        tick: Date.now(),
        timer: null,
        open: false,
        draft: null,
        focused: null,
        view: { year: 1970, month: 0 },
        choosing: 'days',
        dayLength: DAY_LENGTH,
        weekdays: WEEKDAYS,
        months: MONTHS,
        init() {
            this.serverNow = this.parseMoment(this.$root.dataset.now);
            this.minimum = this.parse(this.min);
            this.maximum = this.parse(this.max);
            // How far the moment is from now, kept current while the page is open.
            this.timer = setInterval(() => this.tick = Date.now(), 30000);
            // A day's button shows another day once the month turns: the focus follows to the one Tab reaches.
            this.$watch('view', () => {
                if (this.$refs.grid.contains(document.activeElement)) {
                    this.$nextTick(() => this.focusDay());
                }
            });
        },
        destroy() {
            clearInterval(this.timer);
        },
        pad,
        // A date-only field's moments are the starts of its days.
        parse(text) {
            return this.dateOnly ? parseDay(text) : parseMoment(text);
        },
        parseMoment,
        parseDay,
        format(at, seconds = false) {
            return this.dateOnly ? formatDay(at) : stamp(at, seconds);
        },
        stamp,
        long(at) {
            return longMoment(at, this.dateOnly);
        },
        now() {
            return this.serverNow + (this.tick - this.loadedAt);
        },
        relative(at) {
            if (this.dateOnly) {
                return { text: daysAway(Math.round((dayOf(at) - dayOf(this.now())) / DAY_LENGTH)), past: false };
            }

            return momentAway(at, this.now());
        },
        daysAway,
        get chosen() {
            return this.parse(this.value);
        },
        allowed(at) {
            return (this.minimum === null || at >= this.minimum) && (this.maximum === null || at <= this.maximum);
        },
        clamp(at) {
            return Math.min(this.maximum ?? Infinity, Math.max(this.minimum ?? -Infinity, at));
        },
        dayOf,
        daysIn,
        dayAllowed(day) {
            return (this.minimum === null || day + DAY_LENGTH > this.minimum) && (this.maximum === null || day <= this.maximum);
        },
        monthAllowed(year, month) {
            return monthAllowed(year, month, this.minimum, this.maximum);
        },
        yearAllowed(year) {
            return yearAllowed(year, this.minimum, this.maximum);
        },
        shiftMonths,
        presets() {
            const now = this.now();

            if (this.dateOnly) {
                const days = dayPicks(dayOf(now));

                return this.quickPicks.map((pick) => ({ label: pick.label, moment: days[pick.key] }));
            }

            return [...this.quickPicks.map((pick) => ({ label: pick.label, moment: parseMoment(pick.at) })), ...momentPicks(now)];
        },
        weeks() {
            return monthWeeks(this.view.year, this.view.month);
        },
        inView(day) {
            const date = new Date(day);

            return date.getUTCFullYear() === this.view.year && date.getUTCMonth() === this.view.month;
        },
        // The one day of the month the Tab key reaches: the one last moved to, the chosen one, or the first that can
        // be chosen.
        focusTarget() {
            for (const day of [this.focused, this.draft === null ? null : dayOf(this.draft)]) {
                if (day !== null && this.inView(day) && this.dayAllowed(day)) {
                    return day;
                }
            }

            return this.weeks().flat().find((day) => day !== null && this.dayAllowed(day)) ?? null;
        },
        isChosen(day) {
            return this.draft !== null && dayOf(this.draft) === day;
        },
        isToday(day) {
            return dayOf(this.now()) === day;
        },
        dayLabel(day) {
            const date = new Date(day);

            return `${WEEKDAYS[date.getUTCDay()]} ${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]} ${date.getUTCFullYear()}${this.isToday(day) ? ', today' : ''}`;
        },
        get title() {
            return this.choosing === 'days' ? `${MONTHS[this.view.month]} ${this.view.year}` : String(this.view.year);
        },
        canStep(by) {
            if (this.choosing === 'months') {
                return this.yearAllowed(this.view.year + by);
            }

            const date = new Date(Date.UTC(this.view.year, this.view.month + by, 1));

            return this.monthAllowed(date.getUTCFullYear(), date.getUTCMonth());
        },
        step(by) {
            const date = new Date(Date.UTC(this.view.year + (this.choosing === 'months' ? by : 0), this.view.month + (this.choosing === 'days' ? by : 0), 1));

            this.view = { year: date.getUTCFullYear(), month: date.getUTCMonth() };
        },
        toggleMonths() {
            this.choosing = this.choosing === 'days' ? 'months' : 'days';

            if (this.choosing === 'days') {
                this.$nextTick(() => this.focusDay());
            }
        },
        chooseMonth(month) {
            this.view = { year: this.view.year, month };
            this.choosing = 'days';
            this.$nextTick(() => this.focusDay());
        },
        focusDay() {
            this.$refs.grid.querySelector(`[data-day='${this.focusTarget()}']`)?.focus();
        },
        moveFocus(event) {
            const from = this.focusTarget();

            if (from === null) {
                return;
            }

            const weekday = (new Date(from).getUTCDay() + 6) % 7;
            const by = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7, Home: -weekday, End: 6 - weekday }[event.key];
            let day;

            if (by !== undefined) {
                day = from + by * DAY_LENGTH;
            } else if (event.key === 'PageUp' || event.key === 'PageDown') {
                day = shiftMonths(from, (event.key === 'PageUp' ? -1 : 1) * (event.shiftKey ? 12 : 1));
            } else {
                return;
            }

            event.preventDefault();

            if (! this.dayAllowed(day)) {
                return;
            }

            const date = new Date(day);

            this.focused = day;
            this.view = { year: date.getUTCFullYear(), month: date.getUTCMonth() };
            this.$nextTick(() => this.focusDay());
        },
        pickDay(day) {
            // A day alone is taken the moment it is clicked.
            if (this.dateOnly) {
                this.take(day);

                return;
            }

            this.draft = day + (this.draft === null ? 0 : this.draft - dayOf(this.draft));
            this.focused = day;
        },
        choose(moment) {
            if (this.dateOnly) {
                this.take(moment);

                return;
            }

            const date = new Date(moment);

            this.draft = moment;
            this.focused = dayOf(moment);
            this.view = { year: date.getUTCFullYear(), month: date.getUTCMonth() };
            this.choosing = 'days';
        },
        get hour() {
            return this.draft === null ? 0 : new Date(this.draft).getUTCHours();
        },
        get minute() {
            return this.draft === null ? 0 : new Date(this.draft).getUTCMinutes();
        },
        setTime(hour, minute) {
            this.draft = dayOf(this.draft) + hour * 3600000 + minute * 60000;
        },
        // The buttons move the moment itself, as they say: five minutes past :55 is the next hour, an hour past 23:00
        // the next day, and the calendar follows to the day it lands on. On the minute, as setting the time always
        // was: a value's seconds are kept only until its time is changed.
        move(milliseconds) {
            const next = Math.floor((this.draft + milliseconds) / 60000) * 60000;
            const date = new Date(next);

            this.draft = next;
            this.focused = dayOf(next);
            this.view = { year: date.getUTCFullYear(), month: date.getUTCMonth() };
        },
        stepHour(by) {
            this.move(by * 3600000);
        },
        stepMinute(by) {
            const minute = this.minute;

            this.move((fiveMinutesOn(minute, by) - minute) * 60000);
        },
        isTime(hour, minute) {
            return this.draft !== null && this.draft - dayOf(this.draft) === hour * 3600000 + minute * 60000;
        },
        get summary() {
            if (this.draft === null) {
                return '';
            }

            if (! this.allowed(this.draft)) {
                return this.minimum !== null && this.maximum !== null
                    ? `Choose a moment from ${this.long(this.minimum)} to ${this.long(this.maximum)}.`
                    : (this.minimum !== null ? `Choose ${this.long(this.minimum)} or later.` : `Choose ${this.long(this.maximum)} or earlier.`);
            }

            return `${this.long(this.draft)} · ${this.relative(this.draft).text}`;
        },
        // Under the trigger, or over it when only there is room for the whole dialog; with room on neither side,
        // wherever it is whole in the room it has, over the trigger if it must — never taller than that room, nor
        // past its sides.
        place() {
            placeDialog(this.$root, this.$refs.trigger, this.$refs.dialog);
        },
        show() {
            this.tick = Date.now();
            const start = this.chosen ?? this.clamp(this.dateOnly ? dayOf(this.now()) : momentPicks(this.now())[0].moment);
            const date = new Date(start);

            // A day alone shows as chosen only the day it holds; otherwise the dialog opens on today.
            this.draft = this.dateOnly ? this.chosen : start;
            this.focused = dayOf(start);
            this.view = { year: date.getUTCFullYear(), month: date.getUTCMonth() };
            this.choosing = 'days';
            Object.assign(this.$refs.dialog.style, { top: '', left: '', maxHeight: '' });
            this.open = true;
            this.$nextTick(() => {
                // Closed again before it was drawn: there is nothing to place.
                if (! this.open) {
                    return;
                }

                this.place();
                this.$nextTick(() => this.focusDay());
            });
        },
        close(returnFocus) {
            if (! this.open) {
                return;
            }

            this.open = false;
            this.draft = null;
            this.focused = null;

            if (returnFocus) {
                this.$refs.trigger.focus();
            }
        },
        apply() {
            if (this.draft === null || ! this.allowed(this.draft)) {
                return;
            }

            this.value = this.format(this.draft);
            this.close(true);
        },
        take(day) {
            if (! this.allowed(day)) {
                return;
            }

            this.value = this.format(day);
            this.close(true);
        },
    };
}
