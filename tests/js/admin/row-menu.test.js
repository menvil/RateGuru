import { describe, expect, it } from 'vitest';
import { menuPlacement, rowMenu } from '../../../resources/js/admin/row-menu.js';
import { alpineScope, box, component, html, sized } from '../support.js';

const WINDOW = { innerWidth: 1024, innerHeight: 768 };

// A row's menu as x-admin.ui.row-menu draws it: its button, and the menu hidden under it with an item that cannot be
// chosen between two that can.
function menuAt(trigger = { top: 100, bottom: 130, right: 900 }) {
    const root = html(`
        <div>
            <button>More actions</button>
            <div role="menu" hidden>
                <button role="menuitem">Edit</button>
                <div role="separator"></div>
                <button role="menuitem" aria-disabled="true">Delete</button>
                <button role="menuitem">Archive</button>
            </div>
        </div>
    `);
    const [button, menu] = root.children;
    button.getBoundingClientRect = box(trigger);
    sized(menu, { offsetHeight: 120, offsetWidth: 264 });

    return { button, menu, items: [...menu.querySelectorAll('[role=menuitem]')], refs: { trigger: button, menu } };
}

const scroll = () => window.dispatchEvent(new Event('scroll'));

describe('a row’s menu', () => {
    describe('where it goes', () => {
        it('goes under its button, right-aligned with it, where it fits', () => {
            expect(menuPlacement({ top: 100, bottom: 130, right: 900 }, 200, 264, WINDOW)).toEqual({
                maxHeight: '',
                overflowY: '',
                top: '136px',
                bottom: 'auto',
                right: '124px',
            });
        });

        it('goes over its button where it fits only there', () => {
            expect(menuPlacement({ top: 700, bottom: 730, right: 900 }, 200, 264, WINDOW)).toMatchObject({ top: 'auto', bottom: '74px', maxHeight: '' });
        });

        it('fitting neither way, takes the roomier side and scrolls', () => {
            expect(menuPlacement({ top: 300, bottom: 330, right: 900 }, 500, 264, WINDOW)).toMatchObject({ top: '336px', maxHeight: '424px', overflowY: 'auto' });
            expect(menuPlacement({ top: 450, bottom: 480, right: 900 }, 500, 264, WINDOW)).toMatchObject({ bottom: '324px', maxHeight: '436px', overflowY: 'auto' });
        });

        it('never goes past the window’s left edge, nor its right', () => {
            expect(menuPlacement({ top: 100, bottom: 130, right: 100 }, 200, 264, WINDOW).right).toBe('752px');
            expect(menuPlacement({ top: 100, bottom: 130, right: 1030 }, 200, 264, WINDOW).right).toBe('8px');
        });
    });

    describe('opening and moving through it', () => {
        it('opens placed under its button, on its first item', () => {
            const { menu, items, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });

            data.show();

            expect(data.expanded).toBe(true);
            expect(menu.hidden).toBe(false);
            expect([menu.style.top, menu.style.right]).toEqual(['136px', '124px']);
            expect(document.activeElement).toBe(items[0]);
        });

        it('opens on its last item from the Up key', () => {
            const { items, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });

            data.show(true);

            expect(document.activeElement).toBe(items[2]);
        });

        it('moves through its items with the arrows, round from either end', () => {
            const { items, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();

            data.step(-1);
            expect(document.activeElement).toBe(items[2]);

            data.step(1);
            data.step(1);
            expect(document.activeElement).toBe(items[1]);
        });

        it('scrolls itself to an item out of its sight, and to its top for the first', () => {
            const { menu, items, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();
            menu.getBoundingClientRect = box({ top: 100, bottom: 200 });
            menu.scrollTop = 50;

            items[2].getBoundingClientRect = box({ top: 210, bottom: 240 });
            data.reach(items[2]);
            expect(menu.scrollTop).toBe(96);

            items[1].getBoundingClientRect = box({ top: 80, bottom: 110 });
            data.reach(items[1]);
            expect(menu.scrollTop).toBe(70);

            items[1].getBoundingClientRect = box({ top: 120, bottom: 150 });
            data.reach(items[1]);
            expect(menu.scrollTop).toBe(70);

            data.reach(items[0]);
            expect(menu.scrollTop).toBe(0);
        });

        it('opens with nothing to focus when it holds no item', () => {
            const { menu, button, refs } = menuAt();
            menu.innerHTML = '';
            const data = component(rowMenu(), { $refs: refs });
            button.focus();

            data.show();

            expect(data.expanded).toBe(true);
            expect(document.activeElement).toBe(button);
        });
    });

    describe('closing', () => {
        it('closes on an item chosen, back to its button', () => {
            const { menu, button, items, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();

            data.chose({ target: items[2] });

            expect([data.expanded, menu.hidden]).toEqual([false, true]);
            expect(document.activeElement).toBe(button);
        });

        it('stays open on an item that cannot be chosen, or on what is no item', () => {
            const { menu, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();

            data.chose({ target: menu.querySelector('[aria-disabled=true]') });
            data.chose({ target: menu.querySelector('[role=separator]') });

            expect(data.expanded).toBe(true);
        });

        it('stays open on a scroll that leaves its button where it was', () => {
            const { refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();

            scroll();

            expect(data.expanded).toBe(true);
        });

        it('closes on a scroll that moves its button, leaving the focus where it is', () => {
            const { button, items, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();

            button.getBoundingClientRect = box({ top: 60, bottom: 90, right: 900 });
            scroll();

            expect(data.expanded).toBe(false);
            expect(document.activeElement).toBe(items[0]);
        });

        it('closes when the window is resized', () => {
            const { refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();

            window.dispatchEvent(new Event('resize'));

            expect(data.expanded).toBe(false);
        });

        it('listens to no scroll once closed', () => {
            const { button, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            data.show();
            data.close(false);
            data.show();
            data.close(false);

            data.expanded = true;
            button.getBoundingClientRect = box({ top: 60, bottom: 90, right: 900 });
            scroll();
            window.dispatchEvent(new Event('resize'));

            expect(data.expanded).toBe(true);
        });

        it('does nothing when closed already, and closes quietly when it goes', () => {
            const { button, refs } = menuAt();
            const data = component(rowMenu(), { $refs: refs });
            const elsewhere = html('<input>');
            elsewhere.focus();

            data.close(true);
            expect(document.activeElement).toBe(elsewhere);

            data.show();
            data.destroy();

            expect(data.expanded).toBe(false);
            expect(document.activeElement).not.toBe(button);
        });
    });

    describe('two on one page', () => {
        // Two menus inside the page's own x-data, as on every admin page, each `this` merged with that outer scope
        // as Alpine merges it.
        const twoMenus = () => {
            const page = {};
            const [one, two] = [menuAt({ top: 100, bottom: 130, right: 900 }), menuAt({ top: 300, bottom: 330, right: 900 })];

            return {
                page,
                one: { ...one, data: alpineScope(component(rowMenu(), { $refs: one.refs }), page) },
                two: { ...two, data: alpineScope(component(rowMenu(), { $refs: two.refs }), page) },
            };
        };

        // The second's button is clicked while the first is open: its own click opens it, then the click reaches the
        // page and closes the first as a click outside it.
        const openTheSecond = ({ one, two }) => {
            one.data.show();
            two.data.show();
            one.data.close(false);
        };

        it('keep their state to themselves, nothing of it on the page’s scope', () => {
            const menus = twoMenus();

            openTheSecond(menus);

            expect(Object.keys(menus.page)).toEqual([]);
        });

        it('close the second on a scroll that moves its button, once the first has closed', () => {
            const menus = twoMenus();
            openTheSecond(menus);

            menus.two.button.getBoundingClientRect = box({ top: 260, bottom: 290, right: 900 });
            scroll();

            expect(menus.two.data.expanded).toBe(false);
            expect(menus.two.menu.hidden).toBe(true);
        });

        it('close the second on a resize once the first has closed', () => {
            const menus = twoMenus();
            openTheSecond(menus);

            window.dispatchEvent(new Event('resize'));

            expect(menus.two.data.expanded).toBe(false);
        });

        it('keep the second open on a scroll that moves only the first one’s button', () => {
            const menus = twoMenus();
            openTheSecond(menus);

            menus.one.button.getBoundingClientRect = box({ top: 60, bottom: 90, right: 900 });
            scroll();

            expect(menus.two.data.expanded).toBe(true);
        });
    });
});
