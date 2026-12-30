import { describe, expect, it, vi } from 'vitest';
import { analyticsChoice, radioTarget } from '../../../resources/js/admin/analytics-choice.js';
import { component, html, settle } from '../support.js';

// Retention's cohorts as filament.pages.analytics.retention draws them, the choice drawn again once the page sets it.
function cohorts(checked = 0, answer = async () => {}) {
    const group = html(`<div role="radiogroup">${['week', 'month', 'source'].map((value, index) => `<button role="radio" data-value="${value}" aria-checked="${index === checked}"></button>`).join('')}</div>`);
    const radios = [...group.children];
    const draw = (value) => radios.forEach((radio) => radio.setAttribute('aria-checked', String(radio.dataset.value === value)));
    const $wire = { $set: vi.fn(async (name, value) => answer(value, draw)) };

    return { data: component(analyticsChoice('dim'), { $el: group, $wire }), radios, $wire };
}

describe('a radio group on an Analytics tab', () => {
    it.each([
        ['first', 2, 0],
        ['last', 0, 2],
        [1, 2, 0],
        [-1, 0, 2],
        [1, 0, 1],
    ])('moves %s from radio %i to radio %i', (to, at, next) => {
        expect(radioTarget(to, at, 3)).toBe(next);
    });

    it('chooses through the page’s property, the focus following once it is drawn', async () => {
        const { data, radios, $wire } = cohorts(0, async (value, draw) => draw(value));
        radios[0].focus();

        data.move(1);
        await settle();

        expect($wire.$set).toHaveBeenCalledWith('dim', 'month');
        expect(document.activeElement).toBe(radios[1]);
    });

    it('starts from the first with none checked, and asks nothing for the one checked', () => {
        const { data, $wire } = cohorts(-1);

        data.move('last');
        expect($wire.$set).toHaveBeenCalledWith('dim', 'source');

        const checked = cohorts(0);
        checked.data.move('first');
        expect(checked.$wire.$set).not.toHaveBeenCalled();
    });

    it('leaves the focus where it went meanwhile', async () => {
        const elsewhere = html('<input>');
        const { data, radios } = cohorts(0, async (value, draw) => {
            elsewhere.focus();
            draw(value);
        });
        radios[0].focus();

        data.move(1);
        await settle();

        expect(document.activeElement).toBe(elsewhere);
    });

    it('focuses the choice drawn when the focus had gone with the old one', async () => {
        const { data, radios } = cohorts(0, async (value, draw) => draw(value));

        data.move(-1);
        await settle();

        expect(document.activeElement).toBe(radios[2]);
    });

    it('leaves everything as it was when the request fails', async () => {
        const { data, radios } = cohorts(0, async () => {
            throw new Error('offline');
        });
        radios[0].focus();

        data.move(1);
        await settle();

        expect(document.activeElement).toBe(radios[0]);
    });
});
