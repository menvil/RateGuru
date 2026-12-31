import { beforeEach, describe, expect, it, vi } from 'vitest';
import { translationCenter } from '../../../resources/js/admin/translation-center.js';
import { component, html, later, onScreen, override, setVisibility, settle, toastsOf, watcher } from '../support.js';

// A unit as the page sends it: missing unless it has a stored translation.
const unit = (id, fields = {}) => ({
    id,
    dom: `tr-${id}`,
    name: `Unit ${id}`,
    section: 'posts',
    game: '',
    entity: `Unit ${id}`,
    field: null,
    key: `posts.${id}`,
    reference: `English ${id}`,
    max: 20,
    multiline: false,
    placeholders: [],
    stored: '',
    outdated: false,
    fingerprint: `f-${id}`,
    sourceUrl: null,
    change: null,
    previous: null,
    ...fields,
});

// Four rows in the catalog's order: a missing post, a saved post, an outdated game text and a missing game text
// that keeps a placeholder.
const rows = () => [
    unit('a', { name: 'Alpha', entity: 'Alpha' }),
    unit('b', { name: 'Bravo', stored: 'Bravo DE' }),
    unit('c', { name: 'Charlie', section: 'games', game: '7', stored: 'Charlie alt', outdated: true }),
    unit('d', { name: 'Delta', section: 'games', game: '7', max: 10, multiline: true, placeholders: [':name'] }),
];

const CONFIG = {
    locale: 'de',
    label: 'German',
    targets: { de: 'German', fr: 'French' },
    sections: ['posts', 'games'],
    games: ['7'],
    modes: ['all', 'missing', 'outdated'],
    queryLimit: 100,
    sectionLabels: { posts: 'Posts', games: 'Games' },
    // Two rows drawn at a time, so that a handful of units makes more to draw.
    drawnAtOnce: 2,
    generation: null,
};

// The page's Livewire component, every call answered as the test says.
const wireStub = () => ({
    save: vi.fn(),
    suggest: vi.fn(),
    generationStatus: vi.fn(),
    startGeneration: vi.fn(),
    saveGenerated: vi.fn(),
    saveAllGenerated: vi.fn(),
    discardGenerated: vi.fn(),
    context: vi.fn(),
    $set: vi.fn(async () => undefined),
});

// A background generation as the server describes it.
const generationOf = (fields = {}) => ({
    batch: 'b1',
    status: 'completed',
    version: 1,
    counts: { total: 2, pending: 0, ready: 2, failed: 0, skipped: 0, saved: 0, discarded: 0 },
    items: [],
    ...fields,
});

const ready = (id, text, fields = {}) => ({ unit: id, status: 'ready', text, fingerprint: `f-${id}`, generatedAt: '2026-12-30T10:00:00+00:00', ...fields });

let wire;
let watch;
let dispatch;

// The screen as Alpine starts it on a page at `url`: its units in their script, its settings in its x-data.
function start({ units = rows(), url = '/admin/translation-center', config = {}, magics = {} } = {}) {
    history.replaceState(history.state, '', url);
    const root = html(`<div><script type="application/json" data-translation-units>${JSON.stringify(units)}</script></div>`);
    const screen = component(translationCenter({ ...CONFIG, ...config }), { $el: root, $wire: wire, $dispatch: dispatch, $watch: watch.$watch, ...magics });

    screen.init();

    return screen;
}

const field = (id) => html(`<textarea id="tr-${id}-field"></textarea>`);

const search = () => html('<input id="rg-admin-translation-search">');

