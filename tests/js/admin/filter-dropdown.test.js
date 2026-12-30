import { beforeEach, describe, expect, it, vi } from 'vitest';
import { filterDropdown } from '../../../resources/js/admin/filter-dropdown.js';
import { box, component, html, override, sized } from '../support.js';

// A filter as x-admin.ui.filter-dropdown draws it: its button over a menu of the values, the chosen one checked.
function filter({ selected = 'all', trigger: at = { top: 100, bottom: 130 }, panel: sides = { left: 100, right: 340 } } = {}) {
    const root = html(`
        <div>
            <button>Status: All</button>
            <div role="menu">
                ${['all', 'draft', 'published'].map((value) => `<button role="menuitemradio" data-value="${value}" aria-checked="${value === selected}"></button>`).join('')}
            </div>
        </div>
    `);
    const [trigger, menu] = root.children;
    trigger.getBoundingClientRect = box(at);
    menu.getBoundingClientRect = box(sides);
    sized(menu, { offsetHeight: 200 });
    const data = component(filterDropdown({ selected, triggers: { all: 'Status: All', draft: 'Status: Draft', published: 'Status: Published' } }), {
        $refs: { trigger, menu },
    });

    return { data, trigger, menu, items: [...menu.children] };
}

describe('a filter dropdown', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        override(document.documentElement, 'clientWidth', 1024);
    });

    it('opens under its button and focuses the value chosen once it is placed there', () => {
        const { data, menu, items } = filter({ selected: 'draft' });

        data.show();

        expect([data.expanded, data.upward]).toEqual([true, false]);
        expect(menu.style.maxHeight).toBe('622px');
        expect(document.activeElement).not.toBe(items[1]);

        vi.advanceTimersByTime(16);

        expect(document.activeElement).toBe(items[1]);
    });

    it('focuses the first value where none is checked', () => {
        const { data, items } = filter({ selected: 'gone' });

        data.show();
        vi.advanceTimersByTime(16);

        expect(document.activeElement).toBe(items[0]);
    });

    it('opens over its button near the window’s foot', () => {
        const { data } = filter({ trigger: { top: 600, bottom: 630 } });

        data.show();

        expect(data.upward).toBe(true);
    });

    it('moves back inside the window’s side, and stays put inside it', () => {
        const wide = filter({ panel: { left: 900, right: 1164 } });
        wide.data.show();
        // `-156px 0` as the browser reads it back: no move down.
        expect(wide.menu.style.translate).toBe('-156px');

        const inside = filter();
        inside.menu.style.translate = '-20px 0';
        inside.data.show();
        expect(inside.menu.style.translate).toBe('');
    });

    it('moves through the values with the arrows, round from either end', () => {
        const { data, items } = filter();
        items[0].focus();

        data.step(-1);
        expect(document.activeElement).toBe(items[2]);

        data.step(1);
        expect(document.activeElement).toBe(items[0]);
    });

    it('takes the value picked and closes back to its button', () => {
        const { data, trigger } = filter();
        data.show();

        data.pick('published');

        expect([data.selected, data.expanded]).toEqual(['published', false]);
        expect(document.activeElement).toBe(trigger);
    });

    it('closes leaving the focus where it is, and does nothing when closed', () => {
        const { data, trigger, items } = filter();
        data.show();
        vi.advanceTimersByTime(16);

        data.close(false);
        data.close(true);

        expect(data.expanded).toBe(false);
        expect(document.activeElement).toBe(items[0]);
        expect(document.activeElement).not.toBe(trigger);
    });
});
