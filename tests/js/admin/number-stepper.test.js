import { describe, expect, it } from 'vitest';
import { isWhole, numberStepper, steppedValue } from '../../../resources/js/admin/number-stepper.js';
import { component, html } from '../support.js';

// The stepper as x-admin.ui.number-stepper draws it: its field, with what the field tells its listeners.
function stepper({ min = null, max = null, value = '5' } = {}) {
    const input = html(`<input value="${value}">`);
    const told = [];
    input.addEventListener('input', () => told.push(['input', input.value]));
    input.addEventListener('change', () => told.push(['change', input.value]));

    return { data: component(numberStepper({ min, max }), { $refs: { input } }), input, told };
}

describe('the number stepper', () => {
    it.each([
        ['12', true],
        [' -3 ', true],
        [7, true],
        ['', false],
        ['-', false],
        ['1.5', false],
        ['4a', false],
    ])('takes %o as a whole number: %s', (text, whole) => {
        expect(isWhole(text)).toBe(whole);
        expect(component(numberStepper({ min: null, max: null })).whole(text)).toBe(whole);
    });

    it.each([
        ['5', 1, null, null, 6],
        ['5', -1, 0, 10, 4],
        ['0', -1, 0, null, 0],
        ['10', 1, null, 10, 10],
        ['', 1, 3, null, 4],
        ['abc', 1, null, null, 1],
        ['7px', 1, null, null, 8],
        ['-20', 1, -5, 5, -5],
    ])('steps %o by %i within %o and %o to %i', (text, by, min, max, next) => {
        expect(steppedValue(text, by, min, max)).toBe(next);
    });

    it('steps the field and tells it, as typing does, input then change', () => {
        const { data, input, told } = stepper({ min: 0, max: 6 });

        data.step(1);
        data.step(1);

        expect(input.value).toBe('6');
        expect(told).toEqual([['input', '6'], ['change', '6'], ['input', '6'], ['change', '6']]);
    });

    it('starts from its least where the field holds no number', () => {
        const { data, input } = stepper({ min: 3, value: '' });

        data.step(-1);

        expect(input.value).toBe('3');
    });

    it('gives a field left without a number its last one back, or the one it was drawn with', () => {
        const { data, input } = stepper({ value: '5' });
        input.value = '';

        data.restore(input);
        expect(input.value).toBe('5');

        data.kept = '9';
        input.value = '-';
        data.restore(input);
        expect(input.value).toBe('9');
    });
});
