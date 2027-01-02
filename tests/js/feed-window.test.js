import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, onCleanup, onScreen, override, stubAlpine, stubResizeObserver } from './support.js';

// jsdom lays nothing out, so the feed is laid out here as a phone would: its items one under another from the page's
// top, a box as tall as its style says and a card as tall as its data-height, under a screen 800 px tall scrolled to
// `y`, the list `width` wide. Only the list and its own items have a place; anything else measures nothing.
const SCREEN = 800;

function layOut(list) {
    const page = { y: 0, width: 600 };
    const height = (item) => (item.hasAttribute('data-feed-kept') ? parseFloat(item.style.height) : Number(item.dataset.height));

    override(window.Element.prototype, 'getBoundingClientRect', function () {
        const items = [...list.children];
        const index = items.indexOf(this);

        if (this === list) {
            return { top: -page.y, bottom: 0, height: 0, width: page.width };
        }

        if (index === -1) {
            return { top: 0, bottom: 0, height: 0 };
        }

        const top = items.slice(0, index).reduce((sum, item) => sum + height(item), 0) - page.y;

        return { top, bottom: top + height(this), height: height(this) };
    });
    override(window, 'innerHeight', SCREEN);
    override(window, 'scrollBy', vi.fn((x, y) => (page.y += y)));
    onScreen(list);

    return page;
}

const card = (id, { height = 500, inner = '' } = {}) => `<div data-testid="post-card" data-post-id="${id}" wire:key="${id}" data-height="${height}">${inner}</div>`;

// What the cards' own components hold, by post: what Alpine would hand back for each card (rgCardVoting and the
// card's menu and dialog).
const idle = () => ({ votePending: false, answerPending: {}, postMenuOpen: false, deleteOpen: false, selected: false });

// Livewire's interceptAction as the window uses it: `call` starts a call of a component's method for a post, as the
// cards make them, and hands back `finish` for when its answer is in.
function stubVoting() {
    const interceptors = [];

    window.Livewire = {
        interceptAction: (interceptor) => {
            interceptors.push(interceptor);

            return () => interceptors.splice(interceptors.indexOf(interceptor), 1);
        },
    };

    return {
        interceptors,
        call: (method, postId, component = 'voting.card-voting') => {
            const finished = [];

            interceptors.forEach((interceptor) => interceptor({
                action: { component: { name: component }, name: method, params: [postId] },
                onFinish: (callback) => finished.push(callback),
            }));

            return { finish: () => finished.forEach((callback) => callback()) };
        },
    };
}

const ids = (list, which) => [...list.children].filter(which).map((item) => Number(item.dataset.postId ?? item.dataset.feedKept));
const drawn = (list) => ids(list, (item) => item.dataset.testid === 'post-card');
const kept = (list) => ids(list, (item) => item.hasAttribute('data-feed-kept'));
const resting = (list) => ids(list, (item) => item.hasAttribute('data-feed-resting'));
const box = (list, id) => list.querySelector(`:scope > [data-feed-kept="${id}"]`);
const cardOf = (list, id) => list.querySelector(`:scope > [data-post-id="${id}"]`);
const copyOf = (list, id) => box(list, id).querySelector(':scope > template').content.firstElementChild;
const range = (from, to) => Array.from({ length: to - from + 1 }, (_, index) => from + index);

// The window's next looks run: each waits for the next frame, which a fake clock draws every 16 ms.
const tick = () => vi.advanceTimersByTimeAsync(50);

