// The endless feed's window (docs/architecture/performance.md, "The endless feed"). However far the visitor scrolls,
// only the cards near the screen are on the page as they were drawn: a few dozen on each side of it. A card farther
// away gives its place to an empty box of its own height, which keeps a copy of the card in a <template>, where the
// browser neither styles, lays out nor paints it and no script listens on it. Nothing on the screen moves, and the
// page has as much to draw, and as many components to tell of a click, at its thousandth post as at its hundredth.
// The cards drawn but off the screen rest too: the browser skips drawing them until they near it.
//
// The copy is what the card showed when it left: its votes and answers as drawn after the visitor's own, and its Save
// button as it stood. Livewire writes a component's state onto its element only before wire:navigate keeps a page for
// Back, so it is asked to do that for the card's components first. Kept in the page, the copies go with it into that
// keeping too: Back finds every card, and the feed puts back those near where the visitor was.
//
// As the visitor comes back near, the card is put back from its copy as it left: resting, at the height it had, so
// the browser lays it out only as it nears the screen. It is started — its Alpine state, its Livewire components, as
// a card the feed brings is — only once the visitor comes to it: on the screen once the screen has been still for a
// moment, or at once when the visitor presses in it, clicks it or moves the focus into it. A fling passes hundreds of
// cards, each on the screen for a frame or two: started as each came near, they took those frames. Until it is
// started a card shows what it showed when it left, which is what it shows started.
//
// A card the visitor is busy with stays: one the keyboard has the focus in, has a vote or a request from it on its
// way, has its menu or a dialog open, or whose post is open in the panel.
//
// Each look at the page reads it as the browser laid it out for the last frame, and changes it after: the next look
// waits for the next frame. Reading it sooner would have the browser lay the page out again for that look, and a
// page of hundreds of boxes costs a phone milliseconds to lay out however little changed.

// The cards drawn on each side of the screen: dozens of phone screens, so that even a fling does not reach an empty
// box before its card is back.
export const NEAR = 40;

// How far past those a card goes before it is kept out, as a share of them, so that scrolling back and forth by a few
// cards moves none.
const SLACK = 0.25;

// Of a frame on a slow phone: what is left waits for the next frame, so neither scrolling nor a tap waits long.
const BUDGET_MS = 8;

// Cards far from the screen are kept out once the visitor has stopped scrolling for this long: while they move, the
// time goes to the cards they come to. Only a feed grown well past its window meanwhile keeps some out at once.
const SETTLE_MS = 250;
const OVER = 24;

// A card far from the screen held drawn because the visitor was busy with it — a Save on its way, the focus in it —
// is looked at again this much later: what freed it tells the window nothing.
const HELD_MS = 1000;

// The cards next to the screen on each side, as well as those on it, that never rest: what the visitor sees, opens or
// measures there is laid out as the page draws it.
const AWAKE = 2;

// How long the screen stays still before the cards put back on it are started: longer than a frame of a scroll on a
// slow phone, shorter than a finger takes to come down on a card after a fling. A press comes sooner starts its card.
// Only those on it: each started takes a slow phone's frame, and the visitor reads on for a while.
const STILL_MS = 120;

// What the visitor does in a card that starts it, if it is not yet: each comes before the click, key or focus the
// card's own listeners answer, which are in place by then. A click with nothing before it — a screen reader's, a
// script's — starts its card on its way down, before it reaches them.
const REACHED = ['pointerdown', 'focusin', 'keydown', 'click'];

const KEPT = 'data-feed-kept';
const RESTING = 'data-feed-resting';

// A task of its own after the next frame: the browser has laid the page out and drawn it, and answered the visitor.
const nextFrame = () => new Promise((resolve) => {
    requestAnimationFrame(() => setTimeout(resolve, 0));
});

const isKept = (element) => element.hasAttribute(KEPT);

/** The post of a card, or of the box keeping it. */
const postOf = (element) => Number(element.getAttribute('data-post-id') ?? element.getAttribute(KEPT));

/** A card's own markup: the card itself, or the copy a box keeps of it. */
export const markupOf = (element) => (isKept(element) ? element.querySelector(':scope > template')?.content ?? null : element);

