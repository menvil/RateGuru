import {
    DAY_LENGTH,
    MONTHS,
    WEEKDAYS,
    dayOf,
    daysIn,
    formatDay,
    monthAllowed,
    monthWeeks,
    pad,
    parseDay,
    parseMoment,
    placeDialog,
    roomAround,
    shiftMonths,
} from './calendar.js';

// A day as the range reads it, "09 Oct", and with its year, "09 Oct 2026".
export const shortDay = (day) => `${pad(new Date(day).getUTCDate())} ${MONTHS[new Date(day).getUTCMonth()].slice(0, 3)}`;

export const longDay = (day) => `${shortDay(day)} ${new Date(day).getUTCFullYear()}`;

// Two days as the period picker names them: "10 Sep — 09 Oct 2026", each with its year where the years differ.
export function daySpan(start, end) {
    if (start === end) {
        return longDay(end);
    }

    return `${new Date(start).getUTCFullYear() === new Date(end).getUTCFullYear() ? shortDay(start) : longDay(start)} — ${longDay(end)}`;
}

// How many days a range holds, both ends counted: "1 day", "30 days".
export function rangeLength(start, end) {
    const days = Math.round((end - start) / DAY_LENGTH) + 1;

    return `${days} ${days === 1 ? 'day' : 'days'}`;
}

// The first month a calendar of `count` months shows: from the range's start, or up to its end when the whole range
// doesn't fit, or from today's month when there is no range — all within the bounds where they leave room.
export function anchorMonth({ start, end, today, minimum, maximum, count }) {
    const month = (day) => new Date(day).getUTCFullYear() * 12 + new Date(day).getUTCMonth();
    let index = month(start ?? Math.min(maximum ?? Infinity, Math.max(minimum ?? -Infinity, today)));

    if (start !== null && end !== null && month(end) - index >= count) {
        index = month(end) - count + 1;
    }

    if (maximum !== null) {
        index = Math.min(index, month(maximum) - count + 1);
    }

    if (minimum !== null) {
        index = Math.max(index, month(minimum));
    }

    return { year: Math.floor(index / 12), month: index % 12 };
}

/*
 * The date range field (x-admin.ui.date-range-field): a range of whole days in one calendar, its first day clicked
 * starting the range and the next ending it. The field passes from and to — each the day as text, or the name of the
 * Livewire property it is bound to as fromModel and toModel, which this entangles with — min, max, most, openEnd,
 * inline and placeholder, and the moment the server drew it in its data-now.
 *
 * A function rather than an arrow: Alpine calls it with the field's magics as `this`, and $wire is one of them.
 */
