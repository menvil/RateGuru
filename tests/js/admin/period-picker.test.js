import { describe, expect, it, vi } from 'vitest';
import { periodPicker } from '../../../resources/js/admin/period-picker.js';
import { box, component, html, sized, stubAlpine } from '../support.js';

// The period picker as filament.pages.elements.period-picker draws it: its trigger over a panel with the presets and
// the date range field drawn in place, whose data Alpine keeps on the field.
function picker({ trigger: at = { top: 100, bottom: 130 } } = {}) {
    const alpine = stubAlpine();
    const root = html(`
        <div>
            <button>Last 30 days</button>
            <div role="dialog"><div class="rg-admin-date-range"><button data-day></button></div></div>
        </div>
    `);
    const [trigger, panel] = root.children;
    const range = alpine.bind(root.querySelector('.rg-admin-date-range'), { reset: vi.fn() });
    const $wire = { applyRange: vi.fn() };
    trigger.getBoundingClientRect = box(at);
    sized(panel, { offsetHeight: 400 });

    return { data: component(periodPicker(), { $root: root, $refs: { trigger, panel }, $wire }), trigger, panel, range, $wire };
}

describe('the period picker', () => {
    it('opens its panel under the trigger, as tall as the room there', () => {
        const { data, panel } = picker();

        data.show();

        expect([data.open, data.upward, panel.style.maxHeight]).toEqual([true, false, '622px']);
    });

    it('opens it over the trigger near the window’s foot', () => {
        const { data } = picker({ trigger: { top: 600, bottom: 630 } });

        data.show();

        expect(data.upward).toBe(true);
    });

    it('sends the range chosen to the page and closes', () => {
        const { data, $wire } = picker();
        data.show();

        data.takeRange({ from: '2026-10-01', to: '2026-10-31' });

        expect($wire.applyRange).toHaveBeenCalledWith('2026-10-01', '2026-10-31');
        expect(data.open).toBe(false);
    });

    it('drops a start picked without an end on closing, back to the trigger', () => {
        const { data, trigger, range } = picker();
        data.show();

        data.close(true);

        expect(range.reset).toHaveBeenCalled();
        expect(document.activeElement).toBe(trigger);
    });

    it('closes leaving the focus where it went, and does nothing when closed', () => {
        const { data, trigger, range, panel } = picker();
        const day = panel.querySelector('[data-day]');
        data.show();
        day.focus();

        data.close(false);
        data.close(true);

        expect(range.reset).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(day);
        expect(document.activeElement).not.toBe(trigger);
    });
});
