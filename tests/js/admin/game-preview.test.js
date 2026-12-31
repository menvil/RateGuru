import { beforeEach, describe, expect, it, vi } from 'vitest';
import { gamePreview, previewDevice, stageScale } from '../../../resources/js/admin/game-preview.js';
import { alpineScope, component, html, settle, sized, stubResizeObserver, watcher } from '../support.js';

// The game's page in the frame, as far as Preview reads it: its root, with the step on screen.
const gamePage = ({ theme = 'dark', step = 'intro' } = {}) => html(`<div data-theme="${theme}"><div data-testid="game-page" data-step="${step}"></div></div>`);

// The frame Preview draws the game in: the page it holds, whether it has loaded, and every time it is given its address.
const frameOf = (root, { readyState = 'complete', href = 'https://example.test/g/1' } = {}) => {
    const loads = [];

    return {
        loads,
        contentDocument: root === null ? null : { documentElement: root, readyState },
        contentWindow: { location: { href } },
        get src() {
            return '/g/1?preview=1';
        },
        set src(value) {
            loads.push(value);
        },
    };
};

// Preview as filament.pages.game-preview draws it, its stage `width` wide.
function preview({ view = 'mobile', display = 'window', frame = frameOf(gamePage()), width = 450 } = {}) {
    const watch = watcher();
    const stage = sized(html('<div></div>'), { clientWidth: width });
    const body = html('<div></div>');
    const $wire = { set: vi.fn() };
    const data = component(gamePreview({ view, display }), { $watch: watch.$watch, $wire, $refs: { frame, stage, body } });

    return { data, watch, stage, body, frame, $wire };
}