describe('translation center', () => {
    beforeEach(() => {
        wire = wireStub();
        watch = watcher();
        dispatch = vi.fn();
        override(Element.prototype, 'scrollIntoView', vi.fn());
    });

    describe('where it starts', () => {
        it('takes the search, the section, the game and the mode from the address, and drops the link to one item', () => {
            history.replaceState({ livewire: 'kept' }, '', '/');

            const screen = start({ url: '/admin/translation-center?q=%20%20dogs%20%20&section=games&game=7&mode=outdated&unit=zzz' });

            expect([screen.query, screen.section, screen.game, screen.mode]).toEqual(['dogs', 'games', '7', 'outdated']);
            expect(location.search).toBe('?q=dogs&section=games&game=7&mode=outdated');
            expect(history.state).toEqual({ livewire: 'kept' });
        });

        it('leaves out what the page does not offer', () => {
            const screen = start({ url: '/admin/translation-center?section=nope&game=99&mode=weird' });

            expect([screen.query, screen.section, screen.game, screen.mode]).toEqual(['', '', '', 'all']);
            expect(location.search).toBe('');
        });

        it('keeps no more of the search than the page allows', () => {
            const screen = start({ url: '/admin/translation-center?q=abcdefgh', config: { queryLimit: 5 } });

            expect(screen.query).toBe('abcde');
        });

        it('keeps each filter in the address as it changes, and writes nothing when it is already there', () => {
            const screen = start();
            const replace = vi.spyOn(history, 'replaceState');

            screen.remember();
            expect(replace).not.toHaveBeenCalled();

            screen.section = 'games';
            watch.changed('section');
            screen.game = '7';
            watch.changed('game');
            screen.mode = 'missing';
            watch.changed('mode');
            screen.query = ' delta ';
            watch.changed('query');

            expect(location.search).toBe('?section=games&game=7&mode=missing&q=delta');

            screen.mode = 'all';
            watch.changed('mode');

            expect(location.search).toBe('?section=games&game=7&q=delta');
        });

        it('hands focus back to the target language after a language was switched', () => {
            const trigger = html('<button id="rg-admin-translation-target-trigger"></button>');
            window.rgAdminTranslationCenterRefocus = true;

            start();

            expect(document.activeElement).toBe(trigger);
            expect(window.rgAdminTranslationCenterRefocus).toBeUndefined();
        });
    });

    describe('a link to one item', () => {
        it('loosens the filters that would hide it, then shows, scrolls to and focuses it for a while', () => {
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
            const input = onScreen(field('b'));

            const screen = start({ url: '/admin/translation-center?unit=b&mode=missing&q=zzz' });

            expect([screen.query, screen.mode]).toEqual(['', 'all']);
            expect(screen.linked).toBe('b');
            expect(document.activeElement).toBe(input);
            expect(input.scrollIntoView).toHaveBeenCalledWith({ block: 'center' });

            vi.advanceTimersByTime(4000);

            expect(screen.linked).toBeNull();
        });

        it('lets go of a section or a game that is not the item’s, and keeps the ones that are', () => {
            const other = start({ url: '/admin/translation-center?unit=c&section=posts' });

            expect(other.section).toBe('');

            const same = start({ url: '/admin/translation-center?unit=c&section=games&game=7&mode=missing' });

            expect([same.section, same.game, same.mode]).toEqual(['games', '7', 'all']);

            const game = start({ url: '/admin/translation-center?unit=a&game=7' });

            expect(game.game).toBe('');
        });

        it('leaves filters that already show it as they are', () => {
            const screen = start({ url: '/admin/translation-center?unit=a&section=posts' });

            expect(screen.section).toBe('posts');
            expect(screen.linked).toBe('a');
        });

        it('waits for the field to be drawn, frame by frame, and gives up after thirty', () => {
            const frames = [];
            vi.stubGlobal('requestAnimationFrame', (callback) => frames.push(callback));
            const input = field('a');

            start({ url: '/admin/translation-center?unit=a' });

            expect(document.activeElement).not.toBe(input);
            frames.shift()();
            onScreen(input);
            frames.shift()();

            expect(document.activeElement).toBe(input);

            const hidden = field('b');
            start({ url: '/admin/translation-center?unit=b' });
            let waited = 0;

            while (frames.length > 0) {
                frames.shift()();
                waited++;
            }

            expect(waited).toBe(30);
            expect(document.activeElement).not.toBe(hidden);
        });

        it('is no link for an item the page does not have', () => {
            const screen = start({ url: '/admin/translation-center?unit=nope' });

            expect(screen.linked).toBeNull();
        });
    });

    describe('the figures', () => {
        it('count the stored translations, the missing and the outdated ones', () => {
            const screen = start();

            expect([screen.total, screen.translated, screen.missing, screen.outdated, screen.percentage]).toEqual([4, 2, 2, 1, 50]);
            expect([screen.missingIn('posts'), screen.missingIn('games'), screen.missingInGame('7')]).toEqual([1, 1, 1]);
            expect(screen.figure(12345)).toBe('12,345');
        });

        it('call a language with nothing to translate whole', () => {
            expect(start({ units: [] }).percentage).toBe(100);
        });

        it('count a draft as nothing stored', () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';

            expect(screen.translated).toBe(2);
        });
    });

    describe('one row', () => {
        it('says what it shows: missing, saved, outdated, an edit or an AI suggestion', () => {
            const screen = start();

            expect(['a', 'b', 'c'].map((id) => [screen.state(id), screen.note(id)])).toEqual([
                ['missing', 'Visitors see the English text'],
                ['saved', 'Stored translation'],
                ['outdated', 'Made from older English. Visitors see it until you save.'],
            ]);

            screen.units.a.value = 'Alpha DE';
            screen.units.b.value = 'Bravo 2';

            expect([screen.state('a'), screen.note('a')]).toEqual(['edited', 'Visitors see the English text until you save']);
            expect(screen.note('b')).toBe('Saved version is kept until you save');

            Object.assign(screen.units.a, { ai: true, generatedAt: new Date(2026, 11, 30, 14, 5).toISOString() });
            Object.assign(screen.units.b, { ai: true, generatedAt: 'not a moment' });

            expect([screen.state('a'), screen.note('a')]).toEqual(['ai', 'Generated 14:05 · AI suggestions are drafts until saved.']);
            expect(screen.note('b')).toBe('Generated just now · Saved version is kept until you save.');
        });

        it('writes out when a suggestion was made only for a row that shows one', () => {
            const screen = start();
            const clock = vi.spyOn(Date.prototype, 'toLocaleTimeString');

            ['a', 'b', 'c', 'd'].forEach((id) => screen.note(id));
            expect(clock).not.toHaveBeenCalled();

            Object.assign(screen.units.a, { value: 'Alpha KI', ai: true, generatedAt: new Date(2026, 11, 30, 9, 41).toISOString() });
            expect(screen.note('a')).toBe('Generated 09:41 · AI suggestions are drafts until saved.');
            expect(clock).toHaveBeenCalledTimes(1);
        });

        it('offers the AI action that fits the row, and none over a draft someone typed', () => {
            const screen = start();
            screen.units.d.value = 'Delta :name';
            screen.units.d.ai = true;

            expect(['a', 'b', 'c', 'd'].map((id) => screen.aiLabel(id))).toEqual(['AI translate', 'Suggest alternative', 'Update with AI', 'Regenerate']);

            screen.units.a.value = 'typed';

            expect(screen.offersAi('a')).toBe(false);
            expect(screen.canSuggest('a')).toBe(false);
            expect(screen.aiLabel('a')).toBe('AI translate');
        });

        it('turns an AI suggestion into an ordinary edit once it is typed in', () => {
            const screen = start();
            Object.assign(screen.units.a, { value: 'Alpha KI', ai: true, generatedAt: 'now', persisted: true, error: 'old' });

            screen.edited('a');

            expect(screen.state('a')).toBe('edited');
            expect([screen.units.a.generatedAt, screen.units.a.persisted, screen.units.a.error]).toEqual([null, false, null]);
        });

        it('counts code points, as the server does', () => {
            const screen = start();
            screen.units.a.value = '😀ab';

            expect(screen.length('a')).toBe(3);
        });

        it('checks a draft for a line break, the length and the placeholders it must keep', () => {
            const screen = start({ units: [...rows(), unit('e', { placeholders: [':name', ':count'] })] });
            const checked = (id, value) => {
                screen.units[id].value = value;

                return screen.check(id);
            };

            expect(screen.check('a')).toBeNull();
            expect(checked('a', '   ')).toBeNull();
            expect(checked('a', 'one\ntwo')).toBe('Remove the line break: this text is a single line');
            expect(checked('d', 'Hi\n:name')).toBeNull();
            expect(checked('a', 'x'.repeat(1254))).toBe('1,234 over the limit');
            expect(checked('d', 'Hello')).toBe('Keep :name');
            expect(checked('e', 'Nothing kept')).toBe('Keep :name, :count');
            expect(checked('a', 'Alpha DE')).toBeNull();
        });

        it('shows the server’s refusal before its own check', () => {
            const screen = start();
            screen.units.a.value = 'one\ntwo';

            expect(screen.error('a')).toBe('Remove the line break: this text is a single line');

            screen.units.a.error = 'Not allowed here';

            expect(screen.error('a')).toBe('Not allowed here');
        });

        it('may be saved with a draft that passes, or as an outdated translation as it is', () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';

            expect(['a', 'b', 'c'].map((id) => screen.canSave(id))).toEqual([true, false, true]);

            screen.units.a.value = '   ';
            expect(screen.canSave('a')).toBe(false);

            screen.units.a.value = 'one\ntwo';
            expect(screen.canSave('a')).toBe(false);
        });

        it('takes nothing while a save, a suggestion or a language switch is on its way', () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';

            for (const [key, value] of [['saving', 1], ['generating', true], ['bulkPending', true]]) {
                screen.units.a[key] = value;

                expect(screen.canSave('a')).toBe(false);
                expect(screen.canSuggest('b')).toBe(true);

                screen.units.a[key] = key === 'saving' ? 0 : false;
            }

            screen.switching = true;

            expect(screen.canSave('a')).toBe(false);
            expect(screen.canSuggest('b')).toBe(false);
        });
    });

    describe('the filters', () => {
        it('show the rows of a section, a game, the missing or the outdated ones', () => {
            const screen = start();

            screen.section = 'posts';
            expect(screen.visible()).toEqual(['a', 'b']);

            screen.section = '';
            screen.game = '7';
            expect(screen.visible()).toEqual(['c', 'd']);

            screen.game = '';
            screen.mode = 'missing';
            expect(screen.visible()).toEqual(['a', 'd']);

            screen.units.b.value = 'Bravo 2';
            expect(screen.visible()).toEqual(['a', 'b', 'd']);

            screen.mode = 'outdated';
            screen.units.c.value = 'Charlie neu';
            expect(screen.visible()).toEqual(['c']);
        });

        it('search the English, the stored translation and the draft', () => {
            const screen = start();

            screen.query = ' ALPHA ';
            expect(screen.visible()).toEqual(['a']);

            screen.query = 'bravo de';
            expect(screen.visible()).toEqual(['b']);

            screen.units.d.value = 'Zebra :name';
            screen.query = 'zebra';
            expect(screen.visible()).toEqual(['d']);
            expect(screen.resultText).toBe('1 of 4 items');
        });

        it('count what they show', () => {
            expect(start().resultText).toBe('4 of 4 items');
            expect(start({ units: [unit('a')] }).resultText).toBe('1 of 1 item');
        });

        it('clear together and put focus in the search', () => {
            const input = search();
            const screen = start({ url: '/admin/translation-center?q=x&section=posts&game=7&mode=missing' });

            screen.clearFilters();

            expect([screen.query, screen.section, screen.game, screen.mode]).toEqual(['', '', '', 'all']);
            expect(document.activeElement).toBe(input);
        });
    });

    describe('drawing the rows', () => {
        // Eight missing posts, a to h.
        const many = () => 'abcdefgh'.split('').map((id) => unit(id));

        it('reads every unit from its script, and what the search looks in from what the row shows', () => {
            const screen = start({ units: [
                unit('a', { entity: 'Dogs', field: 'Name', key: 'categories.dogs.name', reference: 'Good Dogs' }),
                unit('b', { entity: 'Site name', key: 'project_settings.site_name', reference: 'RateGuru' }),
            ] });

            expect(screen.order).toEqual(['a', 'b']);
            expect(screen.units.a.search).toBe('good dogs dogs name categories.dogs.name a');
            // A setting is named by its field alone, which the search finds as well.
            expect(screen.units.b.search).toBe('rateguru site name site name project_settings.site_name b');
        });

        it('makes a textarea as tall as its stored text, from three lines to eight', () => {
            const screen = start({ units: [
                unit('a', { multiline: true }),
                unit('b', { multiline: true, stored: 'one\ntwo\nthree\nfour' }),
                unit('c', { multiline: true, stored: 'x'.repeat(700) }),
            ] });

            expect(['a', 'b', 'c'].map((id) => screen.units[id].rows)).toEqual([3, 4, 8]);
        });

        it('draws the first rows the filters show, more on demand, and the first ones again once a filter changes', () => {
            const screen = start({ units: many() });

            expect(screen.drawn).toEqual(['a', 'b']);
            expect(screen.shown).toBe(8);

            screen.drawMore();
            expect(screen.drawn).toEqual(['a', 'b', 'c', 'd']);

            // Set to what it is, a filter draws nothing again.
            screen.mode = 'all';
            expect(screen.drawn).toHaveLength(4);

            screen.query = 'english';
            expect(screen.drawn).toEqual(['a', 'b']);

            screen.query = 'english c';
            screen.drawMore();
            expect(screen.drawn).toEqual(['c']);
        });

        it('hands focus with Show more to the first row it drew', () => {
            const screen = start({ units: many() });
            const input = html('<input id="tr-c-field">');

            screen.drawMore(true);

            expect(document.activeElement).toBe(input);
        });

        it('draws on as focus comes to one of the last rows drawn', () => {
            const screen = start({ units: many(), config: { drawnAtOnce: 5 } });
            const into = (id) => ({ target: html(`<div role="row" data-unit="${id}"><input></div>`).querySelector('input') });

            screen.drawAhead(into('a'));
            screen.drawAhead({ target: html('<div role="row"><input></div>').querySelector('input') });
            expect(screen.drawn).toHaveLength(5);

            screen.drawAhead(into('c'));
            expect(screen.drawn).toHaveLength(8);
        });

        it('draws on while the end of the list is near the screen, and lets go of it with the screen', () => {
            const observers = [];
            vi.stubGlobal('IntersectionObserver', class {
                constructor(callback, options) {
                    Object.assign(this, { callback, options, observe: vi.fn(), unobserve: vi.fn(), disconnect: vi.fn() });
                    observers.push(this);
                }
            });
            const more = html('<div></div>');
            const screen = start({ units: many(), magics: { $refs: { more } } });
            const [ahead] = observers;

            expect(ahead.observe).toHaveBeenCalledWith(more);
            expect(ahead.options).toEqual({ rootMargin: '0px 0px 1200px 0px' });

            ahead.callback([{ isIntersecting: false }]);
            expect(screen.drawn).toHaveLength(2);

            ahead.callback([{ isIntersecting: true }]);
            expect(screen.drawn).toHaveLength(4);
            // Looked at again once they are drawn, to draw on while it is still near.
            expect(ahead.unobserve).toHaveBeenCalledWith(more);
            expect(ahead.observe).toHaveBeenCalledTimes(2);

            screen.destroy();
            expect(ahead.disconnect).toHaveBeenCalled();
        });

        it('keeps Show more alone where the end of the list cannot be watched', () => {
            expect(start({ units: many(), magics: { $refs: { more: html('<div></div>') } } }).ahead).toBeNull();

            vi.stubGlobal('IntersectionObserver', class { observe() {} });
            expect(start({ units: many() }).ahead).toBeNull();
        });

        // Alpine draws the rows after the tick that asked for them: a callback put off to the next tick from inside one
        // runs in that same tick, before them — here $nextTick runs at once, and the frames when the test says.
        it('draws a row before focus goes to it, and focuses it once Alpine has drawn it, a frame or more later', () => {
            const frames = [];
            vi.stubGlobal('requestAnimationFrame', (callback) => frames.push(callback));
            const screen = start({ units: many() });

            screen.focusField('f');
            expect(screen.drawn).toEqual(['a', 'b', 'c', 'd', 'e', 'f']);
            expect(document.activeElement).toBe(document.body);

            const input = onScreen(html('<input id="tr-f-field">'));
            frames.splice(0).forEach((frame) => frame());

            expect(document.activeElement).toBe(input);
            expect(input.scrollIntoView).toHaveBeenLastCalledWith({ block: 'nearest' });

            // One the filters hide stays undrawn.
            screen.section = 'games';
            screen.reveal('h');
            expect(screen.limit).toBe(2);
        });

        it('goes on with Save & next to a row not drawn yet, focused once it is drawn', async () => {
            const frames = [];
            vi.stubGlobal('requestAnimationFrame', (callback) => frames.push(callback));
            const screen = start({ units: many() });
            wire.save.mockImplementation(async (id, locale, value) => ({ saved: true, value }));

            screen.units.b.value = 'Bravo DE';
            await screen.save('b', true);

            expect(screen.drawn).toContain('c');

            const input = onScreen(html('<input id="tr-c-field">'));
            frames.splice(0).forEach((frame) => frame());

            expect(document.activeElement).toBe(input);
        });

        it('draws the row a link is to', () => {
            const screen = start({ units: many(), url: '/admin/translation-center?unit=g' });

            expect(screen.drawn).toContain('g');
            expect(screen.linked).toBe('g');
        });

        it('names a row’s section, and counts its English in characters as the server does', () => {
            const screen = start({ units: [
                unit('a', { reference: 'Dog' }),
                unit('b', { section: 'tags', reference: '😀' }),
                unit('c', { reference: 'x'.repeat(1234) }),
            ] });

            expect([screen.sectionLabel('a'), screen.sectionLabel('b')]).toEqual(['Posts', 'tags']);
            expect(['a', 'b', 'c'].map((id) => screen.characters(id))).toEqual(['3 characters', '1 character', '1,234 characters']);
        });
    });

    describe('drafts', () => {
        it('are counted by kind, AI suggestions first, a background one left out', () => {
            const screen = start();
            Object.assign(screen.units.a, { value: 'Alpha KI', ai: true });
            Object.assign(screen.units.d, { value: 'Delta :name', ai: true });
            screen.units.b.value = 'Bravo 2';

            expect([screen.dirtyCount, screen.volatileDirtyCount, screen.aiCount]).toEqual([3, 3, 2]);
            expect(screen.drafts()).toBe('2 AI suggestions and 1 edit');
            expect(screen.drafts('German')).toBe('2 German AI suggestions and 1 edit');
            expect(screen.unsavedText).toBe('2 AI suggestions and 1 edit not saved yet. Nothing changes for visitors until you save.');

            screen.units.d.persisted = true;

            expect([screen.dirtyCount, screen.volatileDirtyCount]).toEqual([3, 2]);
            expect(screen.drafts()).toBe('1 AI suggestion and 1 edit');
        });

        it('name edits alone with the language', () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';

            expect(screen.drafts('German')).toBe('1 German edit');

            screen.units.b.value = 'Bravo 2';

            expect(screen.drafts()).toBe('2 edits');
        });

        it('make the browser ask before the page is left, unless the language is being switched', () => {
            const screen = start();
            const leaving = () => ({ preventDefault: vi.fn(), returnValue: undefined });

            const clean = leaving();
            screen.warnBeforeLeaving(clean);
            expect(clean.preventDefault).not.toHaveBeenCalled();

            screen.units.a.value = 'Alpha DE';
            const dirty = leaving();
            screen.warnBeforeLeaving(dirty);
            expect(dirty.preventDefault).toHaveBeenCalled();
            expect(dirty.returnValue).toBe('');

            screen.switching = true;
            const switching = leaving();
            screen.warnBeforeLeaving(switching);
            expect(switching.preventDefault).not.toHaveBeenCalled();
        });

        it('go back to what is stored when discarded, focus on the field', async () => {
            const input = field('b');
            const screen = start();
            Object.assign(screen.units.b, { value: 'Bravo KI', ai: true, variants: ['Bravo KI'], generating: true });

            await screen.discard('b');

            expect([screen.units.b.value, screen.state('b'), screen.units.b.variants, screen.units.b.generating]).toEqual(['Bravo DE', 'saved', [], false]);
            expect(document.activeElement).toBe(input);
            expect(wire.discardGenerated).not.toHaveBeenCalled();
        });

        it('let a background suggestion go on the server first, and stay when the server cannot be told', async () => {
            const screen = start();
            Object.assign(screen.units.a, { value: 'Alpha KI edited', bulk: 'b1' });
            wire.discardGenerated.mockResolvedValueOnce({ discarded: false, error: 'Locked for now' });

            await screen.discard('a');

            expect(wire.discardGenerated).toHaveBeenCalledWith('de', 'b1', 'a');
            expect(screen.units.a.value).toBe('Alpha KI edited');
            expect(toastsOf(dispatch)).toEqual([{ message: 'Locked for now', tone: 'error' }]);

            wire.discardGenerated.mockRejectedValueOnce(new Error('offline'));
            await screen.discard('a');

            expect(toastsOf(dispatch).at(-1)).toEqual({ message: 'Not discarded: the server did not answer. Try again.', tone: 'error' });

            wire.discardGenerated.mockResolvedValueOnce({ discarded: true, generation: null });
            await screen.discard('a');

            expect(screen.units.a.value).toBe('');
        });

        it('let go of one the server no longer holds as ready, as if it had been discarded', async () => {
            const screen = start();
            Object.assign(screen.units.a, { value: 'Alpha KI edited', bulk: 'b1' });
            wire.discardGenerated.mockResolvedValueOnce({ discarded: false, reason: 'not_ready', error: 'Gone' });

            await screen.discard('a');

            expect(screen.units.a.value).toBe('');
            expect(toastsOf(dispatch)).toEqual([]);
        });

        it('are all discarded together, focus in the search — up to one the server cannot let go', async () => {
            const input = search();
            const screen = start();
            screen.units.a.value = 'Alpha DE';
            screen.units.d.value = 'Delta :name';

            await screen.discardAll();

            expect([screen.units.a.value, screen.units.d.value]).toEqual(['', '']);
            expect(document.activeElement).toBe(input);

            input.blur();
            Object.assign(screen.units.a, { value: 'Alpha KI edited', bulk: 'b1' });
            screen.units.d.value = 'Delta :name';
            wire.discardGenerated.mockResolvedValueOnce({ discarded: false, error: 'Locked' });

            await screen.discardAll(false);

            expect([screen.units.a.value, screen.units.d.value]).toEqual(['Alpha KI edited', 'Delta :name']);
            expect(document.activeElement).not.toBe(input);
        });

        it('only the volatile ones are dropped by switching language', () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';
            Object.assign(screen.units.d, { value: 'Delta :name', ai: true, persisted: true, bulk: 'b1' });

            screen.dropVolatile();

            expect([screen.units.a.value, screen.units.d.value]).toEqual(['', 'Delta :name']);
        });
    });

    describe('saving a row', () => {
        it('sends the draft with the English it was made for, and the row holds what was stored', async () => {
            const screen = start();
            Object.assign(screen.units.c, { value: 'Charlie neu', ai: true, variants: ['x'] });
            wire.save.mockResolvedValueOnce({ saved: true, value: 'Charlie neu' });

            await screen.save('c');

            expect(wire.save).toHaveBeenCalledWith('c', 'de', 'Charlie neu', 'f-c');
            expect(screen.units.c).toMatchObject({ stored: 'Charlie neu', outdated: false, ai: false, variants: [], saving: 0 });
            expect(screen.state('c')).toBe('saved');
            expect(toastsOf(dispatch)).toEqual([{ message: 'German translation saved', tone: 'success' }]);
        });

        it('says so when an empty draft took the translation away', async () => {
            const screen = start();
            screen.units.b.value = '';
            wire.save.mockResolvedValueOnce({ saved: true, value: '' });

            await screen.save('b');

            expect(screen.state('b')).toBe('missing');
            expect(toastsOf(dispatch)).toEqual([{ message: 'German translation removed', tone: 'success' }]);
        });

        it('holds the row while the save is on its way', async () => {
            const screen = start();
            const answer = later();
            screen.units.a.value = 'Alpha DE';
            wire.save.mockReturnValueOnce(answer.promise);

            const saving = screen.save('a');

            expect(screen.held('a')).toBe(true);
            answer.resolve({ saved: true, value: 'Alpha DE' });
            await saving;
            expect(screen.held('a')).toBe(false);
        });

        it('sends nothing that cannot be saved', async () => {
            const screen = start();

            await screen.save('b');

            expect(wire.save).not.toHaveBeenCalled();
        });

        it('goes on to the next row shown with Save & next, and stays on the row otherwise', async () => {
            const inputs = Object.fromEntries(['a', 'b', 'c', 'd'].map((id) => [id, field(id)]));
            const screen = start();
            wire.save.mockImplementation(async (id, locale, value) => ({ saved: true, value }));

            screen.units.a.value = 'Alpha DE';
            await screen.save('a', true);
            expect(document.activeElement).toBe(inputs.b);

            screen.units.b.value = 'Bravo 2';
            await screen.save('b');
            expect(document.activeElement).toBe(inputs.b);

            screen.units.d.value = 'Dt :name';
            await screen.save('d', true);
            expect(document.activeElement).toBe(inputs.d);
        });

        it('hands focus on when the saved row leaves the view, to the search when no row follows', async () => {
            const inputs = Object.fromEntries(['a', 'd'].map((id) => [id, field(id)]));
            const input = search();
            const screen = start({ url: '/admin/translation-center?mode=missing' });
            wire.save.mockImplementation(async (id, locale, value) => ({ saved: true, value }));

            screen.units.a.value = 'Alpha DE';
            await screen.save('a');
            expect(document.activeElement).toBe(inputs.d);

            screen.units.d.value = 'Dt :name';
            await screen.save('d');
            expect(document.activeElement).toBe(input);
        });

        it('shows a problem with the text at the field, and says any other one aloud', async () => {
            const input = field('a');
            const screen = start();
            screen.units.a.value = 'Alpha DE';
            wire.save.mockResolvedValueOnce({ saved: false, error: 'Too long for the button', field: true });

            await screen.save('a');

            expect(screen.error('a')).toBe('Too long for the button');
            expect(toastsOf(dispatch)).toEqual([]);
            expect(document.activeElement).toBe(input);

            wire.save.mockResolvedValueOnce({ saved: false, error: 'Someone else saved it first' });
            await screen.save('a');

            expect(toastsOf(dispatch)).toEqual([{ message: 'Someone else saved it first', tone: 'error' }]);

            wire.save.mockRejectedValueOnce(new Error('offline'));
            await screen.save('a');

            expect(screen.error('a')).toBe('Not saved: the server did not answer. Try again.');
            expect(screen.units.a.saving).toBe(0);
        });

        it('saves an untouched background suggestion from the server’s copy', async () => {
            const inputs = Object.fromEntries(['a', 'b'].map((id) => [id, field(id)]));
            const screen = start();
            Object.assign(screen.units.a, { value: 'Alpha KI', ai: true, persisted: true, bulk: 'b1' });
            wire.saveGenerated.mockResolvedValueOnce({ saved: true, results: [{ unit: 'a', outcome: 'saved', value: 'Alpha KI' }], generation: null });

            await screen.save('a', true);

            expect(wire.save).not.toHaveBeenCalled();
            expect(wire.saveGenerated).toHaveBeenCalledWith('de', 'b1', 'a');
            expect([screen.units.a.stored, screen.state('a')]).toEqual(['Alpha KI', 'saved']);
            expect(toastsOf(dispatch)).toEqual([{ message: 'German translation saved', tone: 'success' }]);
            expect(document.activeElement).toBe(inputs.b);
        });

        it('says why a background suggestion was not saved', async () => {
            const screen = start();
            const suggestion = () => Object.assign(screen.units.a, { value: 'Alpha KI', ai: true, persisted: true, bulk: 'b1' });

            suggestion();
            wire.saveGenerated.mockResolvedValueOnce({ saved: true, results: [{ unit: 'a', outcome: 'skipped', message: 'Saved by someone else' }], generation: null });
            await screen.save('a');

            expect(toastsOf(dispatch).at(-1)).toEqual({ message: 'Saved by someone else', tone: 'info' });
            expect(screen.units.a.value).toBe('');

            suggestion();
            wire.saveGenerated.mockResolvedValueOnce({ saved: true, results: [], generation: null });
            await screen.save('a');

            expect(toastsOf(dispatch).at(-1)).toEqual({ message: 'Not saved.', tone: 'info' });

            suggestion();
            wire.saveGenerated.mockResolvedValueOnce({ saved: false, error: 'Batch expired' });
            await screen.save('a');

            expect(toastsOf(dispatch).at(-1)).toEqual({ message: 'Batch expired', tone: 'error' });

            wire.saveGenerated.mockRejectedValueOnce(new Error('offline'));
            await screen.save('a');

            expect(toastsOf(dispatch).at(-1)).toEqual({ message: 'Not saved: the server did not answer. Try again.', tone: 'error' });
            expect([screen.units.a.saving, screen.units.a.value]).toEqual([0, 'Alpha KI']);
        });
    });

    describe('an AI suggestion', () => {
        const answer = (id, fields = {}) => ({ generated: true, unit: id, locale: 'de', text: 'Alpha KI', generatedAt: '2026-12-30T10:00:00+00:00', ...fields });

        it('is asked for one row, against what it stores, and lands in its field unsaved', async () => {
            const input = field('a');
            const screen = start();
            const reply = later();
            wire.suggest.mockReturnValueOnce(reply.promise);

            const asking = screen.suggest('a');

            expect(wire.suggest).toHaveBeenCalledWith('a', 'de', '');
            expect(screen.announcement).toBe('Generating a German suggestion for Alpha…');
            expect(screen.held('a')).toBe(true);

            reply.resolve(answer('a'));
            await asking;

            expect([screen.units.a.value, screen.state('a'), screen.units.a.persisted]).toEqual(['Alpha KI', 'ai', false]);
            expect(screen.announcement).toBe('German AI suggestion ready for Alpha. Not saved.');
            expect(document.activeElement).toBe(input);
        });

        it('puts a creative name’s first other version in the field and offers the rest beside it', async () => {
            const screen = start();
            wire.suggest.mockResolvedValueOnce(answer('b', { text: 'unused', variants: ['Bravo DE', 'Bravo 2', 'Bravo 3'], generatedAt: 'then' }));

            await screen.suggest('b');

            expect(screen.units.b.value).toBe('Bravo 2');
            expect(screen.units.b.variants).toEqual(['Bravo 2', 'Bravo 3']);

            screen.edited('b');
            screen.pick('b', 'Bravo 3');

            expect([screen.units.b.value, screen.state('b'), screen.units.b.generatedAt]).toEqual(['Bravo 3', 'ai', 'then']);
            expect(screen.announcement).toBe('Bravo 3 in the field. Not saved.');
        });

        it('takes no version it did not offer, nor one while the row is held', async () => {
            const screen = start();
            screen.units.b.variants = ['Bravo 2'];

            screen.pick('b', 'Bravo 9');
            expect(screen.units.b.value).toBe('Bravo DE');

            screen.units.b.saving = 1;
            screen.pick('b', 'Bravo 2');
            expect(screen.units.b.value).toBe('Bravo DE');
        });

        it('leaves the row as it is when the AI suggests the saved text', async () => {
            const screen = start();
            wire.suggest.mockResolvedValueOnce(answer('b', { text: 'Bravo DE' }));

            await screen.suggest('b');

            expect(screen.state('b')).toBe('saved');
            expect(screen.announcement).toBe('');
            expect(toastsOf(dispatch)).toEqual([{ message: 'AI suggested the same text as the saved translation.', tone: 'info' }]);
        });

        it('says why none came, and leaves the field as it was', async () => {
            const screen = start();

            wire.suggest.mockResolvedValueOnce({ generated: false, error: 'No credits left' });
            await screen.suggest('a');

            wire.suggest.mockResolvedValueOnce(answer('b'));
            await screen.suggest('a');

            wire.suggest.mockResolvedValueOnce(answer('a', { locale: 'fr' }));
            await screen.suggest('a');

            wire.suggest.mockRejectedValueOnce(new Error('offline'));
            await screen.suggest('a');

            const silent = 'No suggestion: the server did not answer. Try again.';

            expect(toastsOf(dispatch).map((toast) => toast.message)).toEqual(['No credits left', silent, silent, silent]);
            expect([screen.units.a.value, screen.units.a.generating, screen.announcement]).toEqual(['', false, '']);
        });

        it('is dropped when the row was discarded while it was on its way', async () => {
            const screen = start();
            const reply = later();
            wire.suggest.mockReturnValueOnce(reply.promise);

            const asking = screen.suggest('a');
            screen.reset('a');
            reply.resolve(answer('a'));
            await asking;

            expect(screen.units.a.value).toBe('');
            expect(toastsOf(dispatch)).toEqual([]);
        });

        it('is not asked for over a draft someone typed', async () => {
            const screen = start();
            screen.units.a.value = 'typed';

            await screen.suggest('a');

            expect(wire.suggest).not.toHaveBeenCalled();
        });
    });

    describe('a background generation', () => {
        it('is described while nothing runs', () => {
            const screen = start();

            expect([screen.generationRunning, screen.readyCount, screen.offersGenerate, screen.generationText]).toEqual([false, 0, true, '']);
            expect(screen.generationHint).toBe('Generated drafts are temporary.');
        });

        it('names what Generate makes: the missing translations, the outdated ones, or both', () => {
            expect(start().generateLabel).toBe('Generate missing (2) & outdated (1)');
            expect(start().generateScope).toBe('AI translates 2 missing items and 1 outdated one');

            const missingOnly = start({ units: [unit('a'), unit('b', { stored: 'B' })] });
            expect(missingOnly.generateLabel).toBe('Generate missing (1)');
            expect(missingOnly.generateScope).toBe('AI translates 1 missing item');

            const outdatedOnly = start({ units: [unit('a', { stored: 'A', outdated: true }), unit('b', { stored: 'B', outdated: true })] });
            expect(outdatedOnly.generateLabel).toBe('Generate outdated (2)');
            expect(outdatedOnly.generateScope).toBe('AI translates 2 outdated items');

            const oneOutdated = start({ units: [unit('a', { stored: 'A', outdated: true })] });
            expect(oneOutdated.generateScope).toBe('AI translates 1 outdated item');

            const both = start({ units: [unit('a'), unit('b', { stored: 'B', outdated: true }), unit('c', { stored: 'C', outdated: true })] });
            expect(both.generateScope).toBe('AI translates 1 missing item and 2 outdated ones');
        });

        it('tells how far it has come while it runs, and what it left once it is over', () => {
            const running = start({ config: { generation: generationOf({ status: 'running', counts: { total: 3, pending: 1, ready: 0 } }) } });

            expect(running.generationRunning).toBe(true);
            expect(running.offersGenerate).toBe(false);
            expect(running.generationText).toBe('Generating 2 of 3 translations…');
            expect(running.generationHint).toBe('You can leave this page. Generation will continue in the background.');

            const one = start({ config: { generation: generationOf({ status: 'queued', counts: { total: 1, pending: 1, ready: 0 } }) } });
            expect(one.generationText).toBe('Generating 0 of 1 translation…');

            const done = start({ config: { generation: generationOf({ counts: { total: 7, pending: 0, ready: 1, failed: 2, skipped: 0, saved: 3, discarded: 1 } }) } });
            expect(done.generationText).toBe('1 AI suggestion ready · 2 failed · 3 saved · 1 discarded');
            expect(done.readyCount).toBe(1);
            expect(done.offersGenerate).toBe(false);

            const many = start({ config: { generation: generationOf({ counts: { total: 2, pending: 0, ready: 2, skipped: 1 } }) } });
            expect(many.generationText).toBe('2 AI suggestions ready · 1 skipped');
        });

        it('fills a missing row, untouched, with its suggestion, which the server keeps', () => {
            const screen = start({ config: { generation: generationOf({ items: [ready('a', 'Alpha KI'), { unit: 'd', status: 'pending' }] }) } });

            expect(screen.units.a).toMatchObject({ value: 'Alpha KI', ai: true, persisted: true, bulk: 'b1', generatedAt: '2026-12-30T10:00:00+00:00' });
            expect(screen.state('a')).toBe('ai');
            expect(screen.isVolatile('a')).toBe(false);
            expect(screen.saveAllUnits).toEqual(['a']);
            expect(screen.waiting('d')).toBe(true);
            expect(screen.held('d')).toBe(true);
        });

        it('overwrites nothing typed, no current translation, and no row made from other English', () => {
            const screen = start();
            screen.units.a.value = 'typed';
            screen.units.d.generating = true;

            screen.applyGeneration(generationOf({
                items: [
                    ready('a', 'Alpha KI'),
                    ready('b', 'Bravo KI'),
                    ready('c', 'Charlie KI', { fingerprint: 'older' }),
                    ready('d', 'Delta KI'),
                ],
            }));

            expect(['a', 'b', 'c', 'd'].map((id) => screen.units[id].value)).toEqual(['typed', 'Bravo DE', 'Charlie alt', '']);
            expect(screen.units.c.bulkIssue).toBe('English changed after this suggestion was generated. Generate a new translation.');
            expect(screen.units.a.bulkIssue).toBeNull();
        });

        it('says so when the AI kept an outdated translation as it was', () => {
            const screen = start({ config: { generation: generationOf({ items: [ready('c', 'Charlie alt')] }) } });

            expect(screen.units.c.bulkIssue).toBe('AI kept the saved translation for the new English. Save to mark it current.');
            expect(screen.canSave('c')).toBe(true);
            expect(screen.saveAllUnits).toEqual(['c']);
        });

        it('says why a row’s suggestion failed or was skipped, while the row still wants one', () => {
            const screen = start();
            screen.units.d.value = 'typed :name';

            screen.applyGeneration(generationOf({
                items: [
                    { unit: 'a', status: 'failed', message: 'The model refused' },
                    { unit: 'b', status: 'failed', message: 'Not wanted' },
                    { unit: 'c', status: 'skipped' },
                    { unit: 'd', status: 'failed', message: 'Behind a draft' },
                ],
            }));

            expect(['a', 'b', 'c', 'd'].map((id) => screen.units[id].bulkIssue)).toEqual(['The model refused', null, null, null]);
            expect(screen.waiting('a')).toBe(false);
        });

        it('takes back a suggestion its batch no longer holds, and keeps the one it put in', () => {
            const screen = start({ config: { generation: generationOf({ items: [ready('a', 'Alpha KI'), ready('d', 'Delta :name')] }) } });

            screen.applyGeneration(generationOf({ items: [ready('d', 'Delta changed :name')] }));

            expect([screen.units.a.value, screen.units.a.persisted]).toEqual(['', false]);
            expect(screen.units.d.value).toBe('Delta :name');

            screen.applyGeneration(null);

            expect(screen.units.d.value).toBe('');
            expect(screen.generation).toBeNull();
        });

        it('takes an answer that nothing changed as new figures alone', () => {
            const screen = start({ config: { generation: generationOf({ items: [ready('a', 'Alpha KI')] }) } });
            const counts = { total: 2, pending: 0, ready: 1, saved: 1 };

            screen.applyGeneration({ unchanged: true, batch: 'b1', status: 'completed', counts, version: 3 });

            expect(screen.generation).toMatchObject({ batch: 'b1', version: 3, counts, items: [ready('a', 'Alpha KI')] });
            expect(screen.units.a.value).toBe('Alpha KI');

            screen.applyGeneration({ unchanged: true, batch: 'b2', status: 'completed', counts, version: 1 });

            expect(screen.units.a.value).toBe('');
        });

        describe('while it runs', () => {
            beforeEach(() => {
                vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
            });

            const running = (fields = {}) => generationOf({ status: 'running', version: 4, counts: { total: 2, pending: 2, ready: 0 }, ...fields });

            it('is read once a second until it is over, and said to be over', async () => {
                const screen = start({ config: { generation: running() } });
                wire.generationStatus
                    .mockResolvedValueOnce({ read: true, generation: running({ version: 5, counts: { total: 2, pending: 1, ready: 1 }, items: [ready('a', 'Alpha KI')] }) })
                    .mockResolvedValueOnce({ read: true, generation: generationOf({ version: 6, counts: { total: 2, pending: 0, ready: 2 }, items: [ready('a', 'Alpha KI'), ready('d', 'Delta :name')] }) });

                await vi.advanceTimersByTimeAsync(1000);

                expect(wire.generationStatus).toHaveBeenLastCalledWith('de', 4);
                expect(screen.units.a.value).toBe('Alpha KI');
                expect(screen.announcement).toBe('');

                await vi.advanceTimersByTimeAsync(1000);

                expect(wire.generationStatus).toHaveBeenLastCalledWith('de', 5);
                expect(screen.announcement).toBe('German generation finished: 2 AI suggestions ready.');

                await vi.advanceTimersByTimeAsync(5000);

                expect(wire.generationStatus).toHaveBeenCalledTimes(2);
            });

            it('says nothing more when the generation is gone', async () => {
                const screen = start({ config: { generation: running() } });
                wire.generationStatus.mockResolvedValueOnce({ read: true, generation: null });

                await vi.advanceTimersByTimeAsync(1000);

                expect(screen.generation).toBeNull();
                expect(screen.announcement).toBe('');
            });

            it('tries again after a read that failed, and says so meanwhile', async () => {
                const screen = start({ config: { generation: running() } });
                wire.generationStatus
                    .mockResolvedValueOnce({ read: false })
                    .mockRejectedValueOnce(new Error('offline'))
                    .mockResolvedValueOnce({ read: true, generation: running() });

                await vi.advanceTimersByTimeAsync(1000);
                expect(screen.generationHint).toBe('Progress could not be refreshed. Trying again…');

                await vi.advanceTimersByTimeAsync(1000);
                expect(screen.generationError).toBe('Progress could not be refreshed. Trying again…');

                await vi.advanceTimersByTimeAsync(1000);
                expect(wire.generationStatus).toHaveBeenCalledTimes(3);
                expect(screen.generationError).toBeNull();
            });

            it('is never read from a hidden tab, and is read again once the tab is back', async () => {
                setVisibility('hidden', { tell: false });
                start({ config: { generation: running() } });
                wire.generationStatus.mockResolvedValue({ read: true, generation: running() });

                await vi.advanceTimersByTimeAsync(3000);
                expect(wire.generationStatus).not.toHaveBeenCalled();

                setVisibility('visible');
                await settle();

                expect(wire.generationStatus).toHaveBeenCalledTimes(1);
            });

            it('is read no more once the screen is gone, an answer already on its way included', async () => {
                const screen = start({ config: { generation: running() } });
                const reply = later();
                wire.generationStatus.mockReturnValueOnce(reply.promise).mockResolvedValue({ read: true, generation: running() });

                await vi.advanceTimersByTimeAsync(1000);
                screen.destroy();
                reply.resolve({ read: true, generation: running() });
                await settle();
                await vi.advanceTimersByTimeAsync(5000);
                setVisibility('visible');
                await settle();

                expect(wire.generationStatus).toHaveBeenCalledTimes(1);
            });

            it('starts from Generate missing, which asks first', async () => {
                const screen = start();

                screen.askToGenerate();
                expect(screen.pendingGenerate).toBe(true);

                wire.startGeneration.mockResolvedValueOnce({ started: true, generation: running({ counts: { total: 3, pending: 3, ready: 0 } }) });
                wire.generationStatus.mockResolvedValue({ read: true, generation: running() });

                await screen.startGeneration();

                expect(wire.startGeneration).toHaveBeenCalledWith('de');
                expect([screen.pendingGenerate, screen.generationBusy, screen.generationRunning]).toEqual([false, false, true]);
                expect(screen.announcement).toBe('Generating 3 German translations in the background.');

                await vi.advanceTimersByTimeAsync(1000);
                expect(wire.generationStatus).toHaveBeenCalled();
            });
        });

        it('is not offered while one runs or waits, while busy, or with nothing to translate', () => {
            const busy = start();
            busy.generationBusy = true;
            busy.askToGenerate();

            const runningOne = start({ config: { generation: generationOf({ status: 'running' }) } });
            runningOne.askToGenerate();

            const nothing = start({ units: [unit('b', { stored: 'B' })] });
            nothing.askToGenerate();

            expect([busy.pendingGenerate, runningOne.pendingGenerate, nothing.pendingGenerate]).toEqual([false, false, false]);
        });

        it('says why it did not start', async () => {
            const screen = start();

            wire.startGeneration.mockResolvedValueOnce({ started: false, error: 'Another one runs' });
            await screen.startGeneration();

            wire.startGeneration.mockRejectedValueOnce(new Error('offline'));
            await screen.startGeneration();

            expect(toastsOf(dispatch)).toEqual([
                { message: 'Another one runs', tone: 'error' },
                { message: 'Generation did not start: the server did not answer. Try again.', tone: 'error' },
            ]);
            expect(screen.generationBusy).toBe(false);
        });
    });

    describe('Save all', () => {
        const withSuggestions = () => start({ config: { generation: generationOf({ items: [ready('a', 'Alpha KI'), ready('d', 'Delta :name')] }) } });

        it('asks first, then saves exactly the rows shown untouched, holding them meanwhile', async () => {
            const screen = withSuggestions();
            const reply = later();
            screen.units.d.value = 'Delta edited :name';
            screen.edited('d');

            screen.askToSaveAll();
            expect(screen.pendingSaveAll).toBe(true);

            wire.saveAllGenerated.mockReturnValueOnce(reply.promise);
            const saving = screen.saveAll();

            expect(wire.saveAllGenerated).toHaveBeenCalledWith('de', 'b1', ['a']);
            expect([screen.pendingSaveAll, screen.generationBusy, screen.held('a')]).toEqual([false, true, true]);
            expect(screen.announcement).toBe('Saving 1 generated German translations…');

            reply.resolve({ saved: true, count: 1, skipped: 0, results: [{ unit: 'a', outcome: 'saved', value: 'Alpha KI' }], generation: generationOf({ items: [] }) });
            await saving;

            expect([screen.units.a.stored, screen.state('a'), screen.held('a'), screen.generationBusy]).toEqual(['Alpha KI', 'saved', false, false]);
            expect(screen.units.d.value).toBe('Delta edited :name');
            expect(toastsOf(dispatch)).toEqual([{ message: '1 translation saved', tone: 'success' }]);
            expect(screen.announcement).toBe('1 translation saved');
        });

        it('says how many were saved, made again or skipped', async () => {
            const screen = withSuggestions();
            wire.saveAllGenerated.mockResolvedValueOnce({
                saved: true,
                count: 0,
                skipped: 2,
                results: [
                    { unit: 'a', outcome: 'already_translated', value: 'Alpha by someone', message: 'Saved meanwhile' },
                    { unit: 'd', outcome: 'source_changed', message: 'English changed' },
                    { unit: 'gone', outcome: 'saved', value: 'x' },
                ],
                generation: null,
            });

            await screen.saveAll();

            expect([screen.units.a.stored, screen.units.d.value, screen.units.d.persisted]).toEqual(['Alpha by someone', '', false]);
            expect([screen.units.a.bulkIssue, screen.units.d.bulkIssue]).toEqual(['Saved meanwhile', 'English changed']);
            expect(toastsOf(dispatch)).toEqual([{ message: '0 translations saved · 1 to generate again · 1 skipped', tone: 'info' }]);
            expect(screen.announcement).toBe('0 translations saved, 1 to generate again, 1 skipped');
        });

        it('keeps saying why a row was skipped once the batch it answers with is applied, a translation saved meanwhile included', async () => {
            const screen = withSuggestions();
            const meanwhile = 'This translation was saved by someone else meanwhile.';
            wire.saveAllGenerated.mockResolvedValueOnce({
                saved: true,
                count: 1,
                skipped: 1,
                results: [
                    { unit: 'a', outcome: 'already_translated', value: 'Alpha by someone', message: meanwhile },
                    { unit: 'd', outcome: 'saved', value: 'Delta :name', message: null },
                ],
                generation: generationOf({
                    version: 2,
                    counts: { total: 2, pending: 0, ready: 0, failed: 0, skipped: 1, saved: 1, discarded: 0 },
                    items: [
                        { unit: 'a', status: 'skipped', fingerprint: 'f-a', issue: 'already_translated', message: meanwhile },
                        { unit: 'd', status: 'saved', fingerprint: 'f-d' },
                    ],
                }),
            });

            await screen.saveAll();

            expect([screen.units.a.stored, screen.state('a'), screen.units.a.bulkIssue]).toEqual(['Alpha by someone', 'saved', meanwhile]);
            expect([screen.units.d.stored, screen.units.d.bulkIssue]).toEqual(['Delta :name', null]);
        });

        it('says why nothing was saved', async () => {
            const screen = withSuggestions();

            wire.saveAllGenerated.mockResolvedValueOnce({ saved: false, error: 'Batch expired' });
            await screen.saveAll();

            wire.saveAllGenerated.mockRejectedValueOnce(new Error('offline'));
            await screen.saveAll();

            expect(toastsOf(dispatch)).toEqual([
                { message: 'Batch expired', tone: 'error' },
                { message: 'Nothing was saved: the server did not answer. Try again.', tone: 'error' },
            ]);
            expect([screen.announcement, screen.units.a.saving, screen.units.a.value]).toEqual(['', 0, 'Alpha KI']);
        });

        it('is not offered with no untouched suggestion, nor while busy', () => {
            const none = start();
            none.askToSaveAll();

            const busy = withSuggestions();
            busy.generationBusy = true;
            busy.askToSaveAll();

            expect([none.pendingSaveAll, busy.pendingSaveAll]).toEqual([false, false]);
        });
    });

    describe('Discard generated', () => {
        it('lets every ready suggestion go on the server, and the rows with them', async () => {
            const screen = start({ config: { generation: generationOf({ items: [ready('a', 'Alpha KI'), ready('d', 'Delta :name')] }) } });
            screen.units.b.value = 'Bravo typed';
            wire.discardGenerated.mockResolvedValueOnce({ discarded: true, generation: null });

            await screen.discardAllGenerated();

            expect(wire.discardGenerated).toHaveBeenCalledWith('de', 'b1', null);
            expect(['a', 'b', 'd'].map((id) => screen.units[id].value)).toEqual(['', 'Bravo typed', '']);
            expect(toastsOf(dispatch)).toEqual([{ message: 'Generated suggestions discarded', tone: 'success' }]);
            expect(screen.generationBusy).toBe(false);
        });

        it('keeps them when the server cannot let them go', async () => {
            const screen = start({ config: { generation: generationOf({ items: [ready('a', 'Alpha KI')] }) } });
            wire.discardGenerated.mockResolvedValueOnce({ discarded: false, error: 'Locked', reason: 'other' });

            await screen.discardAllGenerated();

            expect(screen.units.a.value).toBe('Alpha KI');
            expect(toastsOf(dispatch)).toEqual([{ message: 'Locked', tone: 'error' }]);
        });

        it('asks nothing with no generation, or while busy', async () => {
            await start().discardAllGenerated();

            const busy = start({ config: { generation: generationOf() } });
            busy.generationBusy = true;
            await busy.discardAllGenerated();

            expect(wire.discardGenerated).not.toHaveBeenCalled();
        });

        it('lets one row’s suggestion go when the server holds it no more, a row the page lacks included', async () => {
            const screen = start();

            wire.discardGenerated.mockResolvedValueOnce({ discarded: false, reason: 'unavailable' });
            expect(await screen.discardGenerated('b1', 'gone')).toBe(true);

            wire.discardGenerated.mockResolvedValueOnce({ discarded: true, generation: null });
            expect(await screen.discardGenerated('b1', 'gone')).toBe(true);
        });

        describe('refused for one row whose suggestion the server holds no more', () => {
            // One ready suggestion, edited since: the row's draft still names the batch it came from.
            const editedSuggestion = () => {
                const counts = { total: 1, pending: 0, ready: 1, failed: 0, skipped: 0, saved: 0, discarded: 0 };
                const screen = start({ config: { generation: generationOf({ version: 3, counts, items: [ready('a', 'Alpha KI')] }) } });
                screen.units.a.value = 'Alpha KI edited';
                screen.edited('a');

                return screen;
            };

            it('reads the batch again, so the figures and the strip say what is left of it', async () => {
                const screen = editedSuggestion();
                wire.discardGenerated.mockResolvedValueOnce({ discarded: false, reason: 'not_ready', error: 'This suggestion is no longer available. Reload the page to review it.' });
                wire.generationStatus.mockResolvedValueOnce({
                    read: true,
                    generation: generationOf({
                        version: 4,
                        counts: { total: 1, pending: 0, ready: 0, failed: 0, skipped: 0, saved: 0, discarded: 1 },
                        items: [{ unit: 'a', status: 'discarded', fingerprint: 'f-a' }],
                    }),
                });
                expect([screen.readyCount, screen.offersGenerate]).toEqual([1, false]);

                await screen.discard('a');

                expect(wire.generationStatus).toHaveBeenCalledWith('de', null);
                expect([screen.units.a.value, screen.readyCount, screen.offersGenerate, screen.generation.version]).toEqual(['', 0, true, 4]);
                expect(toastsOf(dispatch)).toEqual([]);
            });

            it('lets the generation go when its batch is gone, and follows the one the language has now', async () => {
                vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
                const gone = editedSuggestion();
                wire.discardGenerated.mockResolvedValue({ discarded: false, reason: 'unavailable' });
                wire.generationStatus.mockResolvedValueOnce({ read: true, generation: null });

                await gone.discard('a');

                expect([gone.generation, gone.readyCount, gone.offersGenerate]).toEqual([null, 0, true]);

                const another = editedSuggestion();
                const running = generationOf({ batch: 'b2', status: 'running', version: 1, counts: { total: 1, pending: 1, ready: 0 }, items: [{ unit: 'a', status: 'pending' }] });
                wire.generationStatus.mockReset().mockResolvedValue({ read: true, generation: running });

                await another.discard('a');

                expect([another.generation.batch, another.generationRunning]).toEqual(['b2', true]);

                await vi.advanceTimersByTimeAsync(1000);

                expect(wire.generationStatus).toHaveBeenCalledTimes(2);
            });

            it('reads the batch that replaced it whole, though it has counted to the same version, so its suggestions show', async () => {
                const screen = editedSuggestion();
                // Every batch counts from nothing: the one the language has now has reached the version the page holds.
                const replacement = generationOf({
                    batch: 'b2',
                    version: 3,
                    counts: { total: 1, pending: 0, ready: 1, failed: 0, skipped: 0, saved: 0, discarded: 0 },
                    items: [ready('d', 'Delta :name')],
                });
                wire.discardGenerated.mockResolvedValueOnce({ discarded: false, reason: 'not_ready' });
                // As the server answers: the counts alone when the version asked about is the batch's own.
                wire.generationStatus.mockImplementation(async (locale, version) => {
                    const { items, ...summary } = replacement;

                    return { read: true, generation: version === replacement.version ? { ...summary, unchanged: true } : replacement };
                });

                await screen.discard('a');

                expect([screen.generation.batch, screen.units.d.value, screen.units.d.bulk, screen.saveAllUnits]).toEqual(['b2', 'Delta :name', 'b2', ['d']]);
            });

            it('still lets the row go when the batch cannot be read, the figures as they were', async () => {
                const screen = editedSuggestion();
                wire.discardGenerated.mockResolvedValue({ discarded: false, reason: 'not_ready' });
                wire.generationStatus.mockResolvedValueOnce({ read: false, error: 'Store down' }).mockRejectedValueOnce(new Error('offline'));

                await screen.discard('a');

                expect([screen.units.a.value, screen.readyCount, screen.generation.version]).toEqual(['', 1, 3]);

                screen.units.a.value = 'Alpha KI edited';
                screen.units.a.bulk = 'b1';
                await screen.discard('a');

                expect([screen.units.a.value, screen.readyCount]).toEqual(['', 1]);
                expect(toastsOf(dispatch)).toEqual([]);
            });

            it('lets the row go once, before the batch is read, and keeps what is typed into it meanwhile', async () => {
                for (const discarding of [(screen) => screen.discard('a'), (screen) => screen.discardAll(false)]) {
                    const screen = editedSuggestion();
                    const reply = later();
                    wire.discardGenerated.mockResolvedValueOnce({ discarded: false, reason: 'not_ready' });
                    wire.generationStatus.mockReturnValueOnce(reply.promise);

                    const discarded = discarding(screen);
                    await settle();

                    expect(screen.units.a.value).toBe('');

                    screen.units.a.value = 'Alpha typed';
                    screen.edited('a');
                    reply.resolve({
                        read: true,
                        generation: generationOf({
                            version: 4,
                            counts: { total: 1, pending: 0, ready: 0, failed: 0, skipped: 0, saved: 0, discarded: 1 },
                            items: [{ unit: 'a', status: 'discarded', fingerprint: 'f-a' }],
                        }),
                    });
                    await discarded;

                    expect([screen.units.a.value, screen.readyCount]).toEqual(['Alpha typed', 0]);
                }
            });

            it('applies nothing to a screen that is gone by the time the batch is read', async () => {
                const screen = editedSuggestion();
                const reply = later();
                wire.discardGenerated.mockResolvedValueOnce({ discarded: false, reason: 'not_ready' });
                wire.generationStatus.mockReturnValueOnce(reply.promise);

                const discarding = screen.discard('a');
                await settle();
                screen.destroy();
                reply.resolve({ read: true, generation: null });
                await discarding;

                expect(screen.generation.version).toBe(3);
            });
        });
    });

    describe('the context drawer', () => {
        it('opens on what the server says of the row, and closes on the next tick', async () => {
            const screen = start();
            wire.context.mockResolvedValueOnce({ unit: 'a', english: 'Alpha' });

            await screen.openContext('a');

            expect(wire.context).toHaveBeenCalledWith('a', 'de');
            expect(screen.context).toEqual({ unit: 'a', english: 'Alpha' });

            screen.closeContext();

            expect(screen.context).toBeNull();
        });

        it('says when the row is no longer translated here', async () => {
            const screen = start();

            wire.context.mockResolvedValueOnce(null);
            await screen.openContext('a');

            wire.context.mockRejectedValueOnce(new Error('offline'));
            await screen.openContext('a');

            expect(screen.context).toBeNull();
            expect(toastsOf(dispatch)).toEqual(Array(2).fill({ message: 'This item is no longer translated here. Reload the page to see the current content.', tone: 'error' }));
        });
    });

    describe('another target language', () => {
        it('is asked of the server at once with nothing to lose, the focus to come back after', async () => {
            const screen = start();

            screen.chooseTarget('de');
            expect(wire.$set).not.toHaveBeenCalled();

            screen.chooseTarget('fr');

            expect(wire.$set).toHaveBeenCalledWith('locale', 'fr');
            expect(screen.switching).toBe(true);
            expect(window.rgAdminTranslationCenterRefocus).toBe(true);

            screen.chooseTarget('fr');
            expect(wire.$set).toHaveBeenCalledTimes(1);
        });

        it('asks first when it would drop drafts, naming them, and drops them once switched', async () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';

            screen.chooseTarget('fr');

            expect(wire.$set).not.toHaveBeenCalled();
            expect(screen.pendingTarget).toBe('fr');
            expect(screen.switchText).toBe('1 German edit is not saved. Switching to French drops it; the stored translations stay as they are.');

            screen.units.b.value = 'Bravo 2';
            expect(screen.switchText).toBe('2 German edits are not saved. Switching to French drops them; the stored translations stay as they are.');

            screen.confirmSwitch();
            await settle();

            expect(screen.pendingTarget).toBeNull();
            expect(wire.$set).toHaveBeenCalledWith('locale', 'fr');
            expect([screen.units.a.value, screen.units.b.value]).toEqual(['', 'Bravo DE']);
        });

        it('names a language the page has no label for by its code', () => {
            const screen = start();
            screen.units.a.value = 'Alpha DE';

            screen.chooseTarget('xx');

            expect(screen.switchText).toContain('Switching to xx drops it');
        });

        it('stays on the language it shows when the switch fails, its drafts and its polling with it', async () => {
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
            const screen = start({ config: { generation: generationOf({ status: 'running' }) } });
            wire.$set.mockRejectedValueOnce(new Error('offline'));
            wire.generationStatus.mockResolvedValue({ read: true, generation: generationOf({ status: 'running' }) });
            screen.units.d.value = 'Delta :name';
            screen.units.d.persisted = true;

            screen.chooseTarget('fr');
            await vi.advanceTimersByTimeAsync(0);

            expect(wire.$set).toHaveBeenLastCalledWith('locale', 'de', false);
            expect(screen.switching).toBe(false);
            expect(window.rgAdminTranslationCenterRefocus).toBeUndefined();
            expect(screen.units.d.value).toBe('Delta :name');
            expect(toastsOf(dispatch)).toEqual([{ message: 'The language was not switched: the server did not answer. Try again.', tone: 'error' }]);

            await vi.advanceTimersByTimeAsync(1000);

            expect(wire.generationStatus).toHaveBeenCalledTimes(1);
        });

        it('polls no more while the switch is on its way', async () => {
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
            const screen = start({ config: { generation: generationOf({ status: 'running' }) } });
            wire.$set.mockReturnValueOnce(new Promise(() => {}));

            screen.chooseTarget('fr');
            await vi.advanceTimersByTimeAsync(3000);

            expect(wire.generationStatus).not.toHaveBeenCalled();
        });
    });
});
