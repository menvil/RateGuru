import { describe, expect, it, vi } from 'vitest';
import { offsetValue, studioOffsetField, typedOffset } from '../../../resources/js/admin/studio-offset-field.js';
import { component, html, settle } from '../support.js';

const UNITS = { min: 60, h: 3600, d: 86400 };

// The field as livewire.admin.studio-plan-offset-field draws it: its input and its units, one radio group, each unit
// checked as Alpine draws it before the next tick.
function offset({ seconds = 5400, unit = 'h', save = vi.fn(async () => undefined) } = {}) {
    const root = html(`<div><input>${Object.keys(UNITS).map((name) => `<button role="radio" data-unit="${name}"></button>`).join('')}</div>`);
    const input = root.querySelector('input');
    const radios = [...root.querySelectorAll('[role=radio]')];
    let data;

    data = component(studioOffsetField({ seconds, unit, units: UNITS, save }), {
        $root: root,
        $nextTick: (callback) => {
            radios.forEach((radio) => radio.setAttribute('aria-checked', String(radio.dataset.unit === data.unit)));
            callback();
        },
    });
    input.value = data.value;

    return { data, input, radios, save };
}

describe('a moment after the post on the Timing tabs', () => {
    it('shows seconds in a unit to two places', () => {
        expect([offsetValue(5400, 3600), offsetValue(600, 3600), offsetValue(0, 60)]).toEqual(['1.5', '0.17', '0']);
    });

    it.each([
        ['1,5', 3600, 5400],
        [' 2 ', 60, 120],
        ['0', 86400, 0],
        ['2h', 3600, null],
        ['', 60, null],
        ['-1', 60, null],
        ['Infinity', 60, null],
        // A number, but past what can be counted in seconds: no moment the server can take.
        ['1e308', 60, null],
        ['1e20', 60, null],
    ])('reads %o typed in units of %i seconds as %o', (text, perUnit, seconds) => {
        expect(typedOffset(text, perUnit)).toBe(seconds);
    });

    it('saves a new moment, and shows the moment the plan has once it is saved', async () => {
        const { data, input, save } = offset();
        input.value = '2';

        data.commit(input);
        expect(save).toHaveBeenCalledWith(7200);

        data.seconds = 7200;
        await settle();
        expect(input.value).toBe('2');
    });

    it('shows the moment it has again when the save fails', async () => {
        const { data, input } = offset({ save: vi.fn(async () => Promise.reject(new Error('offline'))) });
        input.value = '3';

        data.commit(input);
        await settle();

        expect(input.value).toBe('1.5');
    });

    it('takes a save that answers nothing at once', async () => {
        const { data, input, save } = offset({ save: vi.fn(() => undefined) });
        input.value = '1';

        data.commit(input);
        await settle();

        expect(save).toHaveBeenCalledWith(3600);
        expect(input.value).toBe('1.5');
    });

    it('goes back to the moment it has for anything but a new one', () => {
        const { data, input, save } = offset();

        input.value = '2h';
        data.commit(input);
        expect(input.value).toBe('1.5');

        input.value = '1,5';
        data.commit(input);
        expect(input.value).toBe('1.5');

        input.value = '1e308';
        data.commit(input);
        expect(input.value).toBe('1.5');

        expect(save).not.toHaveBeenCalled();
    });

    it('moves through the units with the arrows, round from either end, the focus following', () => {
        const { data, radios } = offset({ unit: 'd' });

        data.move(1);
        expect([data.unit, document.activeElement]).toEqual(['min', radios[0]]);

        data.move(-1);
        expect(data.unit).toBe('d');

        data.choose('h');
        expect([data.value, document.activeElement]).toEqual(['1.5', radios[1]]);
    });

    it('moves from minutes in a unit it does not know', () => {
        const { data } = offset({ unit: 'week' });

        data.move(1);

        expect(data.unit).toBe('h');
    });
});
