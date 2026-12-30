import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, override, settle, stubAlpine, stubResizeObserver } from './support.js';

// The browser's animation frames, run by the test at the times it names.
const frames = () => {
    const waiting = new Map();
    let next = 1;

    vi.stubGlobal('requestAnimationFrame', (callback) => {
        waiting.set(next, callback);

        return next++;
    });
    vi.stubGlobal('cancelAnimationFrame', (id) => waiting.delete(id));

    return {
        at(time) {
            const due = [...waiting.values()];
            waiting.clear();
            due.forEach((callback) => callback(time));
        },
        get pending() {
            return waiting.size;
        },
    };
};

describe('games', () => {
    let alpine;

    describe('registering', () => {
        it('registers at once where Alpine has started, as on a page wire:navigate brought', async () => {
            alpine = stubAlpine();

            await load('games');

            expect(Object.keys(alpine.factories)).toEqual(['rgGameRound', 'rgGameLine']);
        });

        it('waits for Alpine on a page loaded whole', async () => {
            await load('games');
            alpine = stubAlpine();

            document.dispatchEvent(new Event('alpine:init'));

            expect(Object.keys(alpine.factories)).toEqual(['rgGameRound', 'rgGameLine']);
        });
    });

    describe('a round', () => {
        let clock;
        let wire;

        const round = (options = {}) => {
            const root = html('<div><div class="rg-game__pair"><img alt="a"><img alt="b"></div></div>');
            root.querySelectorAll('img').forEach((picture) => Object.defineProperty(picture, 'complete', { value: false }));

            return alpine.make('rgGameRound', { round: 7, revealed: false, auto: false, seconds: 3, ...options }, { $root: root, $wire: wire });
        };

        beforeEach(async () => {
            alpine = stubAlpine();
            await load('games');
            clock = frames();
            vi.spyOn(performance, 'now').mockReturnValue(1_000);
            wire = { reveal: null, choose: vi.fn(async () => {}), next: vi.fn(async () => {}) };
        });

        it('marks a pick the moment it is made, and sends it with the round on screen', () => {
            const game = round();

            game.choose('left');

            expect(game.picked).toBe('left');
            expect(wire.choose).toHaveBeenCalledWith('left', 7);
        });

        it('takes no second pick, nor one once the round is revealed', () => {
            const game = round();
            game.choose('left');
            game.choose('right');

            round({ revealed: true }).choose('left');

            expect(wire.choose).toHaveBeenCalledTimes(1);
        });

        it('opens the round to another tap when the pick brings no reveal back', async () => {
            const game = round();

            game.choose('left');
            await settle();

            expect(game.picked).toBeNull();
        });

        it('opens it again when the pick failed', async () => {
            wire.choose = vi.fn(async () => {
                throw new Error('429');
            });
            const game = round();

            game.choose('left');
            await settle();

            expect(game.picked).toBeNull();
        });

        it('keeps the pick once a reveal came back', async () => {
            wire.choose = vi.fn(async () => {
                wire.reveal = { winner: 'left' };
            });
            const game = round();

            game.choose('left');
            await settle();

            expect(game.picked).toBe('left');
        });

        it('says Next is on its way and takes no second press, until the request fails', async () => {
            let fail;
            wire.next = vi.fn(() => new Promise((resolve, reject) => (fail = reject)));
            const game = round({ revealed: true });

            game.next();
            game.next();
            expect(game.moving).toBe(true);
            expect(wire.next).toHaveBeenCalledTimes(1);

            fail(new Error('offline'));
            await settle();
            expect(game.moving).toBe(false);
        });

        it('fills the Next button like a timer and moves on by itself when the round is set to', () => {
            const game = round({ revealed: true, auto: true, seconds: 2 });
            game.init();

            clock.at(1_500);
            expect(game.progress).toBe(25);
            expect(wire.next).not.toHaveBeenCalled();

            clock.at(3_000);
            expect(game.progress).toBe(100);
            expect(wire.next).toHaveBeenCalledTimes(1);
            expect(clock.pending).toBe(0);
        });

        it('fills it no faster than half a second', () => {
            const game = round({ revealed: true, auto: true, seconds: 0 });
            game.init();

            clock.at(1_250);

            expect(game.progress).toBe(50);
        });

        it('waits to be pressed when the round is not set to move on', () => {
            const game = round({ revealed: true, auto: false });
            game.init();

            expect(clock.pending).toBe(0);
            expect(game.progress).toBe(0);
        });

        it('stops the timer when pressed before it is full, and when the round goes', () => {
            const pressed = round({ revealed: true, auto: true });
            pressed.init();
            pressed.next();
            expect(clock.pending).toBe(0);

            const gone = round({ revealed: true, auto: true });
            gone.init();
            gone.destroy();
            expect(clock.pending).toBe(0);
        });

        it('knows when the pair’s pictures are in, or will not come', async () => {
            const game = round();
            game.init();
            const [first, second] = game.$root.querySelectorAll('img');

            first.dispatchEvent(new Event('load'));
            await settle();
            expect(game.pairDrawn).toBe(false);

            second.dispatchEvent(new Event('error'));
            await settle();
            expect(game.pairDrawn).toBe(true);
        });
    });

    describe('a headline sized to its column', () => {
        // The headline measured as a browser would: its text at 100px is 1000px long on one line. Its width is a number,
        // or a function for one that changes during the test.
        const headline = ({ lines = 1, width = 400, cap = '', lineHeight = 0, heightAt = () => 40 } = {}) => {
            const element = html(`<h1 data-lines="${lines}">A headline</h1>`);
            const widthNow = typeof width === 'function' ? width : () => width;
            Object.defineProperty(element, 'clientWidth', { get: widthNow });
            Object.defineProperty(element, 'scrollWidth', { get: () => (element.style.fontSize === '100px' ? 1000 : widthNow()) });
            Object.defineProperty(element, 'clientHeight', { get: () => heightAt(parseFloat(element.style.fontSize)) });
            vi.stubGlobal('getComputedStyle', () => ({ getPropertyValue: () => cap, lineHeight: lineHeight ? `${lineHeight}px` : 'normal' }));

            return alpine.make('rgGameLine', undefined, { $el: element });
        };

        beforeEach(async () => {
            alpine = stubAlpine();
            await load('games');
        });

        it('makes one line as large as fills the width', () => {
            const line = headline();

            line.fit();

            // 100 × 400 × 0.98 / 1000
            expect(line.$el.style.fontSize).toBe('39px');
            expect(line.$el.style.whiteSpace).toBe('nowrap');
        });

        it('makes it no larger than its size’s ceiling', () => {
            const line = headline({ width: 1000, cap: '56px' });

            line.fit();

            expect(line.$el.style.fontSize).toBe('56px');
        });

        it('takes 64px for a ceiling the styles do not name', () => {
            const line = headline({ width: 2000 });

            line.fit();

            expect(line.$el.style.fontSize).toBe('64px');
        });

        it('gives two lines twice the width, and brings them down while they break onto a third', () => {
            // At 72px the text runs to three lines of 80px; at 60px and below it keeps to two.
            const line = headline({ lines: 2, cap: '100px', heightAt: (size) => (size > 60 ? 240 : 150) });

            line.fit();

            expect(line.$el.style.whiteSpace).toBe('normal');
            expect(line.$el.style.fontSize).toBe('60px');
        });

        it('lets it wrap as it will below 18px, drawn at 18px', () => {
            const line = headline({ width: 150 });

            line.fit();

            expect(line.$el.style.fontSize).toBe('18px');
            expect(line.$el.style.whiteSpace).toBe('normal');
        });

        it('leaves one with no width as the styles drew it, and fits it once it has one', () => {
            const resizing = stubResizeObserver();
            let width = 0;
            const line = headline({ width: () => width });

            // Hidden, or not laid out yet: nothing to measure, so no size and no line of its own.
            line.fit();
            line.fit();

            expect(line.$el.style.fontSize).toBe('');
            expect(line.$el.style.whiteSpace).toBe('');
            expect(resizing.observers).toHaveLength(1);

            // Another change with no width yet: still nothing to fit.
            resizing.resize(line.$el);

            expect(line.$el.style.fontSize).toBe('');

            width = 400;
            resizing.resize(line.$el);

            expect(line.$el.style.fontSize).toBe('39px');
            expect(line.$el.style.whiteSpace).toBe('nowrap');
            expect(resizing.observers[0].observed).toEqual([]);
        });

        it('keeps the size it was fitted to while it has no width', () => {
            stubResizeObserver();
            let width = 400;
            const line = headline({ width: () => width });
            line.fit();

            width = 0;
            line.fit();

            expect(line.$el.style.fontSize).toBe('39px');
            expect(line.$el.style.whiteSpace).toBe('nowrap');
        });

        it('waits for a width no longer once it leaves the page', () => {
            const resizing = stubResizeObserver();
            const line = headline({ width: 0 });
            line.fit();

            line.destroy();

            expect(resizing.observers[0].observed).toEqual([]);
        });

        it('fits it as it starts, and again once the fonts are in', async () => {
            let fontsIn;
            override(document, 'fonts', { ready: new Promise((resolve) => (fontsIn = resolve)) });
            const line = headline();
            const fit = vi.spyOn(line, 'fit');

            line.init();
            fontsIn();
            await settle();

            expect(fit).toHaveBeenCalledTimes(2);
        });

        it('watches nothing once it has left the page, though the fonts come in after', async () => {
            let fontsIn;
            override(document, 'fonts', { ready: new Promise((resolve) => (fontsIn = resolve)) });
            const resizing = stubResizeObserver();
            const line = headline({ width: 0 });

            line.init();
            line.destroy();
            fontsIn();
            await settle();

            expect(resizing.observers.filter((observer) => observer.observed.length > 0)).toEqual([]);
        });
    });
});
