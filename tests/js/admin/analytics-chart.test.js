import { describe, expect, it } from 'vitest';
import { analyticsChart, barAt, steppedBar } from '../../../resources/js/admin/analytics-chart.js';
import { box, component, html } from '../support.js';

// Overview's chart as filament.pages.analytics.overview draws it: four bars over a box 400 wide, the busiest one's
// figure in the readout.
function chart() {
    const bars = html(`<div>${['Mon · 10', 'Tue · 40', 'Wed · 25', 'Thu · 5'].map((title) => `<div data-title="${title}"></div>`).join('')}</div>`);
    const readout = html('<p data-peak="Tue · 40"></p>');
    bars.getBoundingClientRect = box({ left: 100, width: 400 });

    return component(analyticsChart({ count: 4 }), { $refs: { bars, readout } });
}

describe('the chart on Analytics → Overview', () => {
    it.each([
        [100, 0],
        [199, 0],
        [200, 1],
        [499, 3],
        [40, 0],
        [900, 3],
    ])('points at a whole column: x %i is bar %i', (x, bar) => {
        expect(barAt(x, { left: 100, width: 400 }, 4)).toBe(bar);
    });

    it.each([
        [null, 1, 0],
        [null, -1, 3],
        [1, 1, 2],
        [3, 1, 3],
        [0, -1, 0],
    ])('steps from bar %o by %i to bar %i', (at, by, next) => {
        expect(steppedBar(at, by, 4)).toBe(next);
    });

    it('says the busiest bar’s count while none is picked', () => {
        expect(chart().readout).toBe('Tue · 40');
    });

    it('says the count of the bar pointed at or tapped', () => {
        const data = chart();

        data.pick({ clientX: 320 });

        expect(data.readout).toBe('Wed · 25');
    });

    it('says the count of the bar the arrows move to', () => {
        const data = chart();

        data.step(-1);
        expect(data.readout).toBe('Thu · 5');

        data.step(-1);
        expect(data.readout).toBe('Wed · 25');
    });
});
