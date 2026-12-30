import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, html, later, onScreen, override, setVisibility, settle, toastsOf, watcher } from '../support.js';
import { siteTexts } from '../../../resources/js/admin/site-texts.js';

// The page's settings as SiteTextsPage passes them, two lines to a page so that a handful of lines makes pages.
const CONFIG = {
    locale: 'de',
    label: 'German',
    direction: 'ltr',
    areas: ['auth', 'games'],
    areaLabels: { auth: 'Sign-in', games: 'Games' },
    queryLimit: 100,
    modes: ['all', 'unreviewed', 'changed', 'reviewed'],
    perPage: 2,
    formNames: ['one', 'other'],
    suggestionsUrl: null,
};

// One line as the server sends it: its text form by form, its check, and what of the viewer's it shows.
const line = (key, overrides = {}) => ({
    key,
    area: 'auth',
    plural: false,
    placeholders: [],
    english: [{ name: null, text: `English ${key}` }],
    translation: [{ name: null, text: `Deutsch ${key}` }],
    same: false,
    missing: false,
    fingerprint: `fp-${key}`,
    state: 'unreviewed',
    stamp: null,
    note: 'Nobody has checked it yet',
    change: null,
    checked: null,
    waiting: 0,
    mine: [],
    lineNote: null,
    ...overrides,
});

// Three pages of them: login and logout, welcome and title, points.
const LINES = [
    line('auth.login', { english: [{ name: null, text: 'Sign in' }], translation: [{ name: null, text: 'Anmelden' }] }),
    line('auth.logout', { state: 'reviewed', stamp: 'stamp-logout', english: [{ name: null, text: 'Sign out' }], translation: [{ name: null, text: 'Abmelden' }] }),
    line('auth.welcome', { state: 'changed', english: [{ name: null, text: 'Welcome, :name' }], translation: [{ name: null, text: 'Willkommen, :name' }], checked: [{ name: null, text: 'Hallo, :name' }] }),
    line('games.title', { area: 'games', english: [{ name: null, text: 'Guess the rating' }], translation: [{ name: null, text: 'Rate mal' }] }),
    line('games.points', {
        area: 'games',
        state: 'reviewed',
        plural: true,
        english: [{ name: 'one', text: ':count point' }, { name: 'other', text: ':count points' }],
        translation: [{ name: 'one', text: ':count Punkt' }, { name: 'other', text: ':count Punkte' }],
    }),
];

const REVIEWED = { state: 'reviewed', note: 'Checked by Ann · 30 Dec 2026', stamp: 'stamp-new' };
const REOPENED = { state: 'unreviewed', note: 'Nobody has checked it yet', stamp: null };

// The Livewire component's methods as the screen calls them, each answering as a request that went well.
function server(overrides = {}) {
    return {
        markReviewed: vi.fn(async () => ({ reviewed: true, review: REVIEWED })),
        reviewAgain: vi.fn(async () => ({ reopened: true, review: REOPENED })),
        aiDraft: vi.fn(async () => ({ drafted: true, forms: ['KI-Anmeldung'], names: ['Text'], by: 'GPT' })),
        suggestChange: vi.fn(async (key, locale, kind) => ({ suggested: true, mine: { id: 70, kind, proposed: 'proposed' } })),
        askQuestion: vi.fn(async () => ({ asked: true, mine: { id: 80, kind: 'question', proposed: 'asked' } })),
        withdrawSuggestion: vi.fn(async () => ({ withdrawn: true, mine: [] })),
        context: vi.fn(async (key) => ({ key, fingerprint: `fp-${key}`, review: REVIEWED, note: null, others: [] })),
        saveNote: vi.fn(async (key, text) => ({ saved: true, note: text === '' ? null : { text } })),
        mailPreview: vi.fn(async () => ({ subject: ['Your ', 'code', ''] })),
        $set: vi.fn(async () => {}),
        ...overrides,
    };
}

// The screen as the page starts it, at `at`: its lines in their script, its list and footer, and the search field.
function mount({ lines = LINES, config = {}, wire = {}, at = '/admin/site-texts' } = {}) {
    window.history.replaceState(null, '', at);

    const root = html(`<div><script type="application/json" data-site-texts>${JSON.stringify(lines)}</script></div>`);
    const grid = html('<div></div>', root);
    const footer = html('<div></div>', root);
    const search = html('<input id="rg-admin-site-texts-search">');
    const $wire = server(wire);
    const watch = watcher();
    const texts = component(siteTexts({ ...CONFIG, ...config }), { $el: root, $root: root, $wire, $watch: watch.$watch, $refs: { grid, footer } });

    texts.init();

    return { texts, wire: $wire, grid, footer, search, watch };
}

// A line's row as the page draws it — its buttons and its form's field — on screen unless said otherwise.
function drawRow(texts, key, { shown = true } = {}) {
    const row = html(`
        <div id="${texts.texts[key].dom}" role="row">
            <button type="button" class="rg-admin-translation-row__context">Context</button>
            <button type="button" class="rg-admin-site-text__looks-right">Looks right</button>
            <button type="button" class="rg-admin-site-text__review-again">Review again</button>
            <button type="button" class="rg-admin-site-text__suggest">Suggest change</button>
            <div class="rg-admin-site-text__editor"><textarea></textarea></div>
        </div>
    `);

    if (shown) {
        row.querySelectorAll('button, textarea').forEach((element) => onScreen(element));
    }

    return row;
}

const drawRows = (texts) => texts.order.forEach((key) => drawRow(texts, key));

const part = (texts, key, name) => document.getElementById(texts.texts[key].dom).querySelector(`.rg-admin-site-text__${name}`);

const field = (texts, key) => document.getElementById(texts.texts[key].dom).querySelector('textarea');

// The frame in which the rows Alpine drew again are shown.
const frame = () => vi.advanceTimersToNextFrame();

