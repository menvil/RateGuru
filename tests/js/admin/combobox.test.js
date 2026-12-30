import { beforeEach, describe, expect, it, vi } from 'vitest';
import { combobox, listRoom, matchesTerm } from '../../../resources/js/admin/combobox.js';
import { box, component, html, override, watcher } from '../support.js';

const OPTIONS = [
    { value: 'en', label: 'English', search: 'english en' },
    { value: 'de', label: 'German', search: 'german deutsch de' },
    { value: 'fr', label: 'French', search: 'french français fr' },
];

// The combobox as x-admin.ui.combobox draws it: the trigger, the search and the list, its options shown or hidden and
// the active one marked as Alpine draws them before each next tick.
function combo({ selected = 'en', trigger: at = { top: 100, bottom: 130 } } = {}) {
    const root = html(`
        <div>
            <button>English</button>
            <input>
            <div role="listbox">
                ${OPTIONS.map((option) => `<div role="option" data-value="${option.value}">${option.label}</div>`).join('')}
            </div>
        </div>
    `);
    const [trigger, search, list] = root.children;
    const options = [...list.children];
    const watch = watcher();
    let data;

    const draw = () => options.forEach((option, index) => {
        option.style.display = data.matches(OPTIONS[index].search) ? '' : 'none';
        option.dataset.active = String(data.active === option.dataset.value);
    });

    trigger.getBoundingClientRect = box(at);
    data = component(combobox({
        selected,
        display: Object.fromEntries(OPTIONS.map((option) => [option.value, option.label])),
        searches: Object.fromEntries(OPTIONS.map((option) => [option.value, option.search])),
    }), {
        $root: root,
        $refs: { trigger, search, list },
        $watch: watch.$watch,
        $nextTick: (callback) => {
            draw();
            callback();
        },
    });
    data.init();
    draw();

    // Typed in the search: Alpine tells the watcher on its next tick.
    const type = (term) => {
        data.term = term;
        watch.changed('term', term);
    };

    return { data, root, trigger, search, options, type };
}

describe('the searchable combobox', () => {
    let revealed;

    beforeEach(() => {
        revealed = vi.fn();
        override(Element.prototype, 'scrollIntoView', function () {
            revealed(this);
        });
    });

    describe('what it counts with', () => {
        it('matches every option with nothing typed, and the rest by the trimmed, lower-cased term', () => {
            expect(matchesTerm('  ', 'german de')).toBe(true);
            expect(matchesTerm(' GER ', 'german de')).toBe(true);
            expect(matchesTerm('fr', 'german de')).toBe(false);
        });

        const room = { ceiling: 0, floor: 768 };

        it('opens the list under the trigger where it has the room it wants, never over 340', () => {
            expect(listRoom({ top: 100, bottom: 130 }, room, 5)).toEqual({ upward: false, room: 340 });
        });

        it('opens it over the trigger where the room under is short and over longer', () => {
            expect(listRoom({ top: 600, bottom: 630 }, room, 5)).toEqual({ upward: true, room: 340 });
            expect(listRoom({ top: 300, bottom: 330 }, { ceiling: 0, floor: 520 }, 10)).toEqual({ upward: true, room: 212 });
        });

        it('stays under where the list is short enough, and is never under 132 tall', () => {
            expect(listRoom({ top: 570, bottom: 600 }, room, 1)).toEqual({ upward: false, room: 132 });
        });
    });

    describe('opening', () => {
        it('opens on the chosen option, the search empty and focused, the option in sight', () => {
            const { data, search, options } = combo({ selected: 'de' });
            data.term = 'old';

            data.show();

            expect([data.expanded, data.upward, data.room, data.term, data.active]).toEqual([true, false, 340, '', 'de']);
            expect(document.activeElement).toBe(search);
            expect(revealed).toHaveBeenCalledWith(options[1]);
        });

        it('opens over the trigger near the window’s foot', () => {
            const { data } = combo({ trigger: { top: 600, bottom: 630 } });

            data.show();

            expect(data.upward).toBe(true);
        });
    });

    describe('the search', () => {
        it('filters the list, the active option moving to the first one shown', () => {
            const { data, type } = combo();
            data.show();

            type('ger');

            expect(data.shown().map((option) => option.dataset.value)).toEqual(['de']);
            expect(data.active).toBe('de');
            expect(data.anyShown).toBe(true);
        });

        it('keeps the active option while it is shown', () => {
            const { data, type } = combo();
            data.show();
            data.move(2);

            type('fr');
            type('');

            expect(data.active).toBe('fr');
        });

        it('says when nothing is shown, with no option active', () => {
            const { data, type } = combo();
            data.show();

            type('zzz');

            expect([data.anyShown, data.active]).toEqual([false, null]);
        });
    });

    describe('moving and choosing', () => {
        it('moves through the options shown, held at either end', () => {
            const { data } = combo();
            data.show();

            data.move(1);
            expect(data.active).toBe('de');

            data.move(5);
            expect(data.active).toBe('fr');

            data.move(-9);
            expect(data.active).toBe('en');
        });

        it('starts from the first option shown when the active one is not', () => {
            const { data } = combo();
            data.active = 'gone';

            data.move(1);

            expect(data.active).toBe('en');
        });

        it('has nothing to move to with nothing shown', () => {
            const { data, type } = combo();
            data.show();
            type('zzz');

            data.move(1);

            expect(data.active).toBeNull();
        });

        it('takes another value after telling the page, back on the trigger', () => {
            const { data, root, trigger } = combo();
            const heard = vi.fn();
            root.addEventListener('choose', (event) => heard(event.detail));
            data.show();

            data.pick('fr');

            expect(heard).toHaveBeenCalledWith({ value: 'fr' });
            expect([data.selected, data.expanded]).toEqual(['fr', false]);
            expect(document.activeElement).toBe(trigger);
        });

        it('keeps its value when the page cancels the choice', () => {
            const { data, root } = combo();
            root.addEventListener('choose', (event) => event.preventDefault());
            data.show();

            data.pick('fr');

            expect(data.selected).toBe('en');
        });

        it('only closes on the value it has, telling nobody', () => {
            const { data, root } = combo();
            const heard = vi.fn();
            root.addEventListener('choose', heard);
            data.show();

            data.pick('en');

            expect(heard).not.toHaveBeenCalled();
            expect(data.expanded).toBe(false);
        });

        it('takes no option where none is active', () => {
            const { data } = combo();
            data.show();

            data.pick(null);
            data.pick(undefined);

            expect(data.expanded).toBe(true);
        });

        it('closes without moving the focus, and does nothing closed', () => {
            const { data, search, trigger } = combo();
            data.show();

            data.close(false);
            expect(document.activeElement).toBe(search);

            data.close(true);
            expect(document.activeElement).not.toBe(trigger);
        });
    });
});