export function dateRangeField(config) {
    return {
        from: config.fromModel ? this.$wire.$entangle(config.fromModel) : config.from,
        to: config.toModel ? this.$wire.$entangle(config.toModel) : config.to,
        min: config.min,
        max: config.max,
        most: config.most,
        openEnd: config.openEnd,
        inline: config.inline,
        placeholder: config.placeholder,
        minimum: null,
        maximum: null,
        serverNow: null,
        loadedAt: Date.now(),
        open: false,
        start: null,
        end: null,
        pointer: null,
        focused: null,
        first: { year: 1970, month: 0 },
        count: 1,
        observer: null,
        fitFrame: null,
        dayLength: DAY_LENGTH,
        weekdays: WEEKDAYS,
        months: MONTHS,
        init() {
            this.serverNow = parseMoment(this.$root.dataset.now);
            this.minimum = this.parseDay(this.min);
            this.maximum = this.parseDay(this.max);
            this.reset();

            // Drawn in its panel, it shows as many months as the panel has room for. A second month can change the
            // calendar's own height, so the months change in the next frame rather than inside the observer's
            // callback: a size changed there is reported again in the same frame, and the browser raises that as a
            // ResizeObserver loop error.
            if (this.inline) {
                this.observer = new ResizeObserver(() => {
                    cancelAnimationFrame(this.fitFrame);
                    this.fitFrame = requestAnimationFrame(() => this.fit(this.$root.clientWidth));
                });
                this.observer.observe(this.$root);
            }
        },
        destroy() {
            this.observer?.disconnect();
            cancelAnimationFrame(this.fitFrame);
        },
        pad,
        parseDay,
        format: formatDay,
        short: shortDay,
        long: longDay,
        span: daySpan,
        length: rangeLength,
        // What was taken: the start, and the end when there is one from the start on.
        get takenStart() {
            return parseDay(this.from);
        },
        get takenEnd() {
            const start = this.takenStart;
            const end = parseDay(this.to);

            return start !== null && end !== null && end >= start ? end : null;
        },
        get shown() {
            const start = this.takenStart;
            const end = this.takenEnd;

            if (start === null) {
                return this.placeholder;
            }

            return end === null ? `From ${longDay(start)}${this.openEnd ? ' · no end' : ''}` : daySpan(start, end);
        },
        get shownLength() {
            return this.takenEnd === null ? '' : rangeLength(this.takenStart, this.takenEnd);
        },
        today() {
            return dayOf(this.serverNow + (Date.now() - this.loadedAt));
        },
        dayOf,
        daysIn,
        allowed(day) {
            return (this.minimum === null || day >= this.minimum) && (this.maximum === null || day <= this.maximum);
        },
        // While the end is being chosen, a range holds no more than `most` days: the days past them can't end it.
        reachable(day) {
            return this.allowed(day) && (this.most === null || this.start === null || this.end !== null || day <= this.start + (this.most - 1) * DAY_LENGTH);
        },
        monthAllowed(year, month) {
            return monthAllowed(year, month, this.minimum, this.maximum);
        },
        monthAt(index) {
            const date = new Date(Date.UTC(this.first.year, this.first.month + index, 1));

            return { year: date.getUTCFullYear(), month: date.getUTCMonth() };
        },
        visible() {
            return Array.from({ length: this.count }, (_, index) => this.monthAt(index));
        },
        weeks(month) {
            return monthWeeks(month.year, month.month);
        },
        offset(day) {
            const date = new Date(day);

            return (date.getUTCFullYear() - this.first.year) * 12 + date.getUTCMonth() - this.first.month;
        },
        inView(day) {
            const offset = this.offset(day);

            return offset >= 0 && offset < this.count;
        },
        anchor() {
            return anchorMonth({ start: this.start, end: this.end, today: this.today(), minimum: this.minimum, maximum: this.maximum, count: this.count });
        },
        // Two months where they fit side by side, one where they don't. A calendar with no room is not drawn — its
        // panel closed — and keeps the months it has: opened again, it shows them at once rather than one month for a
        // frame, then two from a month earlier.
        fit(room) {
            if (room === 0) {
                return;
            }

            const count = room >= 472 ? 2 : 1;

            if (count !== this.count) {
                this.count = count;
                this.first = this.anchor();
            }
        },
        reset() {
            this.start = this.takenStart;
            this.end = this.takenEnd;
            this.pointer = null;
            this.focused = null;
            this.first = this.anchor();
        },
        // The day the end would be while only the start is chosen: the one under the pointer or the focus, from the
        // start on and within reach.
        get reach() {
            if (this.start === null || this.end !== null || this.pointer === null || this.pointer < this.start || ! this.reachable(this.pointer)) {
                return null;
            }

            return this.pointer;
        },
        isEdge(day) {
            return day === this.start || day === this.end;
        },
        isBetween(day) {
            const last = this.end ?? this.reach;

            return this.start !== null && last !== null && day > this.start && day < last;
        },
        isReach(day) {
            return this.end === null && day === this.reach && day !== this.start;
        },
        isToday(day) {
            return this.today() === day;
        },
        dayLabel(day) {
            const date = new Date(day);
            const role = day === this.start ? (this.end === day ? ', the start and the end' : ', the start') : (day === this.end ? ', the end' : '');

            return `${WEEKDAYS[date.getUTCDay()]} ${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]} ${date.getUTCFullYear()}${this.isToday(day) ? ', today' : ''}${role}`;
        },
        // The one day the Tab key reaches: the one last moved to, the start, the end, today, or the first that can be
        // chosen.
        focusTarget() {
            for (const day of [this.focused, this.start, this.end, this.today()]) {
                if (day !== null && this.inView(day) && this.reachable(day)) {
                    return day;
                }
            }

            return this.visible().flatMap((month) => this.weeks(month).flat()).find((day) => day !== null && this.reachable(day)) ?? null;
        },
        focusDay() {
            this.$refs.months.querySelector(`[data-day='${this.focusTarget()}']`)?.focus();
        },
        canStep(by) {
            const month = this.monthAt(by < 0 ? -1 : this.count);

            return this.monthAllowed(month.year, month.month);
        },
        step(by) {
            // A day's button is gone or shows another day once the month turns: the focus follows to the one Tab
            // reaches.
            const onDay = this.$refs.months.contains(document.activeElement) && document.activeElement.dataset.day !== undefined;

            this.first = this.monthAt(by);

            if (onDay) {
                this.$nextTick(() => this.focusDay());
            }
        },
        shiftMonths,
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

            if (! this.reachable(day)) {
                return;
            }

            const offset = this.offset(day);

            this.focused = day;
            this.pointer = day;

            if (offset < 0 || offset >= this.count) {
                this.first = this.monthAt(offset < 0 ? offset : offset - this.count + 1);
            }

            this.$nextTick(() => this.focusDay());
        },
        pick(day) {
            if (! this.reachable(day)) {
                return;
            }

            this.focused = day;

            // A first day, or one before the start: the range starts again from it.
            if (this.start === null || this.end !== null || day < this.start) {
                this.start = day;
                this.end = null;

                if (this.openEnd) {
                    this.from = formatDay(day);
                    this.to = '';
                    this.announce();
                }

                return;
            }

            this.end = day;
            this.from = formatDay(this.start);
            this.to = formatDay(day);
            this.announce();

            if (! this.inline) {
                this.close(true);
            }
        },
        noEnd() {
            this.end = null;
            this.to = '';
            this.announce();
            this.close(true);
        },
        announce() {
            this.$dispatch('rg-admin-range-chosen', { from: this.from, to: this.to });
        },
        get status() {
            if (this.start === null) {
                return this.openEnd ? 'Pick the first day' : 'Pick the start date';
            }

            if (this.end === null) {
                return this.openEnd ? 'Pick the end date, or close for no end' : `From ${longDay(this.start)} · pick the end date`;
            }

            return `${daySpan(this.start, this.end)} · ${rangeLength(this.start, this.end)}`;
        },
        // Under the trigger, or over it when only there is room for all of it; else wherever it is whole in the room
        // it has.
        place() {
            placeDialog(this.$root, this.$refs.trigger, this.$refs.dialog);
        },
        show() {
            const { start, end } = roomAround(this.$root);

            // Two months where the room has the width of the calendar that holds them.
            this.count = end - start >= 532 ? 2 : 1;
            this.reset();
            Object.assign(this.$refs.dialog.style, { top: '', left: '', maxHeight: '' });
            this.open = true;
            this.$nextTick(() => {
                this.place();
                this.$nextTick(() => this.focusDay());
            });
        },
        close(returnFocus) {
            if (this.inline || ! this.open) {
                return;
            }

            this.open = false;
            this.reset();

            if (returnFocus) {
                this.$refs.trigger.focus();
            }
        },
    };
}