// The height a resting card is given: that of its content, without its padding and border, which the browser adds to
// it (contain-intrinsic-size).
function contentHeight(card, height) {
    const style = getComputedStyle(card);

    return height - ['paddingTop', 'paddingBottom', 'borderTopWidth', 'borderBottomWidth'].reduce((sum, side) => sum + (parseFloat(style[side]) || 0), 0);
}

// A dialog drawn inside a card (x-ui.modal: a post's delete confirmation, a moderator's hide one), open: x-show leaves
// a closed one hidden by its style.
const dialogOpen = (card) => [...card.querySelectorAll('[role="dialog"]')].some((dialog) => dialog.style.display !== 'none');

// The focus a visitor moved there by keyboard (:focus-visible): a press with a finger or a mouse leaves the focus on
// the button pressed too, and would hold its card drawn however far the visitor scrolls on.
const focusIn = (card) => card.contains(document.activeElement) && document.activeElement.matches(':focus-visible');

// The list's one voting (livewire:voting.card-voting), which casts a card's votes and answers and draws parts of it
// anew: its calls are made for the card from outside it, the first argument the post.
const VOTING = 'voting.card-voting';

/**
 * Keeps the cards of `list` (the feed's posts, one under another) near the screen, and boxes for the rest.
 *
 * @param {HTMLElement} list
 * @param {{ near: () => number, selection: () => (number|null|undefined) }} options how many cards to draw on each
 *     side of the screen, and the post open in the panel (undefined while the page has not said)
 */
