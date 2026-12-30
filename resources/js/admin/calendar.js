// What the date field and the date range field (x-admin.ui.date-time-field, x-admin.ui.date-range-field) count
// with. A moment is a wall-clock time in the field's time zone, counted in milliseconds as if it were UTC, so there
// is no daylight saving to step over; a day is the moment its wall-clock day starts. Nothing here reads the page.

export const DAY_LENGTH = 86_400_000;

// Frozen: every field shares them, and none may change them for the others.
export const WEEKDAYS = Object.freeze(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']);

export const MONTHS = Object.freeze(['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']);

export const pad = (number) => String(number).padStart(2, '0');

// Y-m-d\TH:i, with :s where the moment has seconds or they are asked for: as a datetime-local input holds it.
export function stamp(at, seconds = false) {
    const date = new Date(at);
    const text = `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}T${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}`;

    return seconds || date.getUTCSeconds() !== 0 ? `${text}:${pad(date.getUTCSeconds())}` : text;
}

// Y-m-d, as a date input holds a day.
export const formatDay = (day) => stamp(day).slice(0, 10);

// A moment from Y-m-d\TH:i or Y-m-d\TH:i:s, or null for any text that is not one: a 30 February too.
export function parseMoment(text) {
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(text ?? '');

    if (! match) {
        return null;
    }

    const [year, month, date, hour, minute, second] = match.slice(1).map((part) => Number(part ?? 0));
    const at = Date.UTC(year, month - 1, date, hour, minute, second);

    return stamp(at) === text || stamp(at, true) === text ? at : null;
}

// A day from Y-m-d, or null for any text that is not one.
export function parseDay(text) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text ?? '');

    if (! match) {
        return null;
    }

    const day = Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]));

    return formatDay(day) === text ? day : null;
}

// The start of the day a moment falls on.
export const dayOf = (at) => at - (((at % DAY_LENGTH) + DAY_LENGTH) % DAY_LENGTH);

export const daysIn = (year, month) => new Date(Date.UTC(year, month + 1, 0)).getUTCDate();

// The same day of the month some months on, or the month's last day where it has fewer.
export function shiftMonths(day, by) {
    const date = new Date(day);
    const month = date.getUTCMonth() + by;
    const year = date.getUTCFullYear() + Math.floor(month / 12);
    const inYear = ((month % 12) + 12) % 12;

    return Date.UTC(year, inYear, Math.min(date.getUTCDate(), daysIn(year, inYear)));
}

// A month's days as weeks from Monday, each week seven days long: null where a week runs into the month before or
// after.
export function monthWeeks(year, month) {
    const first = Date.UTC(year, month, 1);
    const lead = (new Date(first).getUTCDay() + 6) % 7;
    const cells = [...Array(lead).fill(null), ...Array.from({ length: daysIn(year, month) }, (_, index) => first + index * DAY_LENGTH)];

    while (cells.length % 7 !== 0) {
        cells.push(null);
    }

    return Array.from({ length: cells.length / 7 }, (_, row) => cells.slice(row * 7, row * 7 + 7));
}

// Whether a month, or a year, holds a day from `minimum` to `maximum`, either of them null for no bound.
export const monthAllowed = (year, month, minimum, maximum) => (minimum === null || Date.UTC(year, month + 1, 1) > minimum) && (maximum === null || Date.UTC(year, month, 1) <= maximum);

export const yearAllowed = (year, minimum, maximum) => (minimum === null || Date.UTC(year + 1, 0, 1) > minimum) && (maximum === null || Date.UTC(year, 0, 1) <= maximum);

const count = (number, unit) => `${number} ${unit}${number === 1 ? '' : 's'}`;

// How many days, months or years: days under 60, months under 730 days, years past them.
function daySpan(days) {
    return days < 60 ? count(days, 'day') : days < 730 ? count(Math.round(days / 30.4375), 'month') : count(Math.round(days / 365.25), 'year');
}

// How far a day is from today, in whole days: "Today", "Tomorrow", "in 3 days", "2 months ago".
export function daysAway(days) {
    const span = daySpan(Math.abs(days));

    return days === 0 ? 'Today' : days === 1 ? 'Tomorrow' : days === -1 ? 'Yesterday' : (days > 0 ? `in ${span}` : `${span} ago`);
}

// How far a moment is from now: "Now" within a minute, then minutes, hours, days, months or years, a moment past
// said to be in the past.
export function momentAway(at, now) {
    const seconds = (at - now) / 1000;
    const minutes = Math.round(Math.abs(seconds) / 60);
    const span = minutes < 60 ? `${minutes} min` : minutes < 1440 ? `${Math.round(minutes / 60)} h` : daySpan(Math.round(minutes / 1440));

    if (Math.abs(seconds) < 60) {
        return { text: 'Now', past: false };
    }

    return seconds < 0 ? { text: `${span} ago · in the past`, past: true } : { text: `in ${span}`, past: false };
}

// Where the window's room starts and ends between the bars kept at its top and foot ([data-admin-ceiling],
// [data-admin-floor]).
export function windowBars() {
    return {
        ceiling: Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom)),
        floor: Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top)),
    };
}

// The room a calendar hanging from a field has: between the bars kept at the window's top and foot
// ([data-admin-ceiling], [data-admin-floor]), inside the window's sides, and inside every panel around the field
// that clips what overflows it — a drawer's scrolling body.
export function roomAround(field) {
    const room = {
        ...windowBars(),
        start: 16,
        end: window.innerWidth - 16,
    };

    for (let panel = field.parentElement; panel !== null && panel !== document.body; panel = panel.parentElement) {
        const style = getComputedStyle(panel);
        const box = panel.getBoundingClientRect();

        if (style.overflowY !== 'visible') {
            room.ceiling = Math.max(room.ceiling, box.top);
            room.floor = Math.min(room.floor, box.bottom);
        }

        if (style.overflowX !== 'visible') {
            room.start = Math.max(room.start, box.left);
            room.end = Math.min(room.end, box.right);
        }
    }

    return room;
}

// Where a dialog of `height` goes in that room: under the trigger's box, or over it when only there is room for the
// whole dialog; with room on neither side, wherever it is whole in the room it has, over the trigger if it must. The
// top as the window counts it, and the most it may be tall — null where it fits.
export function dialogTop(box, height, { ceiling, floor }) {
    const room = floor - ceiling - 16;
    const top = box.bottom + 8 + height <= floor - 8
        ? box.bottom + 8
        : (box.top - 8 - height >= ceiling + 8 ? box.top - 8 - height : Math.max(ceiling + 8, floor - 8 - height));

    return { top, maxHeight: height > room ? Math.max(240, room) : null };
}

// Puts a field's dialog there, never past the room's sides. Set at once rather than bound, so the focus that follows
// finds the dialog where it is going to be.
export function placeDialog(field, trigger, dialog) {
    const box = trigger.getBoundingClientRect();
    const room = roomAround(field);
    const { top, maxHeight } = dialogTop(box, dialog.offsetHeight, room);

    Object.assign(dialog.style, {
        top: `${Math.round(top - dialog.offsetParent.getBoundingClientRect().top)}px`,
        left: `${Math.max(room.start - box.left, Math.min(0, room.end - box.left - dialog.offsetWidth))}px`,
        maxHeight: maxHeight === null ? '' : `${maxHeight}px`,
    });
}