describe('a game’s Preview', () => {
    let observers;

    beforeEach(() => {
        vi.useFakeTimers();
        ({ observers } = stubResizeObserver());
    });

    describe('what it counts with', () => {
        it.each([
            [450, 'mobile', 1],
            [250, 'mobile', 202 / 402],
            [100, 'desktop', 0.2],
            [2000, 'desktop', 1],
            [548, 'desktop', 0.5],
        ])('draws a stage %i wide on %s at %f of its size', (width, view, scale) => {
            expect(stageScale(width, view)).toBeCloseTo(scale);
        });

        it.each([
            ['mobile', 'page', 'mobile'],
            ['desktop', 'page', 'page'],
            ['desktop', 'window', 'desktop'],
        ])('draws %s shown as %s on a %s', (view, display, device) => {
            expect(previewDevice(view, display)).toBe(device);
        });
    });

    describe('starting', () => {
        it('reads a frame that loaded before the page’s scripts ran: its theme, and its step', () => {
            const { data } = preview();

            data.start();

            expect([data.theme, data.step]).toEqual(['dark', 'intro']);
        });

        it.each([
            ['still loading', { readyState: 'loading' }],
            ['still blank', { href: 'about:blank' }],
        ])('leaves a frame %s to its own load', (_, state) => {
            const { data } = preview({ frame: frameOf(gamePage(), state) });

            data.start();

            expect(data.theme).toBeNull();
        });

        it('fits the game to its stage on the frame after the stage is resized', () => {
            const { data, stage, body } = preview({ view: 'desktop', width: 2000 });
            data.start();
            expect(observers[0].observed).toEqual([body]);

            sized(stage, { clientWidth: 548 });
            observers[0].callback();
            expect(data.scale).toBe(1);

            vi.advanceTimersByTime(16);
            expect(data.scale).toBeCloseTo(0.5);
        });

        it('asks the page for the device of the view picked, fitted again', () => {
            const { data, watch, $wire } = preview({ display: 'page', width: 250 });
            data.start();

            data.view = 'desktop';
            watch.changed('view', 'desktop');

            expect($wire.set).toHaveBeenCalledWith('device', 'page');
            expect(data.scale).toBeCloseTo(0.202);

            data.view = 'mobile';
            watch.changed('view', 'mobile');
            expect($wire.set).toHaveBeenLastCalledWith('device', 'mobile');
        });

        it('asks for the whole page or a browser window as the display is picked', () => {
            const { data, watch, $wire } = preview({ view: 'desktop' });
            data.start();

            watch.changed('display', 'page');
            expect($wire.set).toHaveBeenLastCalledWith('device', 'page');

            watch.changed('display', 'window');
            expect($wire.set).toHaveBeenLastCalledWith('device', 'desktop');
        });

        it('shows the frame light or dark as chosen', () => {
            const root = gamePage({ theme: 'dark' });
            const { data, watch } = preview({ frame: frameOf(root) });
            data.start();

            data.theme = 'light';
            watch.changed('theme', 'light');

            expect(root.dataset.theme).toBe('light');
        });
    });

    describe('Journey', () => {
        it('follows the step on screen as the game moves through the flow', async () => {
            const root = gamePage({ step: 'intro' });
            const { data } = preview({ frame: frameOf(root) });
            data.apply();

            root.querySelector('[data-testid=game-page]').dataset.step = 'vote';
            await settle();

            expect(data.step).toBe('vote');
        });

        it('marks no step on a page that has none', () => {
            const root = html('<div data-theme="light"><main></main></div>');
            const { data } = preview({ frame: frameOf(root) });

            data.apply();

            expect([data.theme, data.step]).toEqual(['light', null]);
        });

        it('watches only the page loaded last', async () => {
            const first = gamePage({ step: 'intro' });
            const second = gamePage({ step: 'start' });
            const { data } = preview({ frame: frameOf(first) });
            data.apply();

            data.$refs.frame = frameOf(second);
            data.apply();
            first.querySelector('[data-testid=game-page]').dataset.step = 'old';
            await settle();

            expect(data.step).toBe('start');
        });

        it('reads nothing from a frame with no page in it', () => {
            const { data } = preview({ frame: frameOf(null) });

            data.apply();

            expect(data.theme).toBeNull();
        });

        it('keeps its observer to itself inside the page’s own x-data, and lets the one before go as before', () => {
            // Preview's `this` merged with the page's scope around it, as Alpine merges them: a property Preview does
            // not declare is written to the page's.
            const page = {};
            const { data: own } = preview({ frame: frameOf(gamePage({ step: 'intro' })) });
            const data = alpineScope(own, page);

            data.apply();

            const first = own.observer;
            expect(first).toBeInstanceOf(MutationObserver);
            expect(Object.keys(page)).toEqual([]);

            const disconnect = vi.spyOn(first, 'disconnect');
            own.$refs.frame = frameOf(gamePage({ step: 'start' }));
            data.apply();

            expect(disconnect).toHaveBeenCalledOnce();
            expect(own.observer).not.toBe(first);
            expect([data.step, Object.keys(page)]).toEqual(['start', []]);
        });

        it('keeps the theme chosen for the next page the frame loads', () => {
            const { data } = preview({ frame: frameOf(gamePage({ theme: 'dark' })) });
            data.theme = 'light';
            const next = gamePage({ theme: 'dark' });
            data.$refs.frame = frameOf(next);

            data.apply();

            expect(next.dataset.theme).toBe('light');
        });
    });

    it('plays the game again on Restart, its address given again', () => {
        const { data, frame } = preview();

        data.restart();

        expect(frame.loads).toEqual(['/g/1?preview=1']);
    });

    it('changes nothing for a stage barely resized, nor without a stage', () => {
        const { data, stage } = preview({ view: 'desktop', width: 548 });
        data.fit();
        expect(data.scale).toBeCloseTo(0.5);

        data.scale = 0.5;
        sized(stage, { clientWidth: 548.5 });
        data.fit();
        expect(data.scale).toBe(0.5);

        data.$refs.stage = undefined;
        expect(() => data.fit()).not.toThrow();
    });
});