export function feedWindow(list, { near, selection }) {
    const items = list.children;

    // The cards put back from their copies and not started yet.
    const unstarted = new WeakSet();

    // The calls of the list's voting on their way, by post: a vote, an answer, and a part of the card drawn anew for a
    // vote elsewhere (rgCardVoting's redraws), for which the card holds no flag of its own. Its card stays drawn
    // meanwhile, so the answer has the card to go into.
    const voting = new Map();
    const unwatchVoting = window.Livewire?.interceptAction?.(({ action, onFinish }) => {
        if (action.component?.name !== VOTING) {
            return;
        }

        const post = Number(action.params?.[0]);

        voting.set(post, (voting.get(post) ?? 0) + 1);
        onFinish(() => {
            const left = voting.get(post) - 1;

            left > 0 ? voting.set(post, left) : voting.delete(post);
        });
    });
    let running = false;
    let stopped = false;
    let changed = true;
    let lastFirst = -1;
    let lastLast = -1;
    // Not scrolled yet: the first cards to keep out need not wait.
    let scrolledAt = -Infinity;
    // Cards to keep out once the visitor stops scrolling, cards held drawn while the visitor is busy with them, and
    // cards on the screen to start once it is still.
    let waiting = false;
    let held = false;
    let starting = false;

    // The cheap questions first: this is asked of every card drawn, at every look.
    const busy = (card) => {
        const post = postOf(card);

        if (voting.has(post) || focusIn(card)) {
            return true;
        }

        // Not started, it holds nothing of its own: only the panel may show its post.
        if (unstarted.has(card)) {
            return selection() === post;
        }

        const state = window.Alpine.$data(card);

        return Boolean(state.votePending || state.postMenuOpen || state.deleteOpen || state.selected
            || Object.values(state.answerPending ?? {}).some(Boolean))
            || card.querySelector('[data-loading]') !== null || dialogOpen(card);
    };

    // The first item not wholly above the screen, by halves: the items are one under another.
    const firstOnScreen = () => {
        let low = 0;
        let high = items.length;

        while (low < high) {
            const middle = (low + high) >> 1;

            if (items[middle].getBoundingClientRect().bottom > 0) {
                high = middle;
            } else {
                low = middle + 1;
            }
        }

        return Math.min(low, items.length - 1);
    };

    // What to put back, nearest the screen first, what to start, and what to keep out, farthest first, with the
    // heights of those — all read before anything changes, so the page is not laid out anew for any of it.
    const plan = () => {
        // A feed not on the page as it is drawn (a layout that hides it) has no screen to measure against.
        if (items.length === 0 || list.getClientRects().length === 0) {
            // Nor anything to wait for: a wait left standing here would be over already, so it would be asked about at
            // once, over and over, for as long as the feed is hidden. Shown again, or given cards, it is looked at anew.
            waiting = held = starting = false;

            return null;
        }

        const first = firstOnScreen();
        let last = first;

        while (last + 1 < items.length && items[last + 1].getBoundingClientRect().top < window.innerHeight) {
            last++;
        }

        // The same cards on the screen, from the first to the last: a card under a tall one comes onto it while the
        // first stays.
        if (first === lastFirst && last === lastLast && ! changed) {
            return null;
        }

        lastFirst = first;
        lastLast = last;
        changed = false;

        const from = first - near();
        const to = last + near();
        const slack = Math.max(1, Math.round(near() * SLACK));
        const still = performance.now() - scrolledAt;
        const back = [];
        const start = [];
        let out = [];
        let drawn = 0;

        // What the visitor looks at: the first card on the screen that stays as it is.
        let anchorAt = first;

        while (anchorAt < last && isKept(items[anchorAt])) {
            anchorAt++;
        }

        const anchor = isKept(items[anchorAt]) ? null : items[anchorAt];

        for (let index = 0; index < items.length; index++) {
            const item = items[index];
            // Up to the last card on the screen, those on it at 0 or under.
            const distance = index < first ? first - index : index - last;

            if (isKept(item)) {
                if (index >= from && index <= to) {
                    back.push({ item, distance, above: anchor !== null && index < anchorAt });
                }

                continue;
            }

            drawn++;

            if (index < from - slack || index > to + slack) {
                out.push({ item, distance });
            } else if (distance <= 0 && unstarted.has(item)) {
                start.push({ item, distance });
            }
        }

        waiting = out.length > 0 && still < SETTLE_MS && drawn <= 2 * (near() + slack) + OVER;
        const due = waiting ? [] : out;
        out = due.filter(({ item }) => ! busy(item));
        held = out.length < due.length;
        starting = start.length > 0 && still < STILL_MS;
        const starts = starting ? [] : start;
        out.forEach((step) => {
            step.height = step.item.getBoundingClientRect().height;
            step.content = contentHeight(step.item, step.height);
        });
        const anchorTop = anchor?.getBoundingClientRect().top ?? 0;

        // The last of the reads, and the first change.
        rest(first, last);

        if (back.length === 0 && starts.length === 0 && out.length === 0) {
            return null;
        }

        back.sort((a, b) => a.distance - b.distance);
        starts.sort((a, b) => a.distance - b.distance);
        out.sort((a, b) => b.distance - a.distance);

        const steps = [
            ...back.map((step) => ({ ...step, run: bringBack })),
            ...starts.map((step) => ({ ...step, run: begin })),
            ...out.map((step) => ({ ...step, run: keep })),
        ];

        return { steps, anchor, anchorTop };
    };

    // A drawn card off the screen rests (content-visibility: auto): the browser neither styles, lays out nor paints it,
    // and draws it as it nears the screen, by itself. It rests at the height it has, so nothing moves, and stays found
    // in the page, read out and reached by Tab. Never one on the screen or next to it, nor one the visitor is busy
    // with: resting, a card holds what is drawn inside it within its bounds — its delete dialog would cover the card
    // alone — and is sized by its style rather than by what it holds until the browser has drawn it.
    const rest = (first, last) => {
        const changes = [];

        for (let index = 0; index < items.length; index++) {
            const item = items[index];

            if (isKept(item)) {
                continue;
            }

            const awake = (index >= first - AWAKE && index <= last + AWAKE) || busy(item);
            const resting = item.hasAttribute(RESTING);

            if (! awake && ! resting) {
                changes.push({ item, height: contentHeight(item, item.getBoundingClientRect().height) });
            } else if (awake && resting) {
                changes.push({ item, height: null });
            }
        }

        // The heights are read above, all before the first change.
        changes.forEach(({ item, height }) => (height === null ? wake(item) : sleep(item, height)));
    };

    const sleep = (card, height) => {
        card.setAttribute(RESTING, '');
        card.style.containIntrinsicSize = `auto ${height}px`;
        card.style.contentVisibility = 'auto';
    };

    const wake = (card) => {
        card.removeAttribute(RESTING);
        card.style.removeProperty('content-visibility');
        card.style.removeProperty('contain-intrinsic-size');

        if (card.getAttribute('style') === '') {
            card.removeAttribute('style');
        }
    };

    // Back finds the page as wire:navigate keeps it, where a resting card is as tall as its style says until it is
    // drawn: the height each has now, which a card drawn since it began to rest may have changed.
    const remember = () => {
        const cards = [...items].filter((item) => item.hasAttribute(RESTING));
        const heights = cards.map((card) => contentHeight(card, card.getBoundingClientRect().height));

        cards.forEach((card, index) => {
            card.style.containIntrinsicSize = `auto ${heights[index]}px`;
        });
    };

    const keep = ({ item: card, height, content }) => {
        // As wire:navigate has Livewire do before it keeps a page for Back (inscribeSnapshotAndEffectsOnElement):
        // without it a Save button would come back as the page first drew it.
        card.querySelectorAll('[wire\\:id]').forEach((element) => element.__livewire?.inscribeSnapshotAndEffectsOnElement?.());

        const box = document.createElement('div');
        const copy = document.createElement('template');

        box.setAttribute(KEPT, card.dataset.postId);
        // A key of its own, so the feed drawn again (a post just uploaded) takes the box out, and draws no card into it.
        box.setAttribute('wire:key', `kept-${card.dataset.postId}`);
        box.style.height = `${height}px`;
        const clone = card.cloneNode(true);

        // Put back far from the screen, it rests there at the height it had here, and is drawn as it nears the screen.
        sleep(clone, content);
        copy.content.append(clone);
        box.append(copy);
        card.replaceWith(box);
    };

    // Put back where its box was, unstarted: Alpine is kept from seeing it come, which would start it. Whether it may
    // come back at another height than its box's: drawn in full, rather than resting at the height it left at.
    // Resting, it holds its box's height until the browser draws it near the screen.
    const bringBack = ({ item: box, distance }) => {
        const card = markupOf(box)?.firstElementChild;

        if (! card) {
            box.remove();

            return false;
        }

        // By the screen it is drawn in full at once: at the height it has now, which the page laid out anew at the
        // same width — a taller or shorter screen — may have made another than the one it rests at.
        const drawnInFull = distance <= AWAKE || ! card.hasAttribute(RESTING);

        if (distance <= AWAKE) {
            wake(card);
        }

        unstarted.add(card);
        window.Alpine.mutateDom(() => box.replaceWith(card));

        return drawnInFull;
    };

    // Alpine and Livewire start the card as they start one the feed brings, from its copy. The panel may have opened
    // another post, or closed, since the card left: it shows that, as the cards that stayed do (their post-selected
    // and clear-selected-post).
    const begin = ({ item: card }) => {
        if (! unstarted.has(card)) {
            return false;
        }

        unstarted.delete(card);
        window.Alpine.initTree(card);

        const selected = selection();
        const state = window.Alpine.$data(card);

        if (selected !== undefined && 'selected' in state) {
            state.selected = selected === postOf(card);
        }

        return false;
    };

    // The page is laid out anew for what changed above the screen: where the browser does not hold what the visitor
    // looks at in place (scroll anchoring), it is held here — a card that comes back taller than its box was, on a
    // screen turned since, would otherwise push it down. Only then: reading where it is now has the page laid out.
    const steady = (anchor, top) => {
        if (! anchor?.isConnected) {
            return;
        }

        const moved = anchor.getBoundingClientRect().top - top;

        if (Math.abs(moved) >= 1) {
            window.scrollBy(0, moved);
        }
    };

    const run = async () => {
        if (running || stopped) {
            return;
        }

        running = true;

        try {
            let work;

            while (! stopped && (work = plan()) !== null) {
                const started = performance.now();
                let moved = false;

                for (const step of work.steps) {
                    if (stopped || ! step.item.isConnected) {
                        break;
                    }

                    if (step.run(step) && step.above) {
                        moved = true;
                    }

                    if (performance.now() - started > BUDGET_MS) {
                        break;
                    }
                }

                if (moved) {
                    steady(work.anchor, work.anchorTop);
                }

                // The next plan reads the page as the browser lays it out for the next frame.
                changed = true;
                await nextFrame();
            }
        } finally {
            running = false;
        }

        if (stopped) {
            return;
        }

        // Asked again at the first moment one of them is due.
        const still = performance.now() - scrolledAt;
        const due = [waiting && SETTLE_MS - still, starting && STILL_MS - still, held && HELD_MS].filter((delay) => delay !== false);

        if (due.length > 0) {
            later(Math.max(0, Math.min(...due)));
        }
    };

    let timer = null;
    let settle = null;

    const schedule = () => {
        if (timer === null && ! stopped) {
            timer = setTimeout(() => {
                timer = null;
                run();
            }, 0);
        }
    };

    const listChanged = () => {
        changed = true;
        schedule();
    };

    // Asked again once the visitor has stopped scrolling, or once a card held drawn may be free.
    const later = (delay) => {
        clearTimeout(settle);
        settle = setTimeout(() => {
            settle = null;
            listChanged();
        }, delay);
    };

    const scrolled = () => {
        scrolledAt = performance.now();
        schedule();
    };

    // The card of the list an event is in, started before the event reaches anything in it.
    const reached = (event) => {
        let item = event.target;

        while (item && item.parentNode !== list) {
            item = item.parentNode;
        }

        if (item) {
            begin({ item });
        }
    };

    // The feed drawn again (a post just uploaded) keeps the cards it draws anew by their keys, and changes them where
    // the server drew them otherwise: those not started are started first, so Alpine finds every card it changes as
    // it left it. The others leave the page.
    const unhookMorph = window.Livewire?.hook?.('morph', ({ el, toEl }) => {
        if (! el.contains(list)) {
            return;
        }

        const keys = new Set([...toEl.querySelectorAll('[wire\\:key]')].map((element) => element.getAttribute('wire:key')));

        [...items].filter((item) => unstarted.has(item) && keys.has(item.getAttribute('wire:key'))).forEach((item) => begin({ item }));
    });

    // The list laid out at another width — a phone turned, the feed beside a post opened in the split view — leaves
    // every resting card as tall as it was at the old one until the browser draws it again, which it does only as the
    // card nears the screen: a page scrolled to its end would then shrink or grow under the visitor. So each is drawn
    // once at the new width, and rests again (the next plan) at the height it has there. A box's copy is woken too, to
    // come back drawn in full: the height it would rest at is the old width's.
    //
    // Only a change of width, read from what the observer is told: the list grows taller with every card the feed
    // brings. And never within the observer's call: cards woken there would change the list's size again before the
    // page is painted, which the browser reports as an error (a ResizeObserver loop). They are woken in the next frame.
    let width = null;
    let frame = null;
    const widen = () => {
        frame = null;
        [...items].map((item) => (isKept(item) ? markupOf(item)?.firstElementChild : item))
            .filter((card) => card?.hasAttribute(RESTING))
            .forEach(wake);
        listChanged();
    };
    const resized = new ResizeObserver((entries) => {
        const now = entries.at(-1).contentRect.width;

        if (width !== null && now !== width && frame === null) {
            frame = requestAnimationFrame(widen);
        }

        width = now;
    });

    resized.observe(list);
    window.addEventListener('scroll', scrolled, { passive: true });
    window.addEventListener('resize', listChanged, { passive: true });
    document.addEventListener('alpine:navigating', remember);
    REACHED.forEach((type) => list.addEventListener(type, reached, { capture: true, passive: true }));
    listChanged();

    return {
        // Cards came, went, or were drawn anew.
        changed: listChanged,

        // Where the window stands, for a test that fails to say why a card is or is not drawn.
        describe: () => ({
            near: near(),
            onScreen: [lastFirst, lastLast],
            running,
            waiting,
            held,
            starting,
            unstarted: [...items].filter((item) => unstarted.has(item)).map(postOf),
            stopped,
            timers: { task: timer !== null, settle: settle !== null, frame: frame !== null },
        }),

        stop() {
            stopped = true;
            clearTimeout(timer);
            clearTimeout(settle);
            cancelAnimationFrame(frame);
            timer = settle = frame = null;
            resized.disconnect();
            unwatchVoting?.();
            unhookMorph?.();
            window.removeEventListener('scroll', scrolled);
            window.removeEventListener('resize', listChanged);
            document.removeEventListener('alpine:navigating', remember);
            REACHED.forEach((type) => list.removeEventListener(type, reached, { capture: true }));
        },
    };
}
