import { describe, expect, it } from 'vitest';
import { radioGroup, steppedChoice } from '../../../resources/js/admin/radio-group.js';
import { component, html } from '../support.js';

const VALUES = ['day', 'week', 'month'];

// The group as x-admin.ui.segmented draws it, each radio checked as Alpine draws it before the next tick.
function group(selected = 'week') {
    const root = html(`<div role="radiogroup">${VALUES.map((value) => `<button role="radio" data-value="${value}"></button>`).join('')}</div>`);
    const radios = [...root.children];
    let data;

    data = component(radioGroup({ selected, values: VALUES }), {
        $root: root,
        $nextTick: (callback) => {
            radios.forEach((radio) => radio.setAttribute('aria-checked', String(radio.dataset.value === data.selected)));
            callback();
        },
    });

    return { data, radios };
}

describe('a radio group of the kit’s', () => {
    it.each([
        ['week', 1, 'month'],
        ['month', 1, 'day'],
        ['day', -1, 'month'],
        ['gone', 1, 'week'],
    ])('steps from %s by %i to %s', (current, by, next) => {
        expect(steppedChoice(VALUES, current, by)).toBe(next);
    });

    it('moves the choice with the arrows, and the focus with it', () => {
        const { data, radios } = group('week');

        data.move(1);

        expect(data.selected).toBe('month');
        expect(document.activeElement).toBe(radios[2]);

        data.move(1);
        expect(document.activeElement).toBe(radios[0]);
    });

    it('chooses a value clicked, focusing it', () => {
        const { data, radios } = group('week');

        data.choose('day');

        expect(data.selected).toBe('day');
        expect(document.activeElement).toBe(radios[0]);
    });
});
