import { beforeEach, describe, expect, it, vi } from 'vitest';
import { anchorMonth, dateRangeField, daySpan, longDay, rangeLength, shortDay } from '../../../resources/js/admin/date-range-field.js';
import { box, component, html, override, sized, stubResizeObserver } from '../support.js';

const day = (text) => Date.parse(text);
const NOW = '2026-10-26T14:00:00';

const key = (name, options = {}) => ({ key: name, preventDefault: vi.fn(), ...options });

// The field as x-admin.ui.date-range-field draws it: the server's moment on its root, the trigger, the dialog and the
// months' days, which Alpine draws again before each next tick. `magics` is what Alpine calls the factory with.
function range(config = {}, { magics = {} } = {}) {
    const root = html(`<div data-now="${NOW}"><button>Trigger</button><div><div></div></div></div>`);
    const [trigger, dialog] = root.children;
    const months = dialog.firstElementChild;
    let data;

    const draw = () => {
        const days = data.visible().flatMap((month) => data.weeks(month).flat()).filter((cell) => cell !== null);

        months.innerHTML = `${days.map((cell) => `<button data-day="${cell}"></button>`).join('')}<button data-step>Next month</button>`;
    };

    trigger.getBoundingClientRect = box({ top: 100, bottom: 130, left: 200, right: 400 });
    sized(dialog, { offsetHeight: 300, offsetWidth: 600, offsetParent: root });

    const settings = { from: '', to: '', fromModel: null, toModel: null, min: null, max: null, most: null, openEnd: false, inline: false, placeholder: 'Choose the days', ...config };

    data = component(dateRangeField.call(magics, settings), {
        $root: root,
        $refs: { trigger, dialog, months },
        $nextTick: (callback) => {
            draw();
            callback();
        },
        ...magics,
    });
    data.init();
    draw();

    return { data, root, trigger, dialog, months };
}

const focusedDay = () => Number(document.activeElement.dataset.day);
const shownMonths = (data) => data.visible().map(({ year, month }) => `${year}-${month + 1}`);

