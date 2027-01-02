import { beforeEach, describe, expect, it, vi } from 'vitest';
import { dateTimeField, dayPicks, fiveMinutesOn, longMoment, momentPicks } from '../../../resources/js/admin/date-time-field.js';
import { box, component, html, sized, watcher } from '../support.js';

const moment = (text) => Date.parse(`${text}Z`);
const day = (text) => Date.parse(text);
const NOW = '2026-10-26T14:00:00';

const key = (name, options = {}) => ({ key: name, preventDefault: vi.fn(), ...options });

// The field as x-admin.ui.date-time-field draws it: the server's moment on its root, the trigger, the dialog and its
// grid of days, which Alpine draws again before each next tick.
function field(config = {}, { now = NOW } = {}) {
    const root = html(`<div data-now="${now}"><button>Trigger</button><div><div></div></div></div>`);
    const [trigger, dialog] = root.children;
    const grid = dialog.firstElementChild;
    const watch = watcher();
    let data;

    const draw = () => {
        grid.innerHTML = data.weeks().flat().filter((cell) => cell !== null).map((cell) => `<button data-day="${cell}"></button>`).join('');
    };

    trigger.getBoundingClientRect = box({ top: 100, bottom: 130, left: 200, right: 400 });
    sized(dialog, { offsetHeight: 300, offsetWidth: 320, offsetParent: root });

    data = component(dateTimeField({ value: '', min: null, max: null, dateOnly: false, quickPicks: [], ...config }), {
        $root: root,
        $refs: { trigger, dialog, grid },
        $watch: watch.$watch,
        $nextTick: (callback) => {
            draw();
            callback();
        },
    });
    data.init();
    draw();

    return { data, trigger, dialog, watch };
}

const focusedDay = () => Number(document.activeElement.dataset.day);

