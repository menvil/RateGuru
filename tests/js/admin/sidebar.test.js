import { beforeEach, describe, expect, it, vi } from 'vitest';
import { sidebar } from '../../../resources/js/admin/sidebar.js';
import { box, component, html, sized } from '../support.js';

// The window as wide as `width`, the queries the sidebar asks answered as a browser of that width would.
const windowOf = (width) => vi.stubGlobal('matchMedia', (query) => ({
    matches: query === '(min-width: 1280px)' ? width >= 1280 : (query.includes('1024px') ? width >= 1024 && width < 1280 : false),
}));

function bar() {
    const close = html('<button>Close</button>');

    return { data: component(sidebar(), { $refs: { close } }), close };
}

const key = (target, options = {}) => ({ target, defaultPrevented: false, preventDefault: vi.fn(), ...options });

describe('the admin’s sidebar', () => {
    beforeEach(() => {
        windowOf(800);
    });

    describe('as an overlay', () => {
        it('opens from a button, says so, and focuses its close button', () => {
            const { data, close } = bar();
            const menu = html('<button>Menu</button>');

            data.show(menu);

            expect(data.open).toBe(true);
            expect(data.$dispatch).toHaveBeenCalledWith('rg-admin-nav-state', { open: true });
            expect(document.activeElement).toBe(close);
        });

        it('closes back to the button that opened it, or leaves the focus be', () => {
            const { data } = bar();
            const menu = html('<button>Menu</button>');
            data.show(menu);

            data.hide();

            expect(data.$dispatch).toHaveBeenLastCalledWith('rg-admin-nav-state', { open: false });
            expect(document.activeElement).toBe(menu);

            data.show();
            data.hide(false);

            expect(document.activeElement).not.toBe(menu);
        });

        it('closes nothing that is not open', () => {
            const { data } = bar();

            data.hide();

            expect(data.$dispatch).not.toHaveBeenCalled();
        });
    });

    describe('the rail’s labels', () => {
        const link = () => {
            const element = html('<a data-tooltip="Posts">P</a>');
            element.getBoundingClientRect = box({ top: 200, height: 40 });

            return element;
        };

        it('shows a link’s label beside it while the sidebar is a rail', () => {
            windowOf(1100);
            const { data } = bar();

            data.showTip(link());

            expect(data.tip).toEqual({ text: 'Posts', top: 220, shown: true });

            data.hideTip();
            expect(data.tip.shown).toBe(false);
        });

        it('shows none on a full sidebar, nor over the overlay', () => {
            windowOf(1400);
            const { data } = bar();
            data.showTip(link());
            expect(data.tip.shown).toBe(false);

            windowOf(1100);
            data.show();
            data.showTip(link());
            expect(data.tip.shown).toBe(false);
        });
    });

    describe('its place in the list', () => {
        const nav = ({ current = { top: 100, bottom: 140, height: 40 }, height = 400 } = {}) => {
            const element = html(`<nav><a href="/a"></a>${current ? '<a href="/b" aria-current="page"></a>' : ''}</nav>`);
            element.getBoundingClientRect = box({ top: 0, bottom: height, height });

            if (current) {
                element.querySelector('[aria-current]').getBoundingClientRect = box(current);
            }

            return element;
        };

        it('is put back where it was on the page before', () => {
            sessionStorage.setItem('rg-admin-sidebar-scroll', '120');
            const element = nav();

            bar().data.keepPlace(element);

            expect(element.scrollTop).toBe(120);
        });

        it('moves the page you are on to the middle when it is out of view', () => {
            const element = nav({ current: { top: 600, bottom: 640, height: 40 } });

            bar().data.keepPlace(element);

            expect(element.scrollTop).toBe(420);
        });

        it('moves nothing when the page you are on is in view, or there is none, or the list is not drawn', () => {
            const shown = nav();
            const none = nav({ current: null });
            const hidden = nav({ current: { top: 600, bottom: 640, height: 40 }, height: 0 });
            const { data } = bar();

            [shown, none, hidden].forEach((element) => data.keepPlace(element));

            expect([shown.scrollTop, none.scrollTop, hidden.scrollTop]).toEqual([0, 0, 0]);
        });

        it('is remembered for the next page, rounded', () => {
            const element = sized(nav(), { scrollTop: 87.6 });

            bar().data.rememberPlace(element);

            expect(sessionStorage.getItem('rg-admin-sidebar-scroll')).toBe('88');
        });

        it('opens where it opens when the browser refuses its storage', () => {
            vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
                throw new Error('denied');
            });
            vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
                throw new Error('denied');
            });
            const element = nav();
            const { data } = bar();

            expect(() => data.keepPlace(element)).not.toThrow();
            expect(() => data.rememberPlace(element)).not.toThrow();
            expect(element.scrollTop).toBe(0);
        });
    });

    describe('⌘K to the search', () => {
        it('opens the sidebar first on a narrow window, then focuses the search', () => {
            const search = html('<input id="rg-admin-search">');
            const before = html('<button>Before</button>');
            before.focus();
            const { data } = bar();
            const event = key(document.body);

            data.focusSearch(event);

            expect(event.preventDefault).toHaveBeenCalled();
            expect([data.open, data.trigger]).toEqual([true, before]);
            expect(document.activeElement).toBe(search);
        });

        it('focuses the search on a wide window without opening anything', () => {
            windowOf(1400);
            const search = html('<input id="rg-admin-search">');
            const { data } = bar();

            data.focusSearch(key(document.body));

            expect(data.open).toBe(false);
            expect(document.activeElement).toBe(search);
        });

        it.each([
            ['a page without the search', () => key(document.body), false],
            ['a key already taken', () => key(document.body, { defaultPrevented: true }), true],
            ['a rich text editor', () => key({ isContentEditable: true }), true],
            ['an open dialog', () => key(html('<div aria-modal="true"><input></div>').firstElementChild), true],
        ])('leaves the key to %s', (_, event, withSearch) => {
            if (withSearch) {
                html('<input id="rg-admin-search">');
            }

            const { data } = bar();
            const pressed = event();

            data.focusSearch(pressed);

            expect(pressed.preventDefault).not.toHaveBeenCalled();
            expect(data.open).toBe(false);
        });
    });
});