describe('the date range field', () => {
    let observers;

    beforeEach(() => {
        vi.useFakeTimers();
        ({ observers } = stubResizeObserver());
    });

    describe('what it counts with', () => {
        it('names a day short, and long with its year', () => {
            expect(shortDay(day('2026-10-09'))).toBe('09 Oct');
            expect(longDay(day('2026-10-09'))).toBe('09 Oct 2026');
        });

        it('names two days, each with its year where the years differ', () => {
            expect(daySpan(day('2026-10-09'), day('2026-10-09'))).toBe('09 Oct 2026');
            expect(daySpan(day('2026-09-10'), day('2026-10-09'))).toBe('10 Sep — 09 Oct 2026');
            expect(daySpan(day('2026-12-20'), day('2027-01-05'))).toBe('20 Dec 2026 — 05 Jan 2027');
        });

        it('counts the days of a range, both ends included', () => {
            expect(rangeLength(day('2026-10-09'), day('2026-10-09'))).toBe('1 day');
            expect(rangeLength(day('2026-09-10'), day('2026-10-09'))).toBe('30 days');
        });

        const anchor = (options) => {
            const { year, month } = anchorMonth({ start: null, end: null, today: day('2026-10-26'), minimum: null, maximum: null, count: 2, ...options });

            return `${year}-${month + 1}`;
        };

        it('starts the months at the range’s start', () => {
            expect(anchor({ start: day('2026-10-09'), end: day('2026-11-20') })).toBe('2026-10');
        });

        it('starts them so the range’s end shows, when the whole range does not fit', () => {
            expect(anchor({ start: day('2026-09-10'), end: day('2026-12-09') })).toBe('2026-11');
        });

        it('starts them at today’s month with no range, today kept within the bounds', () => {
            expect(anchor({})).toBe('2026-10');
            expect(anchor({ maximum: day('2026-08-15') })).toBe('2026-7');
            expect(anchor({ minimum: day('2026-12-03') })).toBe('2026-12');
        });

        it('never starts them before the first month it takes, even with no room after it', () => {
            expect(anchor({ minimum: day('2026-12-03'), maximum: day('2026-12-20') })).toBe('2026-12');
        });
    });

    describe('the trigger', () => {
        it('says what to choose while nothing is', () => {
            expect(range().data.shown).toBe('Choose the days');
            expect(range().data.shownLength).toBe('');
        });

        it('shows a range taken and how many days it holds', () => {
            const { data } = range({ from: '2026-10-09', to: '2026-10-20' });

            expect([data.shown, data.shownLength]).toEqual(['09 Oct — 20 Oct 2026', '12 days']);
        });

        it('shows a start alone, and that it has no end where it may have none', () => {
            expect(range({ from: '2026-10-09' }).data.shown).toBe('From 09 Oct 2026');
            expect(range({ from: '2026-10-09', openEnd: true }).data.shown).toBe('From 09 Oct 2026 · no end');
        });

        it('takes no end before the start', () => {
            const { data } = range({ from: '2026-10-09', to: '2026-10-01' });

            expect([data.shown, data.shownLength]).toEqual(['From 09 Oct 2026', '']);
        });

        it('reads the days from the Livewire properties it is bound to', () => {
            const values = { filters_from: '2026-10-09', filters_to: '2026-10-11' };
            const $wire = { $entangle: vi.fn((name) => values[name]) };

            const { data } = range({ fromModel: 'filters_from', toModel: 'filters_to', from: null, to: null }, { magics: { $wire } });

            expect(data.shown).toBe('09 Oct — 11 Oct 2026');
            expect($wire.$entangle).toHaveBeenCalledWith('filters_from');
        });
    });

    describe('opening', () => {
        it('opens two months where the window has room for them, on the range taken, its start focused', () => {
            const { data, dialog } = range({ from: '2026-10-09', to: '2026-10-20' });

            data.show();

            expect(data.open).toBe(true);
            expect(shownMonths(data)).toEqual(['2026-10', '2026-11']);
            expect(dialog.style.top).toBe('138px');
            expect(focusedDay()).toBe(day('2026-10-09'));
        });

        it('opens one month in a narrow window', () => {
            override(window, 'innerWidth', 500);
            const { data } = range();

            data.show();

            expect(shownMonths(data)).toEqual(['2026-10']);
            expect(focusedDay()).toBe(day('2026-10-26'));
        });

        it('knows today from the server’s moment and the time since', () => {
            const { data } = range();

            vi.advanceTimersByTime(10 * 3_600_000);

            expect(data.today()).toBe(day('2026-10-27'));
            expect(data.isToday(day('2026-10-27'))).toBe(true);
        });
    });

    describe('choosing the days', () => {
        it('starts the range with a day, starts it again from a day before, and ends it with a day after', () => {
            const { data, trigger } = range();
            data.show();

            data.pick(day('2026-10-10'));
            expect(data.status).toBe('From 10 Oct 2026 · pick the end date');
            expect(data.from).toBe('');

            data.pick(day('2026-10-05'));
            expect(data.start).toBe(day('2026-10-05'));

            data.pick(day('2026-10-12'));

            expect([data.from, data.to]).toEqual(['2026-10-05', '2026-10-12']);
            expect(data.$dispatch).toHaveBeenCalledWith('rg-admin-range-chosen', { from: '2026-10-05', to: '2026-10-12' });
            expect(data.open).toBe(false);
            expect(document.activeElement).toBe(trigger);
            expect(data.shown).toBe('05 Oct — 12 Oct 2026');
        });

        it('takes a single day as a range of one', () => {
            const { data } = range();
            data.show();

            data.pick(day('2026-10-10'));
            data.pick(day('2026-10-10'));

            expect([data.from, data.to, data.shownLength]).toEqual(['2026-10-10', '2026-10-10', '1 day']);
        });

        it('stays open in its panel once a range is chosen, and starts a new one with the next day', () => {
            const { data } = range({ inline: true });

            data.pick(day('2026-10-05'));
            data.pick(day('2026-10-12'));

            expect(data.status).toBe('05 Oct — 12 Oct 2026 · 8 days');

            data.pick(day('2026-10-20'));

            expect([data.start, data.end]).toEqual([day('2026-10-20'), null]);
            expect([data.from, data.to]).toEqual(['2026-10-05', '2026-10-12']);
        });

        it('takes a start alone where the range may have no end, and no end on asking', () => {
            const { data } = range({ openEnd: true });
            data.show();
            expect(data.status).toBe('Pick the first day');

            data.pick(day('2026-10-05'));

            expect([data.from, data.to]).toEqual(['2026-10-05', '']);
            expect(data.$dispatch).toHaveBeenLastCalledWith('rg-admin-range-chosen', { from: '2026-10-05', to: '' });
            expect(data.status).toBe('Pick the end date, or close for no end');

            data.noEnd();

            expect(data.open).toBe(false);
            expect(data.shown).toBe('From 05 Oct 2026 · no end');
        });

        it('says what to pick first', () => {
            expect(range().data.status).toBe('Pick the start date');
        });

        it('takes no day outside the bounds', () => {
            const { data } = range({ min: '2026-10-10', max: '2026-10-20' });

            data.pick(day('2026-10-09'));
            data.pick(day('2026-10-21'));

            expect(data.start).toBeNull();
        });

        it('ends a range no more than `most` days on while its end is being chosen', () => {
            const { data } = range({ most: 7 });
            data.pick(day('2026-10-01'));

            expect(data.reachable(day('2026-10-07'))).toBe(true);
            expect(data.reachable(day('2026-10-08'))).toBe(false);

            data.pick(day('2026-10-08'));
            expect(data.end).toBeNull();

            data.pick(day('2026-10-07'));
            expect(data.reachable(day('2026-12-01'))).toBe(true);
        });

        it('shows where the range would end under the pointer, within reach and from the start on', () => {
            const { data } = range({ most: 7 });
            data.pick(day('2026-10-10'));

            data.pointer = day('2026-10-14');
            expect(data.reach).toBe(day('2026-10-14'));
            expect([data.isBetween(day('2026-10-12')), data.isBetween(day('2026-10-14')), data.isReach(day('2026-10-14'))]).toEqual([true, false, true]);
            expect([data.isEdge(day('2026-10-10')), data.isReach(day('2026-10-10'))]).toEqual([true, false]);

            data.pointer = day('2026-10-08');
            expect([data.reach, data.isBetween(day('2026-10-09'))]).toEqual([null, false]);

            data.pointer = day('2026-10-20');
            expect(data.reach).toBeNull();

            data.pick(day('2026-10-12'));
            data.pointer = day('2026-10-14');
            expect([data.reach, data.isBetween(day('2026-10-11')), data.isReach(day('2026-10-12'))]).toEqual([null, true, false]);
        });

        it('names each day for a screen reader with its place in the range', () => {
            const { data } = range();
            data.pick(day('2026-10-10'));
            data.pick(day('2026-10-10'));

            expect(data.dayLabel(day('2026-10-10'))).toBe('Saturday 10 October 2026, the start and the end');
            expect(data.dayLabel(day('2026-10-26'))).toBe('Monday 26 October 2026, today');

            data.pick(day('2026-10-10'));
            data.pick(day('2026-10-12'));

            expect(data.dayLabel(day('2026-10-10'))).toBe('Saturday 10 October 2026, the start');
            expect(data.dayLabel(day('2026-10-12'))).toBe('Monday 12 October 2026, the end');
        });
    });

    describe('closing', () => {
        it('drops a start chosen without an end and leaves the focus where it went', () => {
            const { data } = range({ from: '2026-10-09', to: '2026-10-20' });
            const elsewhere = html('<input>');
            data.show();
            data.pick(day('2026-10-01'));
            elsewhere.focus();

            data.close(false);

            expect([data.open, data.start, data.end]).toEqual([false, day('2026-10-09'), day('2026-10-20')]);
            expect(document.activeElement).toBe(elsewhere);
        });

        it('closes nothing that is not open, nor a calendar drawn in its panel', () => {
            const { data, trigger } = range();
            data.close(true);
            expect(document.activeElement).not.toBe(trigger);

            const inline = range({ inline: true }).data;
            inline.open = true;
            inline.close(true);
            expect(inline.open).toBe(true);
        });
    });

    describe('the months', () => {
        it('steps month by month within the bounds', () => {
            const { data } = range({ min: '2026-09-15', max: '2026-12-10', from: '2026-10-09' });
            data.show();

            expect([data.canStep(-1), data.canStep(1)]).toEqual([true, true]);

            data.step(1);

            expect(shownMonths(data)).toEqual(['2026-11', '2026-12']);
            expect(data.canStep(1)).toBe(false);
        });

        it('moves the focus to a day in the months shown when it was on a day', () => {
            const { data } = range({ from: '2026-10-09' });
            data.show();

            data.step(1);

            expect(focusedDay()).toBe(day('2026-11-01'));
        });

        it('leaves the focus on a button that is no day', () => {
            const { data, months } = range({ from: '2026-10-09' });
            data.show();
            const next = months.querySelector('[data-step]');
            next.focus();

            data.step(1);

            expect(document.activeElement).toBe(next);
        });

        it('fits two months in its panel where it is wide enough, one where it is not', () => {
            const { data, root } = range({ inline: true, from: '2026-10-09' });
            expect(observers[0].observed).toEqual([root]);

            sized(root, { clientWidth: 500 });
            observers[0].callback();
            observers[0].callback();
            vi.advanceTimersByTime(16);
            expect(shownMonths(data)).toEqual(['2026-10', '2026-11']);

            sized(root, { clientWidth: 400 });
            observers[0].callback();
            vi.advanceTimersByTime(16);
            expect(shownMonths(data)).toEqual(['2026-10']);

            data.destroy();
            expect(observers[0].disconnect).toHaveBeenCalled();
        });

        it('keeps its two months while its panel is closed, to show them at once when it opens again', () => {
            const { data, root } = range({ inline: true, from: '2026-10-09' });
            sized(root, { clientWidth: 500 });
            observers[0].callback();
            vi.advanceTimersByTime(16);

            // Closed, the panel leaves the calendar no width; opened, it has the width it had.
            sized(root, { clientWidth: 0 });
            observers[0].callback();
            vi.advanceTimersByTime(16);
            expect(shownMonths(data)).toEqual(['2026-10', '2026-11']);

            sized(root, { clientWidth: 500 });
            observers[0].callback();
            vi.advanceTimersByTime(16);
            expect(shownMonths(data)).toEqual(['2026-10', '2026-11']);
        });

        it('lets go of nothing it never watched', () => {
            expect(() => range().data.destroy()).not.toThrow();
        });
    });

    describe('the keyboard in the days', () => {
        it.each([
            ['ArrowRight', {}, '2026-10-29'],
            ['ArrowLeft', {}, '2026-10-27'],
            ['ArrowUp', {}, '2026-10-21'],
            ['Home', {}, '2026-10-26'],
            ['End', {}, '2026-11-01'],
            ['PageDown', {}, '2026-11-28'],
            ['PageDown', { shiftKey: true }, '2027-10-28'],
        ])('%s %o moves the focus to %s', (name, options, target) => {
            override(window, 'innerWidth', 500);
            const { data } = range({ from: '2026-10-28', to: '2026-10-28' });
            data.show();
            const event = key(name, options);

            data.moveFocus(event);

            expect(event.preventDefault).toHaveBeenCalled();
            expect(focusedDay()).toBe(day(target));
            expect(data.pointer).toBe(day(target));
        });

        it('turns the months only once the focus leaves them', () => {
            const { data } = range({ from: '2026-10-28', to: '2026-10-28' });
            data.show();

            data.moveFocus(key('ArrowDown'));
            expect(shownMonths(data)).toEqual(['2026-10', '2026-11']);

            data.moveFocus(key('PageDown'));
            expect(shownMonths(data)).toEqual(['2026-11', '2026-12']);
            expect(focusedDay()).toBe(day('2026-12-04'));

            data.moveFocus(key('PageUp', { shiftKey: true }));
            expect(shownMonths(data)).toEqual(['2025-12', '2026-1']);
        });

        it('leaves other keys to the browser, and moves nowhere it cannot reach', () => {
            const { data } = range({ from: '2026-10-28', to: '2026-10-28', max: '2026-10-28' });
            data.show();
            const other = key('Enter');
            const past = key('ArrowRight');

            data.moveFocus(other);
            data.moveFocus(past);

            expect(other.preventDefault).not.toHaveBeenCalled();
            expect(past.preventDefault).toHaveBeenCalled();
            expect(focusedDay()).toBe(day('2026-10-28'));
        });

        it('does nothing in months with no day it takes', () => {
            const { data } = range({ max: '2026-09-30' });
            data.step(1);
            const event = key('ArrowRight');

            data.moveFocus(event);

            expect(data.focusTarget()).toBeNull();
            expect(event.preventDefault).not.toHaveBeenCalled();
        });

        it('focuses the first day it takes when no other is in view', () => {
            const { data } = range({ min: '2026-11-03' });
            data.show();

            expect(focusedDay()).toBe(day('2026-11-03'));
        });
    });
});