describe('site texts', () => {
    let scrolled;

    beforeEach(() => {
        vi.useFakeTimers();
        scrolled = [];
        override(Element.prototype, 'scrollIntoView', function (options) {
            scrolled.push([this, options]);
        });
    });

    describe('the search and the filters', () => {
        it('finds a line by its key, its English, its translation or the text it was checked on', () => {
            const { texts } = mount();

            const found = (query) => {
                texts.query = query;

                return texts.matches;
            };

            expect(found('games.ti')).toEqual(['games.title']);
            expect(found('SIGN OUT')).toEqual(['auth.logout']);
            expect(found('  anmelden ')).toEqual(['auth.login']);
            expect(found('hallo')).toEqual(['auth.welcome']);
            expect(found('punkte')).toEqual(['games.points']);
            expect(found('')).toHaveLength(5);
        });

        it('says how many lines it shows of how many there are', () => {
            const { texts } = mount();

            expect(texts.resultText).toBe('5 of 5 texts');

            texts.query = 'rate mal';

            expect(texts.resultText).toBe('1 of 5 texts');
            expect(mount({ lines: [line('one.line')] }).texts.resultText).toBe('1 of 1 text');
        });

        it('narrows the list to an area, and to a state of the check', () => {
            const { texts } = mount();

            texts.area = 'games';
            expect(texts.matches).toEqual(['games.title', 'games.points']);

            texts.mode = 'reviewed';
            expect(texts.matches).toEqual(['games.points']);

            texts.area = '';
            expect(texts.matches).toEqual(['auth.logout', 'games.points']);
        });

        it('goes back to the first page when a filter changes, and stays when one is set to what it already is', () => {
            const { texts } = mount();
            texts.goToPage(2);

            texts.query = '';
            texts.mode = 'all';
            expect(texts.current).toBe(2);

            texts.mode = 'unreviewed';
            expect(texts.current).toBe(1);
        });

        it('keeps a line whose form is open in the list whatever the filters say, until the form closes', () => {
            const { texts } = mount();
            texts.startSuggest('auth.login', 'translation');

            texts.mode = 'reviewed';
            expect(texts.matches).toEqual(['auth.login', 'auth.logout', 'games.points']);

            texts.cancelSuggest();
            expect(texts.matches).toEqual(['auth.logout', 'games.points']);
        });

        it('clears the search and every filter, and hands focus to the search', () => {
            const { texts, search } = mount();
            texts.query = 'sign';
            texts.area = 'auth';
            texts.mode = 'reviewed';

            texts.clearFilters();

            expect([texts.query, texts.area, texts.mode]).toEqual(['', '', 'all']);
            expect(texts.matches).toHaveLength(5);
            expect(document.activeElement).toBe(search);
        });
    });

    describe('the address', () => {
        it('starts from the search, the area, the state and the page the address holds', () => {
            const { texts } = mount({ at: '/admin/site-texts?q=%20%20sign%20&area=auth&mode=reviewed' });

            expect([texts.query, texts.area, texts.mode]).toEqual(['sign', 'auth', 'reviewed']);
            expect(texts.matches).toEqual(['auth.logout']);
        });

        it('cuts a long search to its limit, and leaves out an area or a state it does not know', () => {
            const { texts } = mount({ config: { queryLimit: 4 }, at: '/admin/site-texts?q=games.title&area=nowhere&mode=everything' });

            expect([texts.query, texts.area, texts.mode]).toEqual(['game', '', 'all']);
            expect(location.search).toBe('?q=game');
        });

        it.each([
            ['the page asked for', '2', 2],
            ['the last page for one past them', '9', 3],
            ['the first page for no number', 'later', 1],
            ['the first page for one under it', '-4', 1],
        ])('opens on %s', (_, page, current) => {
            const { texts } = mount({ at: `/admin/site-texts?page=${page}` });

            expect(texts.current).toBe(current);
        });

        it('keeps the search, the filters and the page in the address as they change, Livewire’s state kept', () => {
            const { texts, watch } = mount();
            window.history.replaceState({ livewire: 'kept' }, '', location.href);

            texts.query = ' sign ';
            watch.changed('query');
            texts.area = 'auth';
            watch.changed('area');
            texts.mode = 'reviewed';
            watch.changed('mode');

            expect(location.search).toBe('?q=sign&area=auth&mode=reviewed');
            expect(history.state).toEqual({ livewire: 'kept' });

            texts.clearFilters();
            texts.goToPage(3);
            watch.changed('current');

            expect(location.search).toBe('?page=3');

            texts.goToPage(1);
            watch.changed('current');

            expect(location.search).toBe('');
            expect(watch.watched().sort()).toEqual(['area', 'current', 'mode', 'query']);
        });

        it('rewrites nothing when the address already says it all', () => {
            const { texts } = mount({ at: '/admin/site-texts?mode=changed' });
            const replace = vi.spyOn(history, 'replaceState');

            texts.remember();

            expect(replace).not.toHaveBeenCalled();
        });

        it('follows a link to one line once: the key leaves the address', () => {
            mount({ at: '/admin/site-texts?mode=reviewed&key=auth.logout' });

            expect(location.search).toBe('?mode=reviewed');
        });
    });

    describe('pages', () => {
        it('draws one page of the lines at a time, and tells the footer where it stands', () => {
            const { texts } = mount();

            expect(texts.pageTexts.map((text) => text.key)).toEqual(['auth.login', 'auth.logout']);
            expect(texts.paging).toEqual({ page: 1, last: 3, total: 5, perPage: 2 });

            texts.goToPage(3);

            expect(texts.pageTexts.map((text) => text.key)).toEqual(['games.points']);
            expect(texts.pageOf('auth.welcome')).toBe(2);
            expect(texts.onPage('games.points')).toBe(true);
            expect(texts.onPage('auth.login')).toBe(false);
        });

        it('keeps a page chosen within the pages there are', () => {
            const { texts } = mount();

            texts.goToPage(9);
            expect(texts.current).toBe(3);

            texts.goToPage('two');
            expect(texts.current).toBe(1);
        });

        it('has one page, empty, when nothing is let through', () => {
            const { texts } = mount();

            texts.query = 'nothing at all';

            expect(texts.paging).toEqual({ page: 1, last: 1, total: 0, perPage: 2 });
            expect(texts.pageOf('auth.login')).toBe(null);
        });

        it('shows the list from its top when that is under the top bar, and leaves it where it is otherwise', () => {
            const { texts, grid } = mount();
            vi.spyOn(window, 'getComputedStyle').mockReturnValue({ scrollMarginTop: '64px' });

            grid.getBoundingClientRect = () => ({ top: 40 });
            texts.goToPage(2);

            expect(scrolled).toEqual([[grid, { block: 'start' }]]);

            grid.getBoundingClientRect = () => ({ top: 80 });
            texts.goToPage(3);

            expect(scrolled).toHaveLength(1);
        });

        it('shows the last page left once the lines of the page shown have all left it', () => {
            const { texts } = mount({ config: { perPage: 1 } });
            texts.mode = 'unreviewed';
            texts.goToPage(2);

            texts.review('games.title', REVIEWED);

            expect(texts.matches).toEqual(['auth.login']);
            expect(texts.current).toBe(1);
        });
    });

    describe('a link to one line', () => {
        it('shows the line on its page, marks it a while and focuses its Context button once it is drawn', () => {
            const { texts } = mount({ at: '/admin/site-texts?key=games.points' });
            const row = drawRow(texts, 'games.points');

            frame();

            expect(texts.current).toBe(3);
            expect(texts.linked).toBe('games.points');
            expect(document.activeElement).toBe(row.querySelector('.rg-admin-translation-row__context'));
            expect(scrolled).toEqual([[row, { block: 'center' }]]);

            vi.advanceTimersByTime(4000);

            expect(texts.linked).toBe(null);
        });

        it('loosens the search and the filters that would hide the line', () => {
            const { texts } = mount({ at: '/admin/site-texts?q=zzz&area=games&mode=reviewed&key=auth.login' });

            expect([texts.query, texts.area, texts.mode]).toEqual(['', '', 'all']);
            expect(texts.current).toBe(1);
        });

        it('stops waiting for a row that is never drawn', () => {
            const { texts } = mount({ at: '/admin/site-texts?key=auth.welcome' });

            for (let frames = 0; frames < 40; frames++) {
                frame();
            }

            drawRow(texts, 'auth.welcome');
            frame();

            expect(document.activeElement).toBe(document.body);
        });

        it('waits for the row to be on screen before it is focused', () => {
            const { texts } = mount({ at: '/admin/site-texts?key=auth.login' });
            const row = drawRow(texts, 'auth.login', { shown: false });

            frame();
            expect(document.activeElement).toBe(document.body);

            onScreen(row.querySelector('.rg-admin-translation-row__context'));
            frame();
            expect(document.activeElement).toBe(row.querySelector('.rg-admin-translation-row__context'));
        });

        it.each(['nothing.here', 'constructor'])('does nothing for a key it has no line for: %s', (key) => {
            const { texts } = mount({ at: `/admin/site-texts?mode=reviewed&key=${key}` });

            expect(texts.linked).toBe(null);
            expect(texts.mode).toBe('reviewed');
        });

        it('keeps the mark of a line linked again since', () => {
            const { texts } = mount();

            texts.follow('auth.login');
            vi.advanceTimersByTime(2000);
            texts.follow('auth.logout');
            vi.advanceTimersByTime(2000);

            expect(texts.linked).toBe('auth.logout');

            vi.advanceTimersByTime(2000);

            expect(texts.linked).toBe(null);
        });

        it('hands focus back to the language picker after a new target language was chosen', () => {
            const trigger = html('<button type="button" id="rg-admin-site-texts-target-trigger">German</button>');
            window.rgAdminSiteTextsRefocus = true;

            mount();

            expect(document.activeElement).toBe(trigger);
            expect(window.rgAdminSiteTextsRefocus).toBeUndefined();
        });
    });

    describe('a row', () => {
        it('names its area, or shows the area itself where it has no name', () => {
            const { texts } = mount();

            expect(texts.areaLabel('auth')).toBe('Sign-in');
            expect(texts.areaLabel('mail')).toBe('mail');
        });

        it('draws a line’s forms as one unnamed box, or named one under another', () => {
            const { texts } = mount();
            const one = [{ name: null, text: 'Sign in' }];
            const named = [{ name: 'one', text: ':count point' }];
            const two = [{ name: null, text: 'a' }, { name: null, text: 'b' }];

            expect([texts.single(one), texts.named(one)]).toEqual([true, false]);
            expect([texts.single(named), texts.named(named)]).toEqual([false, true]);
            expect([texts.single(two), texts.named(two)]).toEqual([false, true]);
        });

        it('escapes a text and isolates its placeholders left to right', () => {
            const { texts } = mount();

            expect(texts.marked('<b>Hi</b> :user_name & "you" \'all\' :1x')).toBe(
                '&lt;b&gt;Hi&lt;/b&gt; <bdi dir="ltr" class="rg-admin-site-text__placeholder">:user_name</bdi> &amp; &quot;you&quot; &#039;all&#039; :1x',
            );
            expect(texts.marked(3)).toBe('3');
        });

        it('shows its check as one badge, its note and the figures by state', () => {
            const { texts } = mount({ lines: [...LINES, line('auth.gone', { state: 'missing', note: 'Visitors read the English text' })] });

            expect(texts.badge('auth.logout')).toEqual(['success', 'Reviewed']);
            expect(texts.badge('auth.login')).toEqual(['outline', 'Not reviewed']);
            expect(texts.badge('auth.welcome')).toEqual(['warning', 'Changed since review']);
            expect(texts.badge('auth.gone')).toEqual(['outline', '']);
            expect(texts.state('auth.welcome')).toBe('changed');
            expect(texts.note('auth.gone')).toBe('Visitors read the English text');
            expect([texts.count('reviewed'), texts.count('unreviewed'), texts.count('changed')]).toEqual([2, 2, 1]);
        });
    });

    describe('Looks right', () => {
        it('records the check of the text the row shows, and the row and the figures follow', async () => {
            const { texts, wire } = mount();

            await texts.markReviewed('auth.login');

            expect(wire.markReviewed).toHaveBeenCalledWith('auth.login', 'de', 'fp-auth.login');
            expect(texts.state('auth.login')).toBe('reviewed');
            expect(texts.note('auth.login')).toBe('Checked by Ann · 30 Dec 2026');
            expect(texts.count('reviewed')).toBe(3);
            expect(texts.marking).toBe(null);
        });

        it('moves focus on to the next line still to check, on its own page', async () => {
            const { texts } = mount();
            drawRows(texts);

            await texts.markReviewed('auth.login');
            frame();

            expect(texts.current).toBe(2);
            expect(document.activeElement).toBe(part(texts, 'auth.welcome', 'looks-right'));
        });

        it('passes over the line whose form is open', async () => {
            const { texts } = mount();
            drawRows(texts);
            texts.startSuggest('auth.welcome', 'translation');

            await texts.markReviewed('auth.login');
            frame();

            expect(document.activeElement).toBe(part(texts, 'games.title', 'looks-right'));
        });

        it('moves focus to the search once no line after it is left to check', async () => {
            const { texts, search } = mount();
            drawRows(texts);

            await texts.markReviewed('games.title');
            frame();

            expect(document.activeElement).toBe(search);
        });

        it('moves focus once the rows are drawn again — in a hidden tab, which draws no frame, in the next task', async () => {
            const { texts } = mount();
            drawRows(texts);

            await texts.markReviewed('auth.login');
            vi.advanceTimersByTime(0);
            expect(document.activeElement).toBe(document.body);

            setVisibility('hidden', { tell: false });
            await texts.markReviewed('auth.welcome');
            vi.advanceTimersByTime(0);
            expect(document.activeElement).toBe(part(texts, 'games.title', 'looks-right'));
        });

        it('shows the new check in the drawer open on the line', async () => {
            const { texts } = mount();
            texts.context = { key: 'auth.login', review: null };

            await texts.markReviewed('auth.login');

            expect(texts.context.review).toEqual(REVIEWED);
        });

        it('waits while a check is on its way, and for the line whose form is open or whose draft is coming', async () => {
            const answer = later();
            const { texts, wire } = mount({ wire: { markReviewed: vi.fn(() => answer.promise) } });

            const first = texts.markReviewed('auth.login');
            await texts.markReviewed('games.title');

            expect(wire.markReviewed).toHaveBeenCalledTimes(1);

            answer.resolve({ reviewed: true, review: REVIEWED });
            await first;

            texts.startSuggest('games.title', 'translation');
            await texts.markReviewed('games.title');
            texts.cancelSuggest();
            texts.drafting = 'auth.welcome';
            await texts.markReviewed('auth.welcome');

            expect(wire.markReviewed).toHaveBeenCalledTimes(1);
        });

        it.each([
            ['says why a check was refused', { reviewed: false, error: 'Someone changed this text.' }, 'Someone changed this text.'],
            ['says a check was not recorded', null, 'The check was not recorded. Try again.'],
        ])('%s', async (_, answer, message) => {
            const { texts } = mount({ wire: { markReviewed: vi.fn(async () => answer) } });

            await texts.markReviewed('auth.login');

            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
            expect(texts.state('auth.login')).toBe('unreviewed');
            expect(texts.marking).toBe(null);
        });

        it('says so when the server does not answer', async () => {
            const { texts } = mount({ wire: { markReviewed: vi.fn(async () => Promise.reject(new Error('offline'))) } });

            await texts.markReviewed('auth.login');

            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'The check was not recorded: the server did not answer. Try again.', tone: 'error' }]);
            expect(texts.marking).toBe(null);
        });

        describe('when the list was taken elsewhere while the check was on its way', () => {
            const away = async ({ pressed = true } = {}) => {
                const answer = later();
                const mounted = mount({ wire: { markReviewed: vi.fn(() => answer.promise) } });
                const { texts, footer } = mounted;
                drawRows(texts);
                const pageTwo = onScreen(html('<button type="button" class="rg-admin-pagination__page">2</button>', footer));

                const checking = texts.markReviewed('auth.login');
                texts.goToPage(2);
                pressed && pageTwo.focus();
                answer.resolve({ reviewed: true, review: REVIEWED });
                await checking;

                return { ...mounted, pageTwo };
            };

            it('leaves the list and the focus where they were put', async () => {
                const { texts, pageTwo } = await away();

                frame();

                expect(texts.state('auth.login')).toBe('reviewed');
                expect(texts.current).toBe(2);
                expect(document.activeElement).toBe(pageTwo);
            });

            it('leaves focus that was nowhere where it is', async () => {
                await away({ pressed: false });

                frame();

                expect(document.activeElement).toBe(document.body);
            });

            it('leaves focus moved on since where it was moved', async () => {
                const { texts } = await away();
                part(texts, 'games.title', 'suggest').focus();

                frame();

                expect(document.activeElement).toBe(part(texts, 'games.title', 'suggest'));
            });

            it('hands focus from a page button gone with its page to the footer’s page shown', async () => {
                const { pageTwo, footer } = await away();
                const current = onScreen(html('<button type="button" class="rg-admin-pagination__page" aria-current="page">1</button>', footer));
                pageTwo.remove();

                frame();

                expect(document.activeElement).toBe(current);
            });

            it('hands focus to the search where there is no footer', async () => {
                const { pageTwo, search } = await away();
                pageTwo.remove();

                frame();

                expect(document.activeElement).toBe(search);
            });
        });
    });

    describe('Review again', () => {
        it('takes back the check the row shows, and focus stays on the row, now on its Looks right', async () => {
            const { texts, wire } = mount();
            drawRows(texts);

            await texts.reviewAgain('auth.logout');
            frame();

            expect(wire.reviewAgain).toHaveBeenCalledWith('auth.logout', 'de', 'fp-auth.logout', 'stamp-logout');
            expect(texts.state('auth.logout')).toBe('unreviewed');
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'Sent back to be checked again: it is Not reviewed now.', tone: 'success' }]);
            expect(document.activeElement).toBe(part(texts, 'auth.logout', 'looks-right'));
        });

        it('under Reviewed, where the row leaves the list, moves focus on to the next reviewed line', async () => {
            const { texts } = mount({ config: { perPage: 1 } });
            drawRows(texts);
            texts.mode = 'reviewed';

            await texts.reviewAgain('auth.logout');
            frame();

            expect(texts.matches).toEqual(['games.points']);
            expect(document.activeElement).toBe(part(texts, 'games.points', 'review-again'));
        });

        it('under Reviewed, moves focus to the search after the last reviewed line', async () => {
            const { texts, search } = mount();
            drawRows(texts);
            texts.mode = 'reviewed';

            await texts.reviewAgain('games.points');
            frame();

            expect(document.activeElement).toBe(search);
        });

        it('shows the check taken back in the drawer open on the line', async () => {
            const { texts } = mount();
            texts.context = { key: 'auth.logout', review: REVIEWED };

            await texts.reviewAgain('auth.logout');

            expect(texts.context.review).toEqual(REOPENED);
        });

        it('waits while a check is on its way, and for the line whose form is open or whose draft is coming', async () => {
            const { texts, wire } = mount();

            texts.marking = 'auth.login';
            await texts.reviewAgain('auth.logout');
            texts.marking = null;
            texts.startSuggest('auth.logout', 'translation');
            await texts.reviewAgain('auth.logout');
            texts.cancelSuggest();
            texts.drafting = 'auth.logout';
            await texts.reviewAgain('auth.logout');

            expect(wire.reviewAgain).not.toHaveBeenCalled();
        });

        it.each([
            ['says why it was refused', { reopened: false, error: 'Checked again since.' }, 'Checked again since.'],
            ['says it was not taken back', undefined, 'The check was not taken back. Try again.'],
        ])('%s', async (_, answer, message) => {
            const { texts } = mount({ wire: { reviewAgain: vi.fn(async () => answer) } });

            await texts.reviewAgain('auth.logout');

            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
            expect(texts.state('auth.logout')).toBe('reviewed');
        });

        it('says so when the server does not answer', async () => {
            const { texts } = mount({ wire: { reviewAgain: vi.fn(() => Promise.reject(new Error('offline'))) } });

            await texts.reviewAgain('auth.logout');

            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'The check was not taken back: the server did not answer. Try again.', tone: 'error' }]);
            expect(texts.marking).toBe(null);
        });

        it('leaves the list and the focus where they were put while it was on its way', async () => {
            const answer = later();
            const { texts } = mount({ wire: { reviewAgain: vi.fn(() => answer.promise) } });
            drawRows(texts);
            const pressed = part(texts, 'games.title', 'suggest');

            const taking = texts.reviewAgain('auth.logout');
            texts.goToPage(2);
            pressed.focus();
            answer.resolve({ reopened: true, review: REOPENED });
            await taking;
            frame();

            expect(texts.current).toBe(2);
            expect(document.activeElement).toBe(pressed);
        });
    });

    describe('a suggestion’s form', () => {
        it('opens on the line’s text as its row draws it, and its field takes focus', () => {
            const { texts } = mount();
            drawRows(texts);
            const opener = part(texts, 'auth.login', 'suggest');
            opener.focus();

            texts.startSuggest('auth.login', 'translation');

            expect(texts.editing).toEqual({
                key: 'auth.login',
                kind: 'translation',
                forms: ['Anmelden'],
                names: ['one', 'other'],
                why: '',
                error: null,
                saving: false,
                lang: 'de',
                dir: 'ltr',
                from: opener,
                ai: null,
            });
            expect(document.activeElement).toBe(field(texts, 'auth.login'));
        });

        it('opens on the English, left to right, for a change of the English; on the language’s text in its direction otherwise', () => {
            const { texts } = mount({ config: { locale: 'ar', direction: 'rtl' } });

            texts.startSuggest('auth.login', 'english');
            expect([texts.editing.forms, texts.editing.lang, texts.editing.dir]).toEqual([['Sign in'], 'en', 'ltr']);
            texts.cancelSuggest();

            texts.startSuggest('auth.login', 'question');
            expect([texts.editing.forms, texts.editing.lang, texts.editing.dir]).toEqual([['Anmelden'], 'ar', 'rtl']);
        });

        it('keeps the names of a line’s forms', () => {
            const { texts } = mount();

            texts.startSuggest('games.points', 'translation');

            expect(texts.editing.forms).toEqual([':count Punkt', ':count Punkte']);
            expect(texts.editing.names).toEqual(['one', 'other']);
        });

        it.each([
            ['one empty box for a line without a number', false, ['']],
            ['every form of the language, empty, for a line with a number', true, ['', '']],
        ])('starts a line the language lacks with %s', (_, plural, forms) => {
            const { texts } = mount({ lines: [line('auth.new', { plural, translation: [], missing: true })] });

            texts.startSuggest('auth.new', 'translation');

            expect(texts.editing.forms).toEqual(forms);
        });

        it('opens one form at a time, and none while a draft is on its way or the line’s check is being recorded', () => {
            const { texts } = mount();

            texts.startSuggest('auth.login', 'translation');
            texts.startSuggest('auth.logout', 'translation');
            expect(texts.editing.key).toBe('auth.login');
            texts.cancelSuggest();

            texts.drafting = 'games.title';
            texts.startSuggest('auth.logout', 'translation');
            texts.drafting = null;
            texts.marking = 'auth.logout';
            texts.startSuggest('auth.logout', 'translation');

            expect(texts.editing).toBe(null);
        });

        it('closes back to what opened it', () => {
            const { texts } = mount();
            const opener = onScreen(html('<button type="button">Suggest</button>'));
            opener.focus();
            texts.startSuggest('auth.login', 'translation');

            texts.cancelSuggest();
            frame();

            expect(texts.editing).toBe(null);
            expect(document.activeElement).toBe(opener);
        });

        it('closes to the row’s Suggest change when what opened it is gone, and to the search when the row is too', () => {
            const { texts, search } = mount();
            const row = drawRow(texts, 'auth.login');
            const opener = onScreen(html('<button type="button">Suggest</button>'));
            opener.focus();

            texts.startSuggest('auth.login', 'translation');
            opener.remove();
            texts.cancelSuggest();
            frame();

            expect(document.activeElement).toBe(part(texts, 'auth.login', 'suggest'));

            texts.startSuggest('auth.login', 'translation');
            row.remove();
            texts.cancelSuggest();
            frame();

            expect(document.activeElement).toBe(search);
        });

        describe('left open on another page', () => {
            it('says which page it is on, what kind it is, and keeps what is in it', () => {
                const { texts } = mount();

                expect([texts.openElsewhere, texts.openElsewhereText]).toEqual([null, '']);

                texts.startSuggest('auth.login', 'translation');
                expect(texts.openElsewhere).toBe(null);

                texts.goToPage(3);
                expect(texts.openElsewhere).toBe(1);
                expect(texts.openElsewhereText).toBe('A suggestion for auth.login is still being written, on page 1. What is in it is kept.');

                texts.editing.kind = 'english';
                expect(texts.openElsewhereText).toMatch(/^An English suggestion for auth\.login/);

                texts.editing.kind = 'question';
                expect(texts.openElsewhereText).toMatch(/^A question for auth\.login/);
            });

            it('takes the translator back to it, its field shown and focused', () => {
                const { texts } = mount();
                drawRows(texts);
                texts.startSuggest('auth.welcome', 'translation');
                texts.goToPage(1);

                texts.showOpenForm();

                expect(texts.current).toBe(2);
                expect(document.activeElement).toBe(field(texts, 'auth.welcome'));
                expect(scrolled).toEqual([[field(texts, 'auth.welcome'), { block: 'center' }]]);
            });

            it('does nothing with no form open', () => {
                const { texts } = mount();
                texts.goToPage(2);

                texts.showOpenForm();

                expect(texts.current).toBe(2);
            });
        });
    });

    describe('an AI draft', () => {
        it('asks for a draft of the line the row shows and opens its form with it, marked as the AI’s', async () => {
            const { texts, wire } = mount();
            drawRows(texts);

            await texts.draftWithAi('auth.login');

            expect(wire.aiDraft).toHaveBeenCalledWith('auth.login', 'de', 'fp-auth.login');
            expect(texts.editing).toMatchObject({ key: 'auth.login', kind: 'translation', forms: ['KI-Anmeldung'], names: ['Text'], ai: { by: 'GPT', forms: ['KI-Anmeldung'] } });
            expect(texts.announcement).toBe('The AI draft is in the form. Read it before you send it.');
            expect(texts.drafting).toBe(null);
            expect(document.activeElement).toBe(field(texts, 'auth.login'));
        });

        it('says it is asking while the draft is on its way, and the line waits', async () => {
            const answer = later();
            const { texts } = mount({ wire: { aiDraft: vi.fn(() => answer.promise) } });

            const drafting = texts.draftWithAi('auth.login');

            expect(texts.drafting).toBe('auth.login');
            expect(texts.announcement).toBe('Asking the AI for a draft…');

            answer.resolve({ drafted: true, forms: ['x'], names: ['Text'], by: null });
            await drafting;
        });

        it('fills the form already open on the line, what else was written in it kept', async () => {
            const { texts } = mount();
            drawRows(texts);
            texts.startSuggest('auth.login', 'translation');
            texts.editing.why = 'Shorter';
            const form = texts.editing;
            part(texts, 'auth.login', 'suggest').focus();

            await texts.draftWithAi('auth.login');

            expect(texts.editing).toBe(form);
            expect(texts.editing.forms).toEqual(['KI-Anmeldung']);
            expect(texts.editing.why).toBe('Shorter');
            expect(document.activeElement).toBe(field(texts, 'auth.login'));
        });

        it('asks one at a time, never into another line’s form, an English one or one being sent, nor while the check is recorded', async () => {
            const answer = later();
            const { texts, wire } = mount({ wire: { aiDraft: vi.fn(() => answer.promise) } });

            const first = texts.draftWithAi('auth.login');
            await texts.draftWithAi('auth.logout');
            answer.resolve({ drafted: false });
            await first;

            texts.startSuggest('auth.logout', 'translation');
            await texts.draftWithAi('auth.login');
            texts.editing.saving = true;
            await texts.draftWithAi('auth.logout');
            texts.cancelSuggest();
            texts.startSuggest('auth.login', 'english');
            await texts.draftWithAi('auth.login');
            texts.cancelSuggest();
            texts.marking = 'games.title';
            await texts.draftWithAi('games.title');

            expect(wire.aiDraft).toHaveBeenCalledTimes(1);
        });

        it('drops an answer the translator moved away from: the form closed meanwhile', async () => {
            const answer = later();
            const { texts } = mount({ wire: { aiDraft: vi.fn(() => answer.promise) } });
            texts.startSuggest('auth.login', 'translation');

            const drafting = texts.draftWithAi('auth.login');
            texts.cancelSuggest();
            answer.resolve({ drafted: true, forms: ['KI'], names: ['Text'], by: 'GPT' });
            await drafting;

            expect(texts.editing).toBe(null);
            expect(texts.drafting).toBe(null);
            expect(toastsOf(texts.$dispatch)).toEqual([]);
        });

        it.each([
            ['says why no draft came', { drafted: false, error: 'The AI is busy.' }, 'The AI is busy.'],
            ['says no draft came', null, 'No draft came back. Try again.'],
        ])('%s', async (_, answer, message) => {
            const { texts } = mount({ wire: { aiDraft: vi.fn(async () => answer) } });

            await texts.draftWithAi('auth.login');

            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
            expect([texts.editing, texts.drafting]).toEqual([null, null]);
        });

        it.each([
            ['on another page now', (texts) => texts.goToPage(2), 'That line is on another page now, so its draft was not opened. Ask again from its page.'],
            ['hidden by the filters now', (texts) => (texts.mode = 'changed'), 'The filters hide that line now, so its draft was not opened. Ask again once it shows.'],
        ])('opens no form for a line %s', async (_, move, message) => {
            const answer = later();
            const { texts } = mount({ wire: { aiDraft: vi.fn(() => answer.promise) } });

            const drafting = texts.draftWithAi('auth.login');
            move(texts);
            answer.resolve({ drafted: true, forms: ['KI'], names: ['Text'], by: 'GPT' });
            await drafting;

            expect(texts.editing).toBe(null);
            expect(texts.drafting).toBe(null);
            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
        });

        it('says so when the server does not answer, unless the translator has moved on', async () => {
            const { texts } = mount({ wire: { aiDraft: vi.fn(() => Promise.reject(new Error('offline'))) } });

            await texts.draftWithAi('auth.login');

            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'No draft came back: the server did not answer. Try again.', tone: 'error' }]);
            expect(texts.drafting).toBe(null);

            const answer = later();
            texts.$wire.aiDraft = vi.fn(() => answer.promise);
            const drafting = texts.draftWithAi('auth.login');
            texts.cancelSuggest();
            answer.reject(new Error('offline'));
            await drafting;

            expect(toastsOf(texts.$dispatch)).toHaveLength(1);
        });

        it('says whose draft is in the form, and once it has been changed', async () => {
            const { texts } = mount();

            expect(texts.aiNote()).toBe('');

            await texts.draftWithAi('auth.login');

            expect(texts.aiNote()).toBe('AI draft · GPT. Read it and change what needs changing before you send it.');

            texts.editing.forms[0] = 'Anmeldung';
            texts.editing.ai.by = null;

            expect(texts.aiNote()).toBe('AI draft, edited. Read it and change what needs changing before you send it.');
        });
    });

    describe('sending a suggestion', () => {
        it('sends the forms written, why, and the text the row showed; the row shows it as the viewer’s', async () => {
            const { texts, wire } = mount();
            texts.startSuggest('auth.login', 'translation');
            texts.editing.forms = ['Einloggen'];
            texts.editing.why = 'Shorter';

            await texts.sendSuggestion();

            expect(wire.suggestChange).toHaveBeenCalledWith('auth.login', 'de', 'translation', ['Einloggen'], 'Shorter', 'fp-auth.login', false);
            expect(texts.texts['auth.login'].mine).toEqual([{ id: 70, kind: 'translation', proposed: 'proposed' }]);
            expect(texts.editing).toBe(null);
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'Sent. An administrator decides; nothing changes on the site until a release.', tone: 'success' }]);
        });

        it('sends an AI draft as its forms joined, said to be the AI’s', async () => {
            const { texts, wire } = mount({ wire: { aiDraft: vi.fn(async () => ({ drafted: true, forms: [':count Punkt', ':count Punkte'], names: ['one', 'other'], by: 'GPT' })) } });
            texts.goToPage(3);
            await texts.draftWithAi('games.points');

            await texts.sendSuggestion();

            expect(wire.suggestChange).toHaveBeenCalledWith('games.points', 'de', 'translation', ':count Punkt|:count Punkte', '', 'fp-games.points', true);
        });

        it('replaces the viewer’s earlier one of its kind, the English one listed last', async () => {
            const { texts } = mount({ lines: [line('auth.login', { mine: [{ id: 1, kind: 'english' }, { id: 2, kind: 'translation' }] })] });
            texts.startSuggest('auth.login', 'translation');

            await texts.sendSuggestion();

            expect(texts.texts['auth.login'].mine.map((mine) => mine.id)).toEqual([70, 1]);
        });

        it('asks a question about the line', async () => {
            const { texts, wire } = mount();
            texts.startSuggest('auth.login', 'question');
            texts.editing.why = 'Formal or not?';

            await texts.sendSuggestion();

            expect(wire.askQuestion).toHaveBeenCalledWith('auth.login', 'de', 'Formal or not?', 'fp-auth.login');
            expect(wire.suggestChange).not.toHaveBeenCalled();
            expect(texts.texts['auth.login'].mine).toEqual([{ id: 80, kind: 'question', proposed: 'asked' }]);
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'Asked. The answer shows here once an administrator gives it.', tone: 'success' }]);
        });

        it('shows a problem with what was written at the field, the form left open', async () => {
            const { texts } = mount({ wire: { suggestChange: vi.fn(async () => ({ suggested: false, field: true, error: 'Keep :name' })) } });
            texts.startSuggest('auth.welcome', 'translation');

            await texts.sendSuggestion();

            expect(texts.editing).toMatchObject({ key: 'auth.welcome', error: 'Keep :name', saving: false });
            expect(toastsOf(texts.$dispatch)).toEqual([]);
        });

        it.each([
            ['a suggestion refused', 'translation', { suggestChange: vi.fn(async () => ({ suggested: false, error: 'Closed for now.' })) }, 'Closed for now.'],
            ['a suggestion not sent', 'translation', { suggestChange: vi.fn(async () => null) }, 'The suggestion was not sent. Try again.'],
            ['a question not sent', 'question', { askQuestion: vi.fn(async () => ({ asked: false })) }, 'The question was not sent. Try again.'],
            ['a suggestion the server did not answer', 'english', { suggestChange: vi.fn(() => Promise.reject(new Error('offline'))) }, 'The suggestion was not sent: the server did not answer. Try again.'],
            ['a question the server did not answer', 'question', { askQuestion: vi.fn(() => Promise.reject(new Error('offline'))) }, 'The question was not sent: the server did not answer. Try again.'],
        ])('says so of %s, the form left open', async (_, kind, wire, message) => {
            const { texts } = mount({ wire });
            texts.startSuggest('auth.login', kind);

            await texts.sendSuggestion();

            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
            expect(texts.editing).toMatchObject({ key: 'auth.login', saving: false });
        });

        it('sends nothing without a form, nor a form twice', async () => {
            const answer = later();
            const { texts, wire } = mount({ wire: { suggestChange: vi.fn(() => answer.promise) } });

            await texts.sendSuggestion();
            texts.startSuggest('auth.login', 'translation');
            const sending = texts.sendSuggestion();
            await texts.sendSuggestion();
            answer.resolve({ suggested: true, mine: { id: 70, kind: 'translation' } });
            await sending;

            expect(wire.suggestChange).toHaveBeenCalledTimes(1);
        });

        it('leaves open a form opened after this one was cancelled while it was on its way', async () => {
            const answer = later();
            const { texts } = mount({ wire: { suggestChange: vi.fn(() => answer.promise) } });
            texts.startSuggest('auth.login', 'translation');

            const sending = texts.sendSuggestion();
            texts.cancelSuggest();
            texts.startSuggest('auth.logout', 'translation');
            answer.resolve({ suggested: true, mine: { id: 70, kind: 'translation' } });
            await sending;

            expect(texts.editing.key).toBe('auth.logout');
            expect(texts.texts['auth.login'].mine).toEqual([{ id: 70, kind: 'translation' }]);
        });
    });

    describe('withdrawing a suggestion', () => {
        const withMine = () => [line('auth.login', { mine: [{ id: 3, kind: 'translation' }, { id: 4, kind: 'english' }] })];

        it('shows what of the viewer’s the server says is left, and focus goes on to the row’s Suggest change', async () => {
            const { texts, wire } = mount({ lines: withMine(), wire: { withdrawSuggestion: vi.fn(async () => ({ withdrawn: true, mine: [{ id: 2, kind: 'translation' }] })) } });
            drawRow(texts, 'auth.login');

            await texts.withdraw('auth.login', 3);

            expect(wire.withdrawSuggestion).toHaveBeenCalledWith(3, 'de');
            expect(texts.texts['auth.login'].mine).toEqual([{ id: 2, kind: 'translation' }]);
            expect(document.activeElement).toBe(part(texts, 'auth.login', 'suggest'));
            expect(texts.withdrawing).toBe(false);
        });

        it('drops the one withdrawn where the server says nothing of the rest', async () => {
            const { texts } = mount({ lines: withMine(), wire: { withdrawSuggestion: vi.fn(async () => ({ withdrawn: true })) } });

            await texts.withdraw('auth.login', 3);

            expect(texts.texts['auth.login'].mine).toEqual([{ id: 4, kind: 'english' }]);
        });

        it.each([
            ['refused', vi.fn(async () => ({ withdrawn: false, error: 'Already decided.' })), 'Already decided.'],
            ['not withdrawn', vi.fn(async () => null), 'It was not withdrawn. Try again.'],
            ['not answered', vi.fn(() => Promise.reject(new Error('offline'))), 'It was not withdrawn: the server did not answer. Try again.'],
        ])('says so of one %s, and the row keeps it', async (_, withdrawSuggestion, message) => {
            const { texts } = mount({ lines: withMine(), wire: { withdrawSuggestion } });

            await texts.withdraw('auth.login', 3);

            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
            expect(texts.texts['auth.login'].mine).toHaveLength(2);
            expect(texts.withdrawing).toBe(false);
        });

        it('withdraws one at a time', async () => {
            const answer = later();
            const { texts, wire } = mount({ lines: withMine(), wire: { withdrawSuggestion: vi.fn(() => answer.promise) } });

            const first = texts.withdraw('auth.login', 3);
            await texts.withdraw('auth.login', 4);
            answer.resolve({ withdrawn: true });
            await first;

            expect(wire.withdrawSuggestion).toHaveBeenCalledTimes(1);
        });
    });

    describe('the context drawer', () => {
        it('opens on the line’s context, its check read afresh and its note in the field', async () => {
            const context = { key: 'auth.login', fingerprint: 'fp-auth.login', review: REVIEWED, note: { text: 'Formal: Sie' }, others: [] };
            const { texts, wire } = mount({ wire: { context: vi.fn(async () => context) } });
            texts.others = 'fr';
            texts.mail = { subject: [] };

            await texts.openContext('auth.login');

            expect(wire.context).toHaveBeenCalledWith('auth.login', 'de');
            expect(texts.context).toBe(context);
            expect(texts.state('auth.login')).toBe('reviewed');
            expect([texts.noteDraft, texts.others, texts.mail]).toEqual(['Formal: Sie', '', null]);
        });

        it('leaves the row’s check alone once a release changed the text, and asks for a reload', async () => {
            const { texts } = mount({ wire: { context: vi.fn(async (key) => ({ key, fingerprint: 'fp-newer', review: REVIEWED, note: null, others: [] })) } });

            await texts.openContext('auth.login');

            expect(texts.state('auth.login')).toBe('unreviewed');
            expect(texts.context.key).toBe('auth.login');
            expect(texts.noteDraft).toBe('');
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'A release changed this text since the page was opened. Reload the page to check it as it is now.', tone: 'error' }]);
        });

        it('shows only the latest opening asked for', async () => {
            const answers = { 'auth.login': later(), 'auth.logout': later() };
            const { texts } = mount({ wire: { context: vi.fn((key) => answers[key].promise) } });

            const first = texts.openContext('auth.login');
            const second = texts.openContext('auth.logout');
            answers['auth.logout'].resolve({ key: 'auth.logout', fingerprint: 'fp-auth.logout', review: REVIEWED, note: null, others: [] });
            await second;
            answers['auth.login'].resolve({ key: 'auth.login', fingerprint: 'fp-auth.login', review: REVIEWED, note: null, others: [] });
            await first;

            expect(texts.context.key).toBe('auth.logout');
            expect(texts.state('auth.login')).toBe('unreviewed');
        });

        it('drops an answer that comes after the drawer was closed', async () => {
            const answer = later();
            const { texts } = mount({ wire: { context: vi.fn(() => answer.promise) } });

            const opening = texts.openContext('auth.login');
            texts.closeContext();
            answer.resolve({ key: 'auth.login', fingerprint: 'fp-auth.login', review: REVIEWED, note: null, others: [] });
            await opening;

            expect(texts.context).toBe(null);
        });

        it.each([
            ['no longer in the release', vi.fn(async () => null)],
            ['the server did not answer for', vi.fn(() => Promise.reject(new Error('offline')))],
        ])('says a line %s is to be reloaded', async (_, context) => {
            const { texts } = mount({ wire: { context } });

            await texts.openContext('auth.login');

            expect(texts.context).toBe(null);
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'This text is not in the release any more. Reload the page to see the current texts.', tone: 'error' }]);
        });

        it('closes, its email preview with it', () => {
            const { texts } = mount();
            texts.context = { key: 'auth.login' };
            texts.mail = { subject: [] };

            texts.closeContext();

            expect([texts.context, texts.mail]).toEqual([null, null]);
        });

        it('finds the line in the other languages by what is typed in its search', () => {
            const { texts } = mount();
            const others = [{ code: 'fr', search: 'french fr connexion' }, { code: 'es', search: 'spanish es acceder' }];

            expect(texts.otherLanguages).toEqual([]);

            texts.context = { key: 'auth.login', others };

            expect(texts.otherLanguages).toEqual(others);

            texts.others = '  FRENCH ';

            expect(texts.otherLanguages).toEqual([others[0]]);
        });
    });

    describe('the note for translators', () => {
        const opened = async (wire = {}, note = { text: 'Old note' }) => {
            const mounted = mount({ wire: { context: vi.fn(async (key) => ({ key, fingerprint: `fp-${key}`, review: REVIEWED, note, others: [] })), ...wire } });
            await mounted.texts.openContext('auth.login');

            return mounted;
        };

        it('saves the note against the one the drawer opened on, and every translator of the line sees it', async () => {
            const { texts, wire } = await opened();
            texts.noteDraft = 'New note';

            await texts.saveNote();

            expect(wire.saveNote).toHaveBeenCalledWith('auth.login', 'New note', 'Old note');
            expect(texts.context.note).toEqual({ text: 'New note' });
            expect(texts.noteDraft).toBe('New note');
            expect(texts.texts['auth.login'].lineNote).toBe('New note');
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'Note saved. Every translator of this line sees it.', tone: 'success' }]);
            expect(texts.savingNote).toBe(false);
        });

        it('takes the note away once it is emptied', async () => {
            const { texts, wire } = await opened({}, null);
            texts.texts['auth.login'].lineNote = 'Old note';

            await texts.saveNote();

            expect(wire.saveNote).toHaveBeenCalledWith('auth.login', '', '');
            expect(texts.texts['auth.login'].lineNote).toBe(null);
            expect(texts.noteDraft).toBe('');
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'Note taken away.', tone: 'success' }]);
        });

        it('keeps what was typed in the field while the note was on its way', async () => {
            const answer = later();
            const { texts } = await opened({ saveNote: vi.fn(() => answer.promise) });
            texts.noteDraft = 'New note';

            const saving = texts.saveNote();
            texts.noteDraft = 'Newer note';
            answer.resolve({ saved: true, note: { text: 'New note' } });
            await saving;

            expect(texts.noteDraft).toBe('Newer note');
            expect(texts.texts['auth.login'].lineNote).toBe('New note');
        });

        it.each([
            ['refused', vi.fn(async () => ({ saved: false, error: 'Changed by someone else.' })), 'Changed by someone else.'],
            ['not saved', vi.fn(async () => null), 'The note was not saved. Try again.'],
            ['not answered', vi.fn(() => Promise.reject(new Error('offline'))), 'The note was not saved: the server did not answer. Try again.'],
        ])('says so of a note %s, the field kept', async (_, saveNote, message) => {
            const { texts } = await opened({ saveNote });
            texts.noteDraft = 'New note';

            await texts.saveNote();

            expect(toastsOf(texts.$dispatch)).toEqual([{ message, tone: 'error' }]);
            expect(texts.noteDraft).toBe('New note');
            expect(texts.savingNote).toBe(false);
        });

        it('saves nothing without a drawer, nor twice at once', async () => {
            const answer = later();
            const { texts, wire } = mount({ wire: { saveNote: vi.fn(() => answer.promise) } });

            await texts.saveNote();
            texts.context = { key: 'auth.login', note: null };
            const saving = texts.saveNote();
            await texts.saveNote();
            answer.resolve({ saved: true, note: null });
            await saving;

            expect(wire.saveNote).toHaveBeenCalledTimes(1);
        });
    });

    describe('the email preview', () => {
        it('draws the line’s email, and the preview takes the focus', async () => {
            const { texts, wire } = mount();
            const subject = html('<p id="rg-admin-site-texts-mail-subject" tabindex="-1">Subject</p>');
            texts.context = { key: 'auth.login' };

            await texts.loadMail();

            expect(wire.mailPreview).toHaveBeenCalledWith('auth.login', 'de');
            expect(texts.mail).toEqual({ subject: ['Your ', 'code', ''] });
            expect(document.activeElement).toBe(subject);
            expect(texts.mailLoading).toBe(false);
        });

        it('says so of an email that could not be drawn', async () => {
            const { texts } = mount({ wire: { mailPreview: vi.fn(async () => null) } });
            texts.context = { key: 'auth.login' };

            await texts.loadMail();

            expect(texts.mail).toBe(null);
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'This email could not be drawn. Reload the page and try again.', tone: 'error' }]);
            expect(texts.mailLoading).toBe(false);
        });

        it('drops an email that comes once the drawer moved on to another line', async () => {
            const answer = later();
            const { texts } = mount({ wire: { mailPreview: vi.fn(() => answer.promise) } });
            texts.context = { key: 'auth.login' };

            const loading = texts.loadMail();
            texts.context = { key: 'auth.logout' };
            answer.resolve(null);
            await loading;

            expect(texts.mail).toBe(null);
            expect(toastsOf(texts.$dispatch)).toEqual([]);
        });

        it('says so when the server does not answer', async () => {
            const { texts } = mount({ wire: { mailPreview: vi.fn(() => Promise.reject(new Error('offline'))) } });
            texts.context = { key: 'auth.login' };

            await texts.loadMail();

            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'The email was not drawn: the server did not answer. Try again.', tone: 'error' }]);
            expect(texts.mailLoading).toBe(false);
        });

        it('asks for nothing without a drawer, nor twice at once', async () => {
            const answer = later();
            const { texts, wire } = mount({ wire: { mailPreview: vi.fn(() => answer.promise) } });

            await texts.loadMail();
            texts.context = { key: 'auth.login' };
            const loading = texts.loadMail();
            await texts.loadMail();
            answer.resolve({ subject: [] });
            await loading;

            expect(wire.mailPreview).toHaveBeenCalledTimes(1);
        });
    });

    describe('the target language', () => {
        it('asks the server for the language chosen, the screen busy until it is drawn anew', async () => {
            const { texts, wire } = mount();

            texts.chooseTarget('fr');
            await settle();

            expect(wire.$set).toHaveBeenCalledWith('locale', 'fr');
            expect(texts.switching).toBe(true);
            expect(window.rgAdminSiteTextsRefocus).toBe(true);
            expect(toastsOf(texts.$dispatch)).toEqual([]);
        });

        it('asks nothing for the language shown, nor while another is on its way', () => {
            const { texts, wire } = mount();

            texts.chooseTarget('de');
            texts.chooseTarget('fr');
            texts.chooseTarget('es');

            expect(wire.$set.mock.calls).toEqual([['locale', 'fr']]);
        });

        it('puts the language back and says so when the switch fails', async () => {
            const { texts, wire } = mount({ wire: { $set: vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValue() } });

            texts.chooseTarget('fr');
            await settle();

            expect(wire.$set.mock.calls).toEqual([['locale', 'fr'], ['locale', 'de', false]]);
            expect(texts.switching).toBe(false);
            expect(window.rgAdminSiteTextsRefocus).toBeUndefined();
            expect(toastsOf(texts.$dispatch)).toEqual([{ message: 'The language was not switched: the server did not answer. Try again.', tone: 'error' }]);
        });
    });
});
