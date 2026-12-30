import { describe, expect, it, vi } from 'vitest';
import { panelRoom, placePanel, sideShift, windowBars } from '../../../resources/js/admin/placement.js';
import { box, html, sized } from '../support.js';

describe('where the admin’s panels open', () => {
    describe('the room between the window’s bars', () => {
        it('is the whole window without bars', () => {
            expect(windowBars()).toEqual({ ceiling: 0, floor: 768 });
        });

        it('starts under the lowest bar at the top and ends over the highest at the foot', () => {
            html('<div data-admin-ceiling></div>').getBoundingClientRect = box({ bottom: 40 });
            html('<div data-admin-ceiling></div>').getBoundingClientRect = box({ bottom: 64 });
            html('<div data-admin-floor></div>').getBoundingClientRect = box({ top: 720 });
            html('<div data-admin-floor></div>').getBoundingClientRect = box({ top: 700 });

            expect(windowBars()).toEqual({ ceiling: 64, floor: 700 });
        });
    });

    describe('a panel beside its trigger', () => {
        const room = { ceiling: 0, floor: 768 };

        it('opens under the trigger, as tall as the room under it or its own most', () => {
            expect(panelRoom({ top: 100, bottom: 130 }, room, 300, Infinity)).toEqual({ upward: false, maxHeight: 622 });
            expect(panelRoom({ top: 100, bottom: 130 }, room, 300, 400)).toEqual({ upward: false, maxHeight: 400 });
        });

        it('opens over it where the room under is too short and the room over longer', () => {
            expect(panelRoom({ top: 600, bottom: 630 }, room, 300, Infinity)).toEqual({ upward: true, maxHeight: 584 });
        });

        it('stays under it where it fits there, whatever the room over it', () => {
            expect(panelRoom({ top: 600, bottom: 630 }, room, 100, Infinity).upward).toBe(false);
        });

        it('is never less than nothing tall', () => {
            expect(panelRoom({ top: 750, bottom: 760 }, { ceiling: 745, floor: 768 }, 300, Infinity)).toEqual({ upward: false, maxHeight: 0 });
        });

        it.each([
            ['past the left side', { left: 10, right: 200 }, 6],
            ['past the right side', { left: 900, right: 1100 }, -92],
            ['inside the window', { left: 100, right: 400 }, 0],
        ])('moves along %s to be whole in the window', (_, sides, shift) => {
            expect(sideShift(sides, 1024)).toBe(shift);
        });

        it('is placed with its stylesheet’s own most height, and says it opens upward', () => {
            const trigger = html('<button></button>');
            const panel = sized(html('<div style="max-height: 10px"></div>'), { offsetHeight: 300 });
            trigger.getBoundingClientRect = box({ top: 600, bottom: 630 });
            const computed = vi.spyOn(window, 'getComputedStyle').mockReturnValue({ maxHeight: '240px' });

            expect(placePanel(trigger, panel, room)).toBe(true);
            expect(panel.style.maxHeight).toBe('240px');
            expect(computed).toHaveBeenCalledWith(panel);
        });

        it('is as tall as the room where its stylesheet sets no most height', () => {
            const trigger = html('<button></button>');
            const panel = sized(html('<div></div>'), { offsetHeight: 300 });
            trigger.getBoundingClientRect = box({ top: 100, bottom: 130 });

            expect(placePanel(trigger, panel, room)).toBe(false);
            expect(panel.style.maxHeight).toBe('622px');
        });
    });
});