describe('feed-window', () => {
    let alpine;
    let resizing;
    let feedWindow;
    let markupOf;
    let states;
    // Alpine's start of a card: as the page's Alpine starts one put in (`started`), or as the window asks it to.
    let startCard;
    let initTree;

    beforeEach(async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance', 'requestAnimationFrame', 'cancelAnimationFrame'] });
        alpine = stubAlpine();
        resizing = stubResizeObserver();
        states = new Map();
        startCard = () => {};
        initTree = vi.fn((element) => startCard(element));
        window.Alpine.initTree = initTree;
        ({ feedWindow, markupOf } = await load('feed-window'));
    });

    // A feed of `count` cards of 500 px, Post 0 first, each card with its Alpine state; a card the page puts in again
    // is started afresh, as Alpine starts it (`started`), unless it is put in out of Alpine's sight (mutateDom).
    function feed(count, { heights = {}, inner = {}, started: startedAs = idle } = {}) {
        const root = html(`<div data-testid="endless-feed"><div data-posts>${range(0, count - 1).map((id) => card(id, { height: heights[id] ?? 500, inner: inner[id] ?? '' })).join('')}</div></div>`);
        const list = root.firstElementChild;

        alpine.bind(root, {});
        [...list.children].forEach((item) => states.set(Number(item.dataset.postId), alpine.bind(item, idle())));

        startCard = (node) => states.set(Number(node.dataset.postId), alpine.bind(node, startedAs()));
        const seen = (records) => records.forEach((record) => record.addedNodes.forEach((node) => {
            if (node.dataset?.testid === 'post-card') {
                startCard(node);
            }
        }));
        const started = new MutationObserver(seen);
        started.observe(list, { childList: true });
        // As Alpine's own: what came before is seen, what comes within is not.
        window.Alpine.mutateDom = (callback) => {
            seen(started.takeRecords());

            try {
                return callback();
            } finally {
                started.takeRecords();
            }
        };

        return { list, root, page: layOut(list) };
    }

    async function open(list, { near = 2, selection = () => undefined } = {}) {
        const keeper = feedWindow(list, { near: () => near, selection });
        onCleanup(() => keeper.stop());
        await tick();

        return keeper;
    }

    // The page scrolled to `y`, as the visitor scrolls it, and left there long enough for far cards to be kept out.
    async function scrollTo(page, y) {
        page.y = y;
        window.dispatchEvent(new Event('scroll'));
        await vi.advanceTimersByTimeAsync(300);
    }

    describe('which cards are drawn', () => {
        it('draws the cards on the screen and so many on each side, keeping the rest in boxes', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;

            await open(list);

            // Posts 15 and 16 are on the screen; two on each side are drawn, and one more before a card is kept out.
            expect(drawn(list)).toEqual(range(12, 19));
            expect(kept(list)).toEqual([...range(0, 11), ...range(20, 29)]);
        });

        it('keeps every post on the page once, in its order', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;

            await open(list);

            expect(ids(list, () => true)).toEqual(range(0, 29));
        });

        it('brings the kept cards back as the visitor scrolls near them, and keeps out those left behind', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);

            await scrollTo(page, 2 * 500);

            expect(drawn(list)).toEqual(range(0, 5));
            expect(kept(list)).toEqual(range(6, 29));
        });

        it('puts cards back a few at a time, each few in a frame of its own', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            const keeper = await open(list);
            // Each card started takes 6 ms of the clock, as a slow phone's would.
            let clock = 0;
            override(performance, 'now', () => (clock += 6));

            page.y = 2 * 500;
            window.dispatchEvent(new Event('scroll'));
            await vi.advanceTimersToNextTimerAsync();

            // Some of the six it comes to, not all of them in one task: those on the screen first. The rest wait for
            // the browser to draw the next frame.
            expect(drawn(list).length).toBeLessThan(8 + 6);
            expect(drawn(list)).toEqual(expect.arrayContaining([2, 3]));
            expect(keeper.describe().running).toBe(true);

            // Asked again on the way, it goes on with the same work, not a second one beside it, to every card it comes to.
            window.dispatchEvent(new Event('scroll'));
            await tick();

            expect(drawn(list).filter((id) => id < 12)).toEqual(range(0, 5));
        });

        it('asks nothing anew while the cards on the screen stay the same', async () => {
            const { list, page } = feed(30);
            states.get(1).votePending = true;
            page.y = 15 * 500;
            await open(list);
            states.get(1).votePending = false;

            await scrollTo(page, page.y + 100);

            // Its vote answered, the card far up is kept out only when the screen moves on to other cards.
            expect(drawn(list)).toContain(1);

            await scrollTo(page, page.y + 500);

            expect(drawn(list)).not.toContain(1);
        });

        it('keeps nothing out while the visitor scrolls, until they stop', async () => {
            const { list, page } = feed(30);
            await open(list);
            expect(drawn(list)).toEqual(range(0, 4));

            page.y = 15 * 500;
            window.dispatchEvent(new Event('scroll'));
            await vi.advanceTimersByTimeAsync(100);

            // The cards it comes to are back at once; the ones behind wait.
            expect(drawn(list)).toEqual([...range(0, 4), ...range(13, 18)]);

            await vi.advanceTimersByTimeAsync(200);

            expect(drawn(list)).toEqual(range(13, 18));
        });

        it('keeps cards out at once, scrolling or not, from a feed grown well past its window', async () => {
            const { list } = feed(5);
            const keeper = await open(list);

            window.dispatchEvent(new Event('scroll'));
            list.insertAdjacentHTML('beforeend', range(5, 44).map((id) => card(id)).join(''));
            keeper.changed();
            await tick();

            expect(drawn(list)).toEqual(range(0, 4));
        });

        it('leaves a feed alone while its layout hides it', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            list.getClientRects = () => [];

            await open(list);

            expect(kept(list)).toEqual([]);
        });

        describe('with nothing to measure against', () => {
            // Each wait the window can be in, and what the page is like as it begins.
            const waits = {
                waiting: async (page) => {
                    page.y = 15 * 500;
                },
                held: async (page) => {
                    states.get(0).postMenuOpen = true;
                    await scrollTo(page, 15 * 500);
                },
                starting: async (page) => {
                    await scrollTo(page, 15 * 500);
                    page.y = 0;
                },
            };

            // How the feed goes, and how it comes back: shown again, the browser tells its observer of the width it has;
            // given cards, the feed says so itself.
            const gone = {
                'hidden by its layout': (list, page) => {
                    const shown = list.getClientRects;
                    list.getClientRects = () => [];
                    page.width = 0;
                    resizing.resize(list);

                    return () => {
                        list.getClientRects = shown;
                        page.width = 600;
                        resizing.resize(list);
                    };
                },
                'with its last card gone': (list, page, keeper) => {
                    const cards = [...list.children];
                    list.replaceChildren();
                    keeper.changed();

                    return () => {
                        list.append(...cards);
                        keeper.changed();
                    };
                },
            };

            it.each(Object.keys(gone).flatMap((how) => Object.keys(waits).map((wait) => [how, wait])))('asks for nothing more %s, however it was waiting (%s)', async (how, wait) => {
                const { list, page } = feed(30);
                const keeper = await open(list);
                resizing.resize(list);
                await waits[wait](page);
                window.dispatchEvent(new Event('scroll'));
                await tick();
                expect(keeper.describe()[wait]).toBe(true);

                const back = gone[how](list, page, keeper);
                // The one look a wait asks for, and no other after it.
                await vi.advanceTimersByTimeAsync(1_100);

                expect(vi.getTimerCount()).toBe(0);
                expect(keeper.describe()).toMatchObject({ waiting: false, held: false, starting: false });

                // Back at another place on the page, it is looked at anew: the cards there are drawn and started, and
                // those far from it kept out.
                states.forEach((state) => (state.postMenuOpen = false));
                page.y = 8 * 500;
                back();
                await vi.advanceTimersByTimeAsync(1_100);

                expect(keeper.describe()).toMatchObject({ onScreen: [8, 9], waiting: false, held: false, starting: false });
                expect(drawn(list)).toEqual(range(6, 11));
                expect(keeper.describe().unstarted).not.toContain(8);
                expect(vi.getTimerCount()).toBe(0);
            });
        });

        it('looks no more once stopped while it waits for the next frame', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            const keeper = await open(list);
            let clock = 0;
            override(performance, 'now', () => (clock += 6));

            page.y = 2 * 500;
            window.dispatchEvent(new Event('scroll'));
            await vi.advanceTimersToNextTimerAsync();
            const before = drawn(list);
            keeper.stop();
            await tick();

            expect(drawn(list)).toEqual(before);
            expect(keeper.describe()).toMatchObject({ running: false, timers: { task: false, settle: false, frame: false } });
        });

        it('asks for nothing more once stopped', async () => {
            const { list, page } = feed(30);
            const keeper = await open(list);

            keeper.stop();
            await scrollTo(page, 15 * 500);

            expect(drawn(list)).toEqual(range(0, 4));
            expect(resizing.observers.flatMap((observer) => observer.observed)).toEqual([]);
        });
    });

    describe('a box', () => {
        it('is as tall as its card, and has a key of its own', async () => {
            const { list, page } = feed(30, { heights: { 3: 640 } });
            page.y = 640 + 14 * 500;

            await open(list);

            expect(box(list, 3).style.height).toBe('640px');
            expect(box(list, 3).getAttribute('wire:key')).toBe('kept-3');
            expect(box(list, 3).hasAttribute('data-post-id')).toBe(false);
        });

        it('keeps a copy of its card in a template, as it was left, its components\' state written onto it first', async () => {
            const { list, page } = feed(30, { inner: { 1: '<button aria-pressed="false">Up</button><div wire:id="save-1" wire:snapshot="first"></div>' } });
            const save = cardOf(list, 1).querySelector('[wire\\:id]');
            save.__livewire = { inscribeSnapshotAndEffectsOnElement: () => save.setAttribute('wire:snapshot', 'latest') };
            cardOf(list, 1).querySelector('button').setAttribute('aria-pressed', 'true');
            page.y = 15 * 500;

            await open(list);

            const copy = markupOf(box(list, 1));
            expect(copy).toBeInstanceOf(DocumentFragment);
            expect(copy.querySelector('button').getAttribute('aria-pressed')).toBe('true');
            expect(copy.querySelector('[wire\\:id]').getAttribute('wire:snapshot')).toBe('latest');
            expect(box(list, 1).querySelector('button')).toBeNull();
        });

        it('gives its card back, as it was, a card the page starts afresh', async () => {
            const { list, page } = feed(30, { inner: { 1: '<button aria-pressed="false">Up</button>' } });
            const first = cardOf(list, 1);
            first.querySelector('button').setAttribute('aria-pressed', 'true');
            page.y = 15 * 500;
            await open(list);

            await scrollTo(page, 0);

            const back = cardOf(list, 1);
            expect(back).not.toBe(first);
            expect(back.querySelector('button').getAttribute('aria-pressed')).toBe('true');
            expect(box(list, 1)).toBeNull();
        });

        it('leaves the page when it holds no card to give back', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);
            box(list, 10).querySelector('template').content.replaceChildren();

            await scrollTo(page, 10 * 500);

            expect(ids(list, () => true)).not.toContain(10);
        });

        it('is a card\'s own markup for what is told of it meanwhile, as a drawn card is', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);

            expect(markupOf(cardOf(list, 15))).toBe(cardOf(list, 15));
            expect(markupOf(box(list, 1)).firstElementChild.dataset.postId).toBe('1');
        });
    });

    describe('a card the visitor is busy with', () => {
        it.each([
            ['a vote on its way', (state) => (state.votePending = true)],
            ['an answer on its way', (state) => (state.answerPending = { looks: true })],
            ['its menu open', (state) => (state.postMenuOpen = true)],
            ['its delete confirmation open', (state) => (state.deleteOpen = true)],
            ['its post open in the panel', (state) => (state.selected = true)],
        ])('stays drawn far from the screen with %s', async (_, busy) => {
            const { list, page } = feed(30);
            busy(states.get(1));
            page.y = 15 * 500;

            await open(list);

            expect(drawn(list)).toEqual([1, ...range(12, 19)]);
        });

        it.each([
            ['the focus', (item) => {
                item.insertAdjacentHTML('beforeend', '<button>Up</button>');
                item.querySelector('button').focus();
            }],
            ['a request from it on its way', (item) => item.insertAdjacentHTML('beforeend', '<button data-loading="true">Save</button>')],
            ['a dialog open', (item) => item.insertAdjacentHTML('beforeend', '<div role="dialog"></div>')],
        ])('stays drawn far from the screen holding %s', async (_, busy) => {
            const { list, page } = feed(30);
            busy(cardOf(list, 1));
            page.y = 15 * 500;

            await open(list);

            expect(drawn(list)).toContain(1);
        });

        it('is kept out like any other holding the focus a press left on it, not one moved there by keyboard', async () => {
            const { list, page } = feed(30, { inner: { 1: '<button>Save</button>' } });
            const matches = window.Element.prototype.matches;
            override(window.Element.prototype, 'matches', function (selector) {
                return selector === ':focus-visible' ? false : matches.call(this, selector);
            });
            cardOf(list, 1).querySelector('button').focus();
            page.y = 15 * 500;

            await open(list);

            expect(kept(list)).toContain(1);
        });

        it('stays drawn while a call of the list\'s voting for its post is on its way, a part of it drawn anew too', async () => {
            const voting = stubVoting();
            const { list, page } = feed(30);
            await open(list);
            // The panel voted on Post 1: its card asks for its arrows as they are now (rgCardVoting's redrawArrows),
            // which sets none of the card's own flags.
            const call = voting.call('arrows', 1);

            await scrollTo(page, 15 * 500);
            expect(drawn(list)).toContain(1);

            call.finish();
            await vi.advanceTimersByTimeAsync(1_100);

            expect(kept(list)).toContain(1);
        });

        it('is held by the list\'s voting only for the post it was called for, and by no other component', async () => {
            const voting = stubVoting();
            const { list, page } = feed(30);
            await open(list);
            voting.call('arrows', 2);
            voting.call('toggle', 1, 'posts.save-post-button');

            await scrollTo(page, 15 * 500);

            expect(drawn(list)).toContain(2);
            expect(kept(list)).toContain(1);
        });

        it('stops counting the list\'s voting once stopped', async () => {
            const voting = stubVoting();
            const { list } = feed(30);
            const keeper = await open(list);

            keeper.stop();

            expect(voting.interceptors).toEqual([]);
        });

        it('is kept out like any other once its dialog is closed', async () => {
            const { list, page } = feed(30, { inner: { 1: '<div role="dialog" style="display: none;"></div>' } });
            page.y = 15 * 500;

            await open(list);

            expect(kept(list)).toContain(1);
        });

        it('is kept out a moment after the visitor is done with it, though nothing else changed', async () => {
            const { list, page } = feed(30, { inner: { 1: '<button data-loading="true">Save</button>' } });
            page.y = 15 * 500;
            await open(list);
            expect(drawn(list)).toContain(1);

            // Its Save answered while the visitor reads on, the screen still.
            cardOf(list, 1).querySelector('button').removeAttribute('data-loading');
            await vi.advanceTimersByTimeAsync(500);
            expect(drawn(list)).toContain(1);

            await vi.advanceTimersByTimeAsync(600);

            expect(kept(list)).toContain(1);
        });

        it('is looked at again only while one is held', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);

            expect(vi.getTimerCount()).toBe(0);
        });

        it('is shown open in the panel or not as the page says when it comes back', async () => {
            const { list, page } = feed(30);
            let selection;
            page.y = 15 * 500;
            await open(list, { selection: () => selection });

            selection = 1;
            await scrollTo(page, 0);

            expect(states.get(1).selected).toBe(true);
            expect(states.get(0).selected).toBe(false);
        });

        it('comes back as it was drawn while the page has not said which post is open', async () => {
            const { list, page } = feed(30, { started: () => ({ ...idle(), selected: 'as drawn' }) });
            page.y = 15 * 500;
            await open(list);

            await scrollTo(page, 0);

            expect(states.get(1).selected).toBe('as drawn');
        });
    });

    describe('resting cards', () => {
        // Six cards drawn on each side of the screen: Posts 15 and 16 on it, 7 to 24 drawn; those on it and two on
        // each side of it never rest.
        const RESTING = [...range(7, 12), ...range(19, 24)];

        it('lets the drawn cards off the screen rest, at the height of their content, and never those by it', async () => {
            const { list, page } = feed(30);
            cardOf(list, 10).style.padding = '16px 0';
            cardOf(list, 10).style.border = '1px solid';
            page.y = 15 * 500;

            await open(list, { near: 6 });

            expect(resting(list)).toEqual(RESTING);
            expect(cardOf(list, 10).style.contentVisibility).toBe('auto');
            expect(cardOf(list, 10).style.containIntrinsicSize).toBe('auto 466px');
            expect(cardOf(list, 11).style.containIntrinsicSize).toBe('auto 500px');
            expect(cardOf(list, 15).hasAttribute('style')).toBe(false);
        });

        it('wakes a card as it comes by the screen, and leaves no style of its rest on it', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list, { near: 6 });

            await scrollTo(page, 17 * 500);

            expect(resting(list)).not.toContain(19);
            expect(cardOf(list, 19).hasAttribute('style')).toBe(false);
            expect(resting(list)).toContain(13);
        });

        it('wakes the cards that come on the screen below a tall one, though the first card on it stays the same', async () => {
            // One card taller than the screen, and short ones under it: scrolled down by most of the tall one, the
            // screen shows the short ones too.
            const { list, page } = feed(12, { heights: { 0: 2000, ...Object.fromEntries(range(1, 11).map((id) => [id, 200])) } });
            await open(list, { near: 6 });
            expect(resting(list)).toContain(3);

            await scrollTo(page, 1800);

            expect(resting(list)).not.toContain(3);
        });

        // The cards of the screen as it is laid out now.
        const onScreen = (list) => ids(list, (item) => {
            const { top, bottom } = item.getBoundingClientRect();

            return bottom > 0 && top < SCREEN;
        });

        it('wakes the cards the feed brought, which rested below the screen, at its first look once the screen is on them', async () => {
            // The feed's end on the screen, Posts 8 and 9, and its next posts come.
            const { list, page } = feed(10);
            page.y = 8 * 500;
            const keeper = await open(list, { near: 6 });
            list.insertAdjacentHTML('beforeend', range(10, 21).map((id) => card(id)).join(''));
            keeper.changed();
            await tick();
            expect(resting(list)).toEqual(expect.arrayContaining([12, 13]));

            // On to them, as the visitor scrolls on, and to the new end.
            for (const y of [12 * 500, 20 * 500]) {
                page.y = y;
                window.dispatchEvent(new Event('scroll'));
                await tick();

                expect(onScreen(list).filter((id) => resting(list).includes(id))).toEqual([]);
            }
        });

        it('wakes them though the screen came to them while it waited to look again', async () => {
            const { list, page } = feed(10);
            page.y = 8 * 500;
            const keeper = await open(list, { near: 6 });
            list.insertAdjacentHTML('beforeend', range(10, 21).map((id) => card(id)).join(''));
            keeper.changed();
            // The look that lets them rest, the window waiting for the next frame after it.
            await vi.advanceTimersToNextTimerAsync();
            expect(keeper.describe().running).toBe(true);
            expect(resting(list)).toEqual(expect.arrayContaining([12, 13]));

            page.y = 12 * 500;
            window.dispatchEvent(new Event('scroll'));
            await tick();

            expect(onScreen(list)).toEqual([12, 13]);
            expect(resting(list)).not.toContain(12);
            expect(resting(list)).not.toContain(13);
        });

        it('wakes a card off the screen the visitor is busy with', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            const keeper = await open(list, { near: 6 });

            states.get(20).postMenuOpen = true;
            keeper.changed();
            await tick();

            expect(resting(list)).not.toContain(20);
        });

        it('keeps a card\'s copy resting at the height of its content, so it comes back undrawn far from the screen', async () => {
            const { list, page } = feed(30);
            cardOf(list, 3).style.padding = '16px 0';
            cardOf(list, 3).style.border = '1px solid';
            page.y = 15 * 500;
            await open(list, { near: 6 });

            expect(copyOf(list, 3).hasAttribute('data-feed-resting')).toBe(true);
            expect(copyOf(list, 3).style.contentVisibility).toBe('auto');
            expect(copyOf(list, 3).style.containIntrinsicSize).toBe('auto 466px');

            // Far up the window again, Post 3 comes back as it rested; Post 6, next to the screen, drawn in full.
            await scrollTo(page, 8 * 500);

            expect(drawn(list)).toEqual(expect.arrayContaining([3, 6]));
            expect(resting(list)).toContain(3);
            expect(cardOf(list, 3).style.containIntrinsicSize).toBe('auto 466px');
            expect(cardOf(list, 6).hasAttribute('style')).toBe(false);
        });

        it('wakes the copies too at a new width, so that they come back drawn in full', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list, { near: 6 });
            resizing.resize(list);

            page.width = 400;
            resizing.resize(list);
            await vi.advanceTimersToNextFrame();

            expect(copyOf(list, 1).hasAttribute('data-feed-resting')).toBe(false);
            expect(copyOf(list, 1).hasAttribute('style')).toBe(false);
        });

        it('draws every resting card once at a new width of the feed, and lets it rest again at its height there', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list, { near: 6 });
            // The browser's first word, as the list is first laid out.
            resizing.resize(list);
            expect(resting(list)).toEqual(RESTING);

            // The feed beside a post opened in the split view: narrower, its cards taller.
            page.width = 400;
            [...list.querySelectorAll('[data-testid="post-card"]')].forEach((item) => (item.dataset.height = '640'));
            resizing.resize(list);

            // Nothing changed within the observer's call, which would have the browser tell it again in the same
            // frame: the cards are woken in the next one.
            expect(resting(list)).toEqual(RESTING);
            expect(cardOf(list, 20).style.containIntrinsicSize).toBe('auto 500px');

            await vi.advanceTimersToNextFrame();

            expect(resting(list)).toEqual([]);
            expect(cardOf(list, 20).style.contentVisibility).toBe('');

            await tick();

            expect(resting(list)).toContain(20);
            expect(cardOf(list, 20).style.containIntrinsicSize).toBe('auto 640px');
        });

        it('wakes nothing once stopped before the next frame', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            const keeper = await open(list, { near: 6 });
            resizing.resize(list);

            page.width = 400;
            resizing.resize(list);
            keeper.stop();
            await vi.advanceTimersByTimeAsync(50);

            expect(resting(list)).toEqual(RESTING);
        });

        it('lets the cards rest on while the feed only grows longer', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list, { near: 6 });
            resizing.resize(list);

            // Taller, as with every card the feed brings, but as wide: the cards rest on at the heights they have.
            [...list.querySelectorAll('[data-testid="post-card"]')].forEach((item) => (item.dataset.height = '640'));
            list.insertAdjacentHTML('beforeend', card(30));
            resizing.resize(list);
            await vi.advanceTimersByTimeAsync(50);

            expect(resting(list)).toEqual(RESTING);
            expect(cardOf(list, 20).style.containIntrinsicSize).toBe('auto 500px');
        });

        it('writes each resting card\'s height anew before wire:navigate keeps the page for Back', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list, { near: 6 });
            cardOf(list, 20).dataset.height = '720';

            document.dispatchEvent(new CustomEvent('alpine:navigating'));

            expect(cardOf(list, 20).style.containIntrinsicSize).toBe('auto 720px');
        });
    });

    describe('a card put back', () => {
        const startedIds = () => initTree.mock.calls.map(([item]) => Number(item.dataset.postId)).sort((a, b) => a - b);

        // Far down the feed, then back up to Posts 2 and 3 on the screen: Posts 0 to 5 (to 7 with `near` 4) come back.
        async function backUp({ near = 2, selection, inner } = {}) {
            const { list, root, page } = feed(30, { inner });
            page.y = 15 * 500;
            const keeper = await open(list, { near, selection });

            page.y = 2 * 500;
            window.dispatchEvent(new Event('scroll'));
            await vi.advanceTimersByTimeAsync(50);

            return { list, root, page, keeper };
        }

        it('comes back unstarted, and is started on the screen once the screen has been still a moment', async () => {
            const { list, keeper } = await backUp();

            // Drawn as their copies were, out of Alpine's sight: nothing of theirs is started yet.
            expect(drawn(list)).toEqual(expect.arrayContaining(range(0, 5)));
            expect(initTree).not.toHaveBeenCalled();
            expect(keeper.describe()).toMatchObject({ starting: true, unstarted: range(0, 5) });

            await vi.advanceTimersByTimeAsync(100);

            expect(startedIds()).toEqual([2, 3]);
            expect(keeper.describe()).toMatchObject({ starting: false, unstarted: [0, 1, 4, 5] });
        });

        it('is never started off the screen', async () => {
            const { keeper } = await backUp({ near: 4 });

            await vi.advanceTimersByTimeAsync(500);

            expect(startedIds()).toEqual([2, 3]);
            expect(keeper.describe().unstarted).toEqual([0, 1, 4, 5, 6, 7]);
        });

        it('is started once it comes on the screen and the screen is still', async () => {
            const { page } = await backUp();
            await vi.advanceTimersByTimeAsync(500);

            await scrollTo(page, 3 * 500);

            expect(startedIds()).toEqual([2, 3, 4]);
        });

        it('is not started while the visitor goes on scrolling', async () => {
            const { page } = await backUp();

            for (let step = 0; step < 10; step++) {
                page.y += step % 2 === 0 ? 10 : -10;
                window.dispatchEvent(new Event('scroll'));
                await vi.advanceTimersByTimeAsync(60);
            }

            expect(initTree).not.toHaveBeenCalled();

            await vi.advanceTimersByTimeAsync(200);

            expect(startedIds()).toEqual([2, 3]);
        });

        it.each(['pointerdown', 'focusin', 'keydown', 'click'])('is started at once by a %s in it, before the event reaches what is in it', async (type) => {
            const { list } = await backUp({ inner: { 4: '<span><button>Up</button></span>' } });
            const heard = vi.fn();
            initTree.mockImplementation((item) => {
                startCard(item);
                item.querySelector('button')?.addEventListener(type, heard);
            });

            cardOf(list, 4).querySelector('button').dispatchEvent(new Event(type, { bubbles: true }));

            expect(startedIds()).toEqual([4]);
            expect(heard).toHaveBeenCalledTimes(1);
        });

        it('is started once, however often the visitor presses in it', async () => {
            const { list } = await backUp({ inner: { 4: '<button>Up</button>' } });
            const button = cardOf(list, 4).querySelector('button');

            ['pointerdown', 'click', 'pointerdown'].forEach((type) => button.dispatchEvent(new Event(type, { bubbles: true })));
            list.dispatchEvent(new Event('click', { bubbles: true }));
            await vi.advanceTimersByTimeAsync(500);

            expect(initTree.mock.calls.filter(([item]) => item.dataset.postId === '4')).toHaveLength(1);
        });

        it('is shown open in the panel or not when it is started', async () => {
            let selection;
            const { list } = await backUp({ selection: () => selection });

            selection = 3;
            await vi.advanceTimersByTimeAsync(200);

            expect(states.get(3).selected).toBe(true);
            expect(states.get(2).selected).toBe(false);
            expect(cardOf(list, 3)).not.toBeNull();
        });

        it('stays drawn unstarted far from the screen while its post is open in the panel, as a started card does', async () => {
            let selection;
            const { list, page } = await backUp({ near: 4, selection: () => selection });

            selection = 7;
            await scrollTo(page, 20 * 500);

            expect(drawn(list)).toContain(7);
            expect(kept(list)).toContain(6);
        });

        it('is started before a redraw of the feed changes it, where the redraw keeps it', async () => {
            const hooks = {};
            window.Livewire = { hook: (name, callback) => {
                hooks[name] = callback;

                return () => delete hooks[name];
            } };
            const { list, root, keeper } = await backUp();
            const redrawn = document.createElement('div');
            redrawn.innerHTML = '<div data-posts><div wire:key="2"></div><div wire:key="kept-7"></div><div wire:key="31"></div></div>';

            // Another component's redraw changes nothing of the feed's.
            hooks.morph({ el: document.createElement('div'), toEl: redrawn });
            expect(initTree).not.toHaveBeenCalled();

            hooks.morph({ el: root, toEl: redrawn });

            expect(startedIds()).toEqual([2]);
            expect(cardOf(list, 2)).not.toBeNull();

            keeper.stop();
            expect(hooks.morph).toBeUndefined();
        });

        it('is no longer started by a press once the window is stopped', async () => {
            const { list, keeper } = await backUp({ inner: { 4: '<button>Up</button>' } });

            keeper.stop();
            cardOf(list, 4).querySelector('button').dispatchEvent(new Event('pointerdown', { bubbles: true }));
            await vi.advanceTimersByTimeAsync(500);

            expect(initTree).not.toHaveBeenCalled();
        });

        it('is kept out again as it came, never started', async () => {
            const { list, page } = await backUp();

            await scrollTo(page, 20 * 500);

            // Those it comes to there are started; the ones left behind went as they came.
            expect(kept(list)).toEqual(expect.arrayContaining(range(0, 5)));
            expect(startedIds().filter((id) => id <= 5)).toEqual([]);
            expect(copyOf(list, 2).hasAttribute('data-feed-resting')).toBe(true);
        });
    });

    describe('what the visitor looks at', () => {
        it('stays where it is when a card above it comes back taller than its box was', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);
            resizing.resize(list);
            const top = cardOf(list, 15).getBoundingClientRect().top;
            // A screen turned since the card left: its copy comes back drawn in full, 100 px taller than its box.
            page.width = 400;
            resizing.resize(list);
            await tick();
            box(list, 11).style.height = '400px';

            await scrollTo(page, page.y - 100 - 2 * 500);
            await scrollTo(page, page.y + 2 * 500);

            expect(window.scrollBy).toHaveBeenCalledWith(0, 100);
            expect(cardOf(list, 15).getBoundingClientRect().top).toBe(top);
        });

        it('stays where it is when a card above it, put back resting, is drawn in full by the screen at another height', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);
            resizing.resize(list);
            // The page laid out anew at the same width — a taller or shorter screen: the window wakes no copy for it,
            // and Post 11's copy, drawn now, would be 100 px taller than it rests and its box is.
            resizing.resize(list);
            await tick();
            expect(copyOf(list, 11).hasAttribute('data-feed-resting')).toBe(true);
            copyOf(list, 11).dataset.height = '600';

            // Up so that Post 11 comes back next to the screen, two cards above Post 13, the first on it: woken at
            // once, it pushes Post 13 down by 100 px, which the window takes back.
            page.y = 13 * 500;
            window.dispatchEvent(new Event('scroll'));
            await tick();

            expect(resting(list)).not.toContain(11);
            expect(window.scrollBy).toHaveBeenCalledWith(0, 100);
            expect(cardOf(list, 13).getBoundingClientRect().top).toBe(0);
        });

        it('reads nothing of the page after its changes when the cards above it come back resting at the heights of their boxes', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list, { near: 6 });
            const measure = window.Element.prototype.getBoundingClientRect;
            let changing = false;
            let readsAfter = 0;
            override(window.Element.prototype, 'getBoundingClientRect', function () {
                readsAfter += changing ? 1 : 0;

                return measure.call(this);
            });
            const replaceWith = window.Element.prototype.replaceWith;
            override(window.Element.prototype, 'replaceWith', function (...nodes) {
                changing = true;

                return replaceWith.apply(this, nodes);
            });

            // Up by four cards: Posts 5 and 6 come back, resting, far above Post 11, the first on the screen.
            page.y -= 4 * 500;
            window.dispatchEvent(new Event('scroll'));
            await vi.advanceTimersToNextTimerAsync();

            expect(drawn(list)).toEqual(expect.arrayContaining([5, 6]));
            expect(resting(list)).toEqual(expect.arrayContaining([5, 6]));
            expect(readsAfter).toBe(0);
            expect(window.scrollBy).not.toHaveBeenCalled();
        });

        it('reads nothing of the page after its changes where no card came back above it', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);
            // What is read of the page once a card has come back, until the next look.
            const measure = window.Element.prototype.getBoundingClientRect;
            let changing = false;
            let readsAfter = 0;
            override(window.Element.prototype, 'getBoundingClientRect', function () {
                readsAfter += changing ? 1 : 0;

                return measure.call(this);
            });
            const replaceWith = window.Element.prototype.replaceWith;
            override(window.Element.prototype, 'replaceWith', function (...nodes) {
                changing = true;

                return replaceWith.apply(this, nodes);
            });

            // Down by two cards: Post 20 comes back below the screen.
            page.y += 2 * 500;
            window.dispatchEvent(new Event('scroll'));
            await vi.advanceTimersToNextTimerAsync();

            expect(drawn(list)).toContain(20);
            expect(readsAfter).toBe(0);
        });

        it('is not moved where nothing above it changed height', async () => {
            const { list, page } = feed(30);
            page.y = 15 * 500;
            await open(list);

            await scrollTo(page, 8 * 500);

            expect(window.scrollBy).not.toHaveBeenCalled();
        });
    });

    it('says where it stands, for a test that fails to say why', async () => {
        const { list, page } = feed(30, { inner: { 1: '<button data-loading="true">Save</button>' } });
        page.y = 15 * 500;
        const keeper = await open(list);

        expect(keeper.describe()).toEqual({
            near: 2,
            onScreen: [15, 16],
            running: false,
            waiting: false,
            held: true,
            starting: false,
            unstarted: [],
            stopped: false,
            timers: { task: false, settle: true, frame: false },
        });

        // Freed and kept out at the next look: nothing waits any more.
        cardOf(list, 1).querySelector('button').removeAttribute('data-loading');
        await vi.advanceTimersByTimeAsync(1_100);

        expect(keeper.describe()).toMatchObject({ held: false, timers: { task: false, settle: false, frame: false } });

        // Stopped while it waits to look again: it waits for nothing.
        cardOf(list, 15).insertAdjacentHTML('beforeend', '<button data-loading="true">Save</button>');
        await scrollTo(page, 2 * 500);
        expect(keeper.describe().timers.settle).toBe(true);

        keeper.stop();

        expect(keeper.describe()).toMatchObject({ stopped: true, timers: { task: false, settle: false, frame: false } });
    });

    it('is told of cards that came and went', async () => {
        const { list, page } = feed(10);
        page.y = 5 * 500;
        const keeper = await open(list);
        expect(kept(list)).toEqual([0, 1]);

        list.insertAdjacentHTML('afterbegin', card(99));
        keeper.changed();
        await tick();

        expect(kept(list)).toEqual([99, 0, 1, 9]);
    });
});