describe('the date and time field', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    describe('what it counts with', () => {
        it('reads a moment out long, its seconds only where it has them, or the day alone', () => {
            expect(longMoment(moment('2026-10-26T14:05'), false)).toBe('Mon 26 Oct 2026 · 14:05');
            expect(longMoment(moment('2026-10-26T14:05:09'), false)).toBe('Mon 26 Oct 2026 · 14:05:09');
            expect(longMoment(moment('2026-10-26T14:05'), true)).toBe('Mon 26 Oct 2026');
        });

        it.each([
            [12, 1, 15],
            [15, 1, 20],
            [12, -1, 10],
            [15, -1, 10],
        ])('five minutes from :%i by %i is :%i', (minute, by, next) => {
            expect(fiveMinutesOn(minute, by)).toBe(next);
        });

        it('offers the days a date-only field picks from, counted from today', () => {
            const picks = dayPicks(day('2026-10-31'));

            expect(Object.fromEntries(Object.entries(picks).map(([name, at]) => [name, new Date(at).toISOString().slice(0, 10)]))).toEqual({
                today: '2026-10-31',
                yesterday: '2026-10-30',
                tomorrow: '2026-11-01',
                'week-ago': '2026-10-24',
                'in-a-week': '2026-11-07',
                'month-ago': '2026-09-30',
                'in-a-month': '2026-11-30',
                'month-start': '2026-10-01',
                'month-end': '2026-10-31',
            });
        });

        it('offers the moments a field with a time picks from, Now on the minute', () => {
            const picks = momentPicks(moment('2026-10-26T14:07:42'));

            expect(picks.map((pick) => [pick.label, new Date(pick.moment).toISOString().slice(0, 16)])).toEqual([
                ['Now', '2026-10-26T14:07'],
                ['Today 18:00', '2026-10-26T18:00'],
                ['Tomorrow 09:00', '2026-10-27T09:00'],
                ['In 2 days', '2026-10-28T14:00'],
                ['A week ago', '2026-10-19T14:00'],
                ['A month ago', '2026-09-26T14:00'],
            ]);
        });
    });

    describe('the trigger', () => {
        it('shows the moment chosen and how far it is from the server’s now', () => {
            const { data } = field({ value: '2026-10-26T14:30' });

            expect(data.long(data.chosen)).toBe('Mon 26 Oct 2026 · 14:30');
            expect(data.relative(data.chosen)).toEqual({ text: 'in 30 min', past: false });
        });

        it('says a moment gone by is in the past', () => {
            const { data } = field({ value: '2026-10-26T11:00' });

            expect(data.relative(data.chosen)).toEqual({ text: '3 h ago · in the past', past: true });
        });

        it('keeps how far it is current while the page is open, until the field goes', () => {
            const { data } = field({ value: '2026-10-26T14:10' });

            vi.advanceTimersByTime(6 * 60_000);
            expect(data.relative(data.chosen).text).toBe('in 4 min');

            data.destroy();
            vi.advanceTimersByTime(3 * 60_000);
            expect(data.relative(data.chosen).text).toBe('in 4 min');
        });

        it('has nothing chosen for text that is no moment', () => {
            expect(field({ value: 'soon' }).data.chosen).toBeNull();
        });

        it('shows a day alone, how many days it is from today and never as past', () => {
            const { data } = field({ value: '2026-10-27', dateOnly: true });

            expect(data.long(data.chosen)).toBe('Tue 27 Oct 2026');
            expect(data.relative(data.chosen)).toEqual({ text: 'Tomorrow', past: false });
            expect(data.relative(day('2026-10-20'))).toEqual({ text: '6 days ago', past: false });
        });
    });

    describe('opening', () => {
        it('opens on now, under the trigger, with today’s day focused', () => {
            const { data, dialog } = field();
            dialog.style.maxHeight = '50px';

            data.show();

            expect(data.open).toBe(true);
            expect(data.draft).toBe(moment('2026-10-26T14:00'));
            expect(data.title).toBe('October 2026');
            expect([dialog.style.top, dialog.style.left, dialog.style.maxHeight]).toEqual(['138px', '0px', '']);
            expect(focusedDay()).toBe(day('2026-10-26'));
        });

        it('opens on the moment chosen, in its month', () => {
            const { data } = field({ value: '2027-03-05T09:15' });

            data.show();

            expect(data.draft).toBe(moment('2027-03-05T09:15'));
            expect(data.title).toBe('March 2027');
            expect(focusedDay()).toBe(day('2027-03-05'));
        });

        it('opens on the latest moment it takes when now is past it', () => {
            const { data } = field({ max: '2026-09-10T08:00' });

            data.show();

            expect(data.draft).toBe(moment('2026-09-10T08:00'));
            expect(data.title).toBe('September 2026');
        });

        it('opens a date-only field on today with nothing chosen yet', () => {
            const { data } = field({ dateOnly: true });

            data.show();

            expect(data.draft).toBeNull();
            expect(data.isChosen(day('2026-10-26'))).toBe(false);
            expect(focusedDay()).toBe(day('2026-10-26'));
        });

        it('opens a date-only field with its day shown as chosen', () => {
            const { data } = field({ dateOnly: true, value: '2026-11-02' });

            data.show();

            expect(data.isChosen(day('2026-11-02'))).toBe(true);
            expect(data.title).toBe('November 2026');
        });

        it('takes the time on from where the page was drawn', () => {
            const { data } = field();

            vi.advanceTimersByTime(10 * 60_000 + 5_000);
            data.show();

            expect(data.draft).toBe(moment('2026-10-26T14:10'));
        });
    });

    describe('quick picks', () => {
        it('offers the moments from now to a field with a time', () => {
            const { data } = field();

            expect(data.presets().map((pick) => pick.label)).toEqual(['Now', 'Today 18:00', 'Tomorrow 09:00', 'In 2 days', 'A week ago', 'A month ago']);
        });

        it('offers a screen’s own moments first, to the second, and the ones before its least moment not at all', () => {
            const { data } = field({ min: '2026-10-23T09:12:41', quickPicks: [{ label: 'Post published', at: '2026-10-23T09:12:41' }] });

            data.show();
            expect(data.draft).toBe(moment('2026-10-26T14:00'));

            const [published] = data.presets();
            expect(published).toEqual({ label: 'Post published', moment: moment('2026-10-23T09:12:41') });
            expect(data.presets().filter((pick) => ! data.allowed(pick.moment)).map((pick) => pick.label)).toEqual(['A week ago', 'A month ago']);

            data.choose(published.moment);
            data.apply();

            expect(data.value).toBe('2026-10-23T09:12:41');
        });

        it('offers a date-only field the days it names, with its labels', () => {
            const { data } = field({ dateOnly: true, quickPicks: [{ key: 'tomorrow', label: 'Tomorrow' }, { key: 'month-end', label: 'End of month' }] });

            expect(data.presets()).toEqual([
                { label: 'Tomorrow', moment: day('2026-10-27') },
                { label: 'End of month', moment: day('2026-10-31') },
            ]);
        });

        it('moves the draft and the calendar to a pick, back to the days', () => {
            const { data } = field();
            data.show();
            data.toggleMonths();

            data.choose(moment('2026-12-01T09:00'));

            expect(data.draft).toBe(moment('2026-12-01T09:00'));
            expect(data.title).toBe('December 2026');
            expect(data.choosing).toBe('days');
            expect(data.value).toBe('');
        });

        it('takes a date-only pick at once and closes on the trigger', () => {
            const { data, trigger } = field({ dateOnly: true });
            data.show();

            data.choose(day('2026-10-27'));

            expect(data.value).toBe('2026-10-27');
            expect(data.open).toBe(false);
            expect(document.activeElement).toBe(trigger);
        });
    });

    describe('days', () => {
        it('moves the draft to the day clicked, keeping its time', () => {
            const { data } = field({ value: '2026-10-26T14:30' });
            data.show();

            data.pickDay(day('2026-10-28'));

            expect(data.draft).toBe(moment('2026-10-28T14:30'));
            expect(data.isChosen(day('2026-10-28'))).toBe(true);
            expect(data.value).toBe('2026-10-26T14:30');
        });

        it('starts a day with no draft at midnight', () => {
            const { data } = field();

            data.pickDay(day('2026-10-28'));

            expect(data.draft).toBe(moment('2026-10-28T00:00'));
        });

        it('takes a date-only day the moment it is clicked', () => {
            const { data } = field({ dateOnly: true });
            data.show();

            data.pickDay(day('2026-10-12'));

            expect(data.value).toBe('2026-10-12');
            expect(data.open).toBe(false);
        });

        it('leaves a date-only day outside the bounds untaken, the dialog open', () => {
            const { data } = field({ dateOnly: true, min: '2026-10-10', value: '2026-10-20' });
            data.show();

            data.pickDay(day('2026-10-05'));

            expect(data.value).toBe('2026-10-20');
            expect(data.open).toBe(true);
        });

        it('allows a day any part of which is within the bounds', () => {
            const { data } = field({ min: '2026-10-10T18:00', max: '2026-10-20T06:00' });

            expect(data.dayAllowed(day('2026-10-09'))).toBe(false);
            expect(data.dayAllowed(day('2026-10-10'))).toBe(true);
            expect(data.dayAllowed(day('2026-10-20'))).toBe(true);
            expect(data.dayAllowed(day('2026-10-21'))).toBe(false);
            expect(data.allowed(moment('2026-10-10T12:00'))).toBe(false);
        });

        it('names each day for a screen reader, today said so', () => {
            const { data } = field();

            expect(data.dayLabel(day('2026-10-26'))).toBe('Monday 26 October 2026, today');
            expect(data.dayLabel(day('2026-10-27'))).toBe('Tuesday 27 October 2026');
            expect(data.inView(day('2026-11-01'))).toBe(false);
        });
    });

    describe('the time', () => {
        it('sets the hour and minute of the draft’s day', () => {
            const { data } = field({ value: '2026-10-26T14:30' });
            data.show();

            data.setTime(9, 0);

            expect(data.draft).toBe(moment('2026-10-26T09:00'));
            expect([data.hour, data.minute]).toEqual([9, 0]);
            expect(data.isTime(9, 0)).toBe(true);
            expect(data.isTime(14, 30)).toBe(false);
        });

        it('reads midnight while there is no draft', () => {
            const { data } = field();

            expect([data.hour, data.minute, data.isTime(0, 0)]).toEqual([0, 0, false]);
        });

        it('steps an hour past 23:00 into the next day, the calendar following into the next month', () => {
            const { data } = field({ value: '2026-10-31T23:30' });
            data.show();

            data.stepHour(1);

            expect(data.draft).toBe(moment('2026-11-01T00:30'));
            expect(data.title).toBe('November 2026');
            expect(data.focused).toBe(day('2026-11-01'));
        });

        it('steps the minutes to the next five, or back to the last, dropping the seconds', () => {
            const { data } = field({ value: '2026-10-26T14:57:30' });
            data.show();

            data.stepMinute(1);
            expect(data.draft).toBe(moment('2026-10-26T15:00'));

            data.stepMinute(-1);
            expect(data.draft).toBe(moment('2026-10-26T14:55'));

            data.stepHour(-1);
            expect(data.draft).toBe(moment('2026-10-26T13:55'));
        });
    });

    describe('what it says of the draft', () => {
        it('says nothing without one', () => {
            expect(field().data.summary).toBe('');
        });

        it('reads the draft out and how far it is', () => {
            const { data } = field({ value: '2026-10-26T14:30' });
            data.show();

            expect(data.summary).toBe('Mon 26 Oct 2026 · 14:30 · in 30 min');
        });

        it.each([
            ['both bounds', { min: '2026-11-01T00:00', max: '2026-11-30T00:00' }, 'Choose a moment from Sun 01 Nov 2026 · 00:00 to Mon 30 Nov 2026 · 00:00.'],
            ['a first moment', { min: '2026-11-01T00:00' }, 'Choose Sun 01 Nov 2026 · 00:00 or later.'],
            ['a last moment', { max: '2026-10-01T08:00' }, 'Choose Thu 01 Oct 2026 · 08:00 or earlier.'],
        ])('says what it takes, outside %s', (_, bounds, summary) => {
            const { data } = field({ value: '2026-10-26T14:30', ...bounds });
            data.show();
            data.choose(moment('2026-10-26T14:30'));

            expect(data.summary).toBe(summary);
        });
    });

    describe('Apply and closing', () => {
        it('takes the draft on Apply and gives the focus back to the trigger', () => {
            const { data, trigger } = field({ value: '2026-10-26T14:30' });
            data.show();
            data.pickDay(day('2026-10-29'));

            data.apply();

            expect(data.value).toBe('2026-10-29T14:30');
            expect(data.open).toBe(false);
            expect(data.draft).toBeNull();
            expect(document.activeElement).toBe(trigger);
        });

        it('keeps a value’s seconds until its time is changed', () => {
            const { data } = field({ value: '2026-10-26T14:30:15' });
            data.show();
            data.pickDay(day('2026-10-29'));

            data.apply();

            expect(data.value).toBe('2026-10-29T14:30:15');
        });

        it('takes nothing outside the bounds, nor without a draft', () => {
            const { data } = field({ value: '2026-10-26T14:30', max: '2026-10-27T00:00' });

            data.apply();
            expect(data.value).toBe('2026-10-26T14:30');

            data.show();
            data.pickDay(day('2026-10-29'));
            data.apply();

            expect(data.value).toBe('2026-10-26T14:30');
            expect(data.open).toBe(true);
        });

        it('places nothing when it is closed before it was drawn', () => {
            const { data } = field();
            const ticks = [];
            data.$nextTick = (callback) => ticks.push(callback);
            const place = vi.spyOn(data, 'place');

            data.show();
            data.close(false);
            ticks.forEach((tick) => tick());

            expect(place).not.toHaveBeenCalled();
        });

        it('closes without taking the draft, the focus left where it went', () => {
            const { data } = field({ value: '2026-10-26T14:30' });
            const elsewhere = html('<input>');
            data.show();
            data.pickDay(day('2026-10-29'));
            elsewhere.focus();

            data.close(false);
            data.close(true);

            expect(data.value).toBe('2026-10-26T14:30');
            expect([data.open, data.draft, data.focused]).toEqual([false, null, null]);
            expect(document.activeElement).toBe(elsewhere);
        });
    });

    describe('the months', () => {
        it('steps month by month within the bounds', () => {
            const { data } = field({ min: '2026-09-15T00:00', max: '2026-11-15T00:00' });
            data.show();

            expect([data.canStep(-1), data.canStep(1)]).toEqual([true, true]);

            data.step(1);
            expect(data.title).toBe('November 2026');
            expect(data.canStep(1)).toBe(false);

            data.step(-2);
            expect(data.title).toBe('September 2026');
            expect(data.canStep(-1)).toBe(false);
        });

        it('steps over the year’s end', () => {
            const { data } = field({ value: '2026-12-10T10:00' });
            data.show();

            data.step(1);

            expect(data.title).toBe('January 2027');
        });

        it('shows the months of a year from its title, steps by years there, and back to the month chosen', () => {
            const { data } = field({ max: '2027-06-01T00:00' });
            data.show();

            data.toggleMonths();
            expect([data.choosing, data.title]).toEqual(['months', '2026']);
            expect(data.canStep(1)).toBe(true);

            data.step(1);
            expect(data.title).toBe('2027');
            expect(data.canStep(1)).toBe(false);
            expect(data.monthAllowed(2027, 6)).toBe(false);

            data.chooseMonth(2);
            expect([data.choosing, data.title]).toEqual(['days', 'March 2027']);
            expect(focusedDay()).toBe(day('2027-03-01'));
        });

        it('focuses a day again when the months are closed from their title', () => {
            const { data } = field();
            data.show();
            data.toggleMonths();
            document.activeElement.blur();

            data.toggleMonths();

            expect(data.choosing).toBe('days');
            expect(focusedDay()).toBe(day('2026-10-26'));
        });

        it('moves the focus along when the month turns under it', () => {
            const { data, watch } = field();
            data.show();

            data.step(1);
            watch.changed('view');

            expect(focusedDay()).toBe(day('2026-11-01'));
        });

        it('leaves the focus alone when the month turns from elsewhere', () => {
            const { data, watch, trigger } = field();
            data.show();
            trigger.focus();

            data.step(1);
            watch.changed('view');

            expect(document.activeElement).toBe(trigger);
        });

        it('focuses the first day it takes in a month its draft is not in', () => {
            const { data } = field({ min: '2026-10-12T00:00' });
            data.show();
            data.focused = null;
            data.draft = null;

            data.focusDay();

            expect(focusedDay()).toBe(day('2026-10-12'));
            expect(data.isToday(day('2026-10-26'))).toBe(true);
        });
    });

    describe('the keyboard in the days', () => {
        it.each([
            ['ArrowRight', {}, '2026-10-29'],
            ['ArrowLeft', {}, '2026-10-27'],
            ['ArrowDown', {}, '2026-11-04'],
            ['ArrowUp', {}, '2026-10-21'],
            ['Home', {}, '2026-10-26'],
            ['End', {}, '2026-11-01'],
            ['PageDown', {}, '2026-11-28'],
            ['PageUp', {}, '2026-09-28'],
            ['PageDown', { shiftKey: true }, '2027-10-28'],
        ])('%s %o moves the focus to %s, the month following', (name, options, target) => {
            const { data } = field({ value: '2026-10-28T10:00' });
            data.show();
            const event = key(name, options);

            data.moveFocus(event);

            expect(event.preventDefault).toHaveBeenCalled();
            expect(focusedDay()).toBe(day(target));
            expect(data.inView(day(target))).toBe(true);
        });

        it('leaves other keys to the browser', () => {
            const { data } = field({ value: '2026-10-28T10:00' });
            data.show();
            const event = key('Enter');

            data.moveFocus(event);

            expect(event.preventDefault).not.toHaveBeenCalled();
            expect(data.focused).toBe(day('2026-10-28'));
        });

        it('moves nowhere past the bounds', () => {
            const { data } = field({ value: '2026-10-28T10:00', max: '2026-10-28T23:00' });
            data.show();
            const event = key('ArrowRight');

            data.moveFocus(event);

            expect(event.preventDefault).toHaveBeenCalled();
            expect(focusedDay()).toBe(day('2026-10-28'));
        });

        it('does nothing in a month with no day it takes', () => {
            const { data } = field({ max: '2026-10-28T23:00' });
            data.show();
            data.step(1);
            const event = key('ArrowRight');

            data.moveFocus(event);

            expect(data.focusTarget()).toBeNull();
            expect(event.preventDefault).not.toHaveBeenCalled();
        });
    });
});
