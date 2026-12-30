import { beforeEach, describe, expect, it, vi } from 'vitest';
import { gameFlowGoal } from '../../../resources/js/admin/game-flow-goal.js';
import { box, component, html, sized } from '../support.js';

// The flow's goal as filament.pages.games.flow.goal draws it: Change over the list of goals, the flow's own selected.
function goal({ selected = 1, trigger: at = { top: 100, bottom: 130 } } = {}) {
    const root = html(`
        <div>
            <button>Change</button>
            <div role="listbox">
                ${['Sign up', 'Vote', 'Share'].map((name, index) => `<div role="option" tabindex="-1" aria-selected="${index === selected}">${name}</div>`).join('')}
            </div>
        </div>
    `);
    const [trigger, menu] = root.children;
    trigger.getBoundingClientRect = box(at);
    sized(menu, { offsetHeight: 200 });

    return { data: component(gameFlowGoal(), { $refs: { trigger, menu } }), trigger, menu, options: [...menu.children] };
}

describe('a game flow’s goal', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    it('opens the goals under Change and focuses the flow’s own once they are placed', () => {
        const { data, menu, options } = goal();

        data.show();

        expect([data.open, data.upward, menu.style.maxHeight]).toEqual([true, false, '622px']);

        vi.advanceTimersByTime(16);

        expect(document.activeElement).toBe(options[1]);
    });

    it('opens over Change near the window’s foot, on the first goal where none is the flow’s', () => {
        const { data, options } = goal({ selected: -1, trigger: { top: 600, bottom: 630 } });

        data.show();
        vi.advanceTimersByTime(16);

        expect(data.upward).toBe(true);
        expect(document.activeElement).toBe(options[0]);
    });

    it('moves through the goals with the arrows, round from either end', () => {
        const { data, options } = goal();
        options[2].focus();

        data.step(1);
        expect(document.activeElement).toBe(options[0]);

        data.step(-1);
        expect(document.activeElement).toBe(options[2]);
    });

    it('closes back to Change, or leaving the focus where it is', () => {
        const { data, trigger, options } = goal();
        data.show();
        vi.advanceTimersByTime(16);

        data.close(false);
        expect(document.activeElement).toBe(options[1]);

        data.close(true);
        expect(document.activeElement).toBe(options[1]);

        data.show();
        data.close(true);
        expect([data.open, document.activeElement]).toEqual([false, trigger]);
    });
});
