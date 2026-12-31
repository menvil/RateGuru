import { describe, expect, it } from 'vitest';
import {
    DAY_LENGTH,
    MONTHS,
    WEEKDAYS,
    dayOf,
    daysAway,
    daysIn,
    dialogTop,
    formatDay,
    momentAway,
    monthAllowed,
    monthWeeks,
    parseDay,
    parseMoment,
    placeDialog,
    roomAround,
    shiftMonths,
    stamp,
    yearAllowed,
} from '../../../resources/js/admin/calendar.js';
import { box, html, sized } from '../support.js';

// A wall-clock moment as the fields count it: the text read as if it were UTC.
const moment = (text) => Date.parse(`${text}Z`);
const day = (text) => Date.parse(text);

describe('the calendar the date fields count with', () => {
    describe('a moment as text', () => {
        it('is written to the minute, with its seconds only where it has them or they are asked for', () => {
            expect(stamp(moment('2026-10-26T14:05'))).toBe('2026-10-26T14:05');
            expect(stamp(moment('2026-10-26T14:05:09'))).toBe('2026-10-26T14:05:09');
            expect(stamp(moment('2026-10-26T14:05'), true)).toBe('2026-10-26T14:05:00');
        });

        it('is read back from the minute or the second', () => {
            expect(parseMoment('2026-10-26T14:05')).toBe(moment('2026-10-26T14:05'));
            expect(parseMoment('2026-10-26T14:05:09')).toBe(moment('2026-10-26T14:05:09'));
            expect(parseMoment('2026-10-26T14:05:00')).toBe(moment('2026-10-26T14:05'));
        });

        it.each([
            ['a day that does not exist', '2026-02-30T10:00'],
            ['an hour past the day', '2026-10-26T24:00'],
            ['a space for the T', '2026-10-26 14:05'],
            ['a day alone', '2026-10-26'],
            ['nothing', null],
        ])('is no moment as %s', (_, text) => {
            expect(parseMoment(text)).toBeNull();
        });
    });

    describe('a day as text', () => {
        it('is written and read as Y-m-d', () => {
            expect(formatDay(day('2026-03-07'))).toBe('2026-03-07');
            expect(parseDay('2026-03-07')).toBe(day('2026-03-07'));
        });

        it.each([['2026-02-29'], ['2026-13-01'], ['7 March'], [undefined]])('is no day as %s', (text) => {
            expect(parseDay(text)).toBeNull();
        });
    });

    describe('days and months', () => {
        it('takes a moment to the start of its day, before 1970 too', () => {
            expect(dayOf(moment('2026-10-26T14:05'))).toBe(day('2026-10-26'));
            expect(dayOf(moment('1969-12-31T23:59'))).toBe(day('1969-12-31'));
        });

        it('knows how long a month is, February of a leap year included', () => {
            expect(daysIn(2026, 1)).toBe(28);
            expect(daysIn(2028, 1)).toBe(29);
            expect(daysIn(2026, 9)).toBe(31);
        });

        it('moves a day by months, to the month’s last day where it has fewer, over the years both ways', () => {
            expect(formatDay(shiftMonths(day('2026-01-31'), 1))).toBe('2026-02-28');
            expect(formatDay(shiftMonths(day('2026-11-15'), 3))).toBe('2027-02-15');
            expect(formatDay(shiftMonths(day('2026-01-15'), -1))).toBe('2025-12-15');
            expect(formatDay(shiftMonths(day('2026-03-31'), -13))).toBe('2025-02-28');
        });

        it('lays a month out as weeks from Monday, blank where the week runs into another month', () => {
            const weeks = monthWeeks(2026, 9);

            expect(weeks).toHaveLength(5);
            expect(weeks[0].map((cell) => (cell === null ? null : new Date(cell).getUTCDate()))).toEqual([null, null, null, 1, 2, 3, 4]);
            expect(weeks[4].map((cell) => (cell === null ? null : new Date(cell).getUTCDate()))).toEqual([26, 27, 28, 29, 30, 31, null]);
            expect(weeks.every((week) => week.length === 7)).toBe(true);
        });

        it('lays out a month that starts on a Monday and ends on a Sunday with no blank', () => {
            const weeks = monthWeeks(2027, 1);

            expect(weeks).toHaveLength(4);
            expect(weeks.flat()).not.toContain(null);
            expect(weeks[0][0]).toBe(day('2027-02-01'));
        });

        it('says whether a month or a year holds a day within the bounds', () => {
            const minimum = day('2026-10-15');
            const maximum = day('2027-03-10');

            expect(monthAllowed(2026, 9, minimum, maximum)).toBe(true);
            expect(monthAllowed(2026, 8, minimum, maximum)).toBe(false);
            expect(monthAllowed(2027, 2, minimum, maximum)).toBe(true);
            expect(monthAllowed(2027, 3, minimum, maximum)).toBe(false);
            expect(monthAllowed(1900, 0, null, null)).toBe(true);

            expect(yearAllowed(2026, minimum, maximum)).toBe(true);
            expect(yearAllowed(2025, minimum, maximum)).toBe(false);
            expect(yearAllowed(2028, minimum, maximum)).toBe(false);
            expect(yearAllowed(2500, minimum, null)).toBe(true);
        });

        it('keeps its names of days and months the same for every field', () => {
            expect(WEEKDAYS[1]).toBe('Monday');
            expect(MONTHS[11]).toBe('December');
            expect(() => WEEKDAYS.push('Funday')).toThrow(TypeError);
            expect(() => {
                MONTHS[0] = 'Janvier';
            }).toThrow(TypeError);
        });
    });

    describe('how far away', () => {
        it.each([
            [0, 'Today'],
            [1, 'Tomorrow'],
            [-1, 'Yesterday'],
            [3, 'in 3 days'],
            [-45, '45 days ago'],
            [59, 'in 59 days'],
            [60, 'in 2 months'],
            [-400, '13 months ago'],
            [730, 'in 2 years'],
            [-1200, '3 years ago'],
        ])('a day %i days on is %s', (days, text) => {
            expect(daysAway(days)).toBe(text);
        });

        const now = moment('2026-10-26T12:00');

        it.each([
            ['within a minute', 59_000, { text: 'Now', past: false }],
            ['a minute back, nearly', -59_000, { text: 'Now', past: false }],
            ['five minutes on', 5 * 60_000, { text: 'in 5 min', past: false }],
            ['three hours back', -3 * 3_600_000, { text: '3 h ago · in the past', past: true }],
            ['thirty hours on', 30 * 3_600_000, { text: 'in 1 day', past: false }],
            ['ten days back', -10 * DAY_LENGTH, { text: '10 days ago · in the past', past: true }],
        ])('a moment %s', (_, by, away) => {
            expect(momentAway(now + by, now)).toEqual(away);
        });
    });

    describe('where a field’s dialog goes', () => {
        const room = { ceiling: 0, floor: 768 };

        it('goes under the trigger where it fits', () => {
            expect(dialogTop({ top: 100, bottom: 130 }, 300, room)).toEqual({ top: 138, maxHeight: null });
        });

        it('goes over the trigger where only there it fits', () => {
            expect(dialogTop({ top: 600, bottom: 630 }, 300, room)).toEqual({ top: 292, maxHeight: null });
        });

        it('fitting neither way, is whole in the room it has, over the trigger if it must', () => {
            expect(dialogTop({ top: 300, bottom: 330 }, 500, room)).toEqual({ top: 260, maxHeight: null });
        });

        it('taller than the room, starts at its top and is as tall as the room, never under 240', () => {
            expect(dialogTop({ top: 300, bottom: 330 }, 900, room)).toEqual({ top: 8, maxHeight: 752 });
            expect(dialogTop({ top: 150, bottom: 180 }, 400, { ceiling: 100, floor: 300 }).maxHeight).toBe(240);
        });

        it('has the room between the window’s bars and inside every panel around the field that clips it', () => {
            html('<div data-admin-ceiling></div>').getBoundingClientRect = box({ bottom: 64 });
            html('<div data-admin-floor></div>').getBoundingClientRect = box({ top: 700 });
            const sideways = html('<div style="overflow-x: hidden"></div>');
            const drawer = html('<div style="overflow-y: auto"></div>', sideways);
            const plain = html('<div></div>', drawer);
            const field = html('<div></div>', plain);
            sideways.getBoundingClientRect = box({ top: 0, bottom: 768, left: 300, right: 900 });
            drawer.getBoundingClientRect = box({ top: 80, bottom: 650, left: 0, right: 1024 });
            plain.getBoundingClientRect = box({ top: 200, bottom: 210, left: 500, right: 510 });

            expect(roomAround(field)).toEqual({ ceiling: 80, floor: 650, start: 300, end: 900 });
        });

        it('has the whole window, 16 from its sides, with no bars and nothing clipping', () => {
            const field = html('<div><div></div></div>').firstElementChild;

            expect(roomAround(field)).toEqual({ ceiling: 0, floor: 768, start: 16, end: 1008 });
        });

        const dialogBeside = (trigger) => {
            const field = html('<div><button></button><div></div></div>');
            const [button, dialog] = field.children;
            const parent = html('<div></div>');
            button.getBoundingClientRect = box(trigger);
            parent.getBoundingClientRect = box({ top: 50 });
            sized(dialog, { offsetHeight: 300, offsetWidth: 320, offsetParent: parent });
            dialog.style.maxHeight = '100px';

            placeDialog(field, button, dialog);

            return dialog.style;
        };

        it('is placed from its own frame, under the trigger and lined up with it', () => {
            const style = dialogBeside({ top: 100, bottom: 130, left: 200, right: 400 });

            expect([style.top, style.left, style.maxHeight]).toEqual(['88px', '0px', '']);
        });

        it('is moved back inside the window’s right side', () => {
            expect(dialogBeside({ top: 100, bottom: 130, left: 900, right: 1000 }).left).toBe('-212px');
        });

        it('is moved in from the window’s left side', () => {
            expect(dialogBeside({ top: 100, bottom: 130, left: 4, right: 40 }).left).toBe('12px');
        });

        it('is held to the room’s height when it is taller', () => {
            const field = html('<div><button></button><div></div></div>');
            const [button, dialog] = field.children;
            button.getBoundingClientRect = box({ top: 300, bottom: 330, left: 200, right: 400 });
            sized(dialog, { offsetHeight: 900, offsetWidth: 320, offsetParent: document.body });

            placeDialog(field, button, dialog);

            expect([dialog.style.top, dialog.style.maxHeight]).toEqual(['8px', '752px']);
        });
    });
});
