import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, meta, onScreen, settle } from './support.js';

// What app.js brings in and starts: Livewire's own bundle stands in empty (tests/js/stubs/livewire.js), and the parts
// it loads later say they were loaded and what they were asked.
const { loaded, turnstile, acknowledgements, push, liveUpdates } = vi.hoisted(() => ({
    loaded: { google: 0, push: 0, liveUpdates: 0 },
    turnstile: { mountTurnstile: null },
    acknowledgements: { forgetAcknowledgements: null },
    push: { pageIn: null, appInstalled: null },
    liveUpdates: { pageIn: null, fail: false },
}));

vi.mock('../../resources/js/turnstile.js', () => ({ mountTurnstile: (...args) => turnstile.mountTurnstile(...args) }));
vi.mock('../../resources/js/push-acknowledgements.js', () => ({ forgetAcknowledgements: () => acknowledgements.forgetAcknowledgements() }));
// The parts loaded later, mocked afresh for each test: a factory runs once per import of the module.
const mockLaterParts = () => {
    vi.doMock('../../resources/js/google-sign-in.js', () => {
        loaded.google++;

        return {};
    });
    vi.doMock('../../resources/js/push.js', () => {
        loaded.push++;

        return { pageIn: () => push.pageIn(), appInstalled: () => push.appInstalled() };
    });
    vi.doMock('../../resources/js/live-updates.js', () => {
        loaded.liveUpdates++;

        if (liveUpdates.fail) {
            throw new Error('The chunk could not be fetched.');
        }

        return { pageIn: () => liveUpdates.pageIn() };
    });
};

const KEY = 'rateguru.theme.preference';
const root = document.documentElement;
const pageIn = () => document.dispatchEvent(new Event('livewire:navigated'));

describe('app', () => {
    beforeEach(async () => {
        Object.assign(loaded, { google: 0, push: 0, liveUpdates: 0 });
        turnstile.mountTurnstile = vi.fn();
        acknowledgements.forgetAcknowledgements = vi.fn();
        push.pageIn = vi.fn();
        push.appInstalled = vi.fn();
        liveUpdates.pageIn = vi.fn();
        liveUpdates.fail = false;
        // Livewire as its bundle leaves it on window, for the parts that hook into it.
        window.Livewire = { start: vi.fn(), hook: vi.fn(), interceptRequest: vi.fn(), interceptAction: vi.fn() };
        vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {} }));
        vi.stubGlobal('requestIdleCallback', (callback) => callback());
        mockLaterParts();
        await load('app');
    });

    it('starts Livewire once the whole page is parsed, once', () => {
        document.dispatchEvent(new Event('DOMContentLoaded'));
        document.dispatchEvent(new Event('DOMContentLoaded'));

        expect(window.Livewire.start).toHaveBeenCalledTimes(1);
    });

    describe('the sign-up challenge', () => {
        it('is mounted with the first form on screen that has one', () => {
            onScreen(html('<div data-rg-turnstile></div>'));

            window.rgMountTurnstile();

            expect(turnstile.mountTurnstile).toHaveBeenCalledWith(document);
        });

        it('waits while no such form is on screen: a shut dialog, a step not reached', () => {
            html('<div data-rg-turnstile></div>');

            pageIn();
            window.rgMountTurnstile(html('<section></section>'));

            expect(turnstile.mountTurnstile).not.toHaveBeenCalled();
        });
    });

    it('forgets the push and app reports at a turn of the measurement switch', () => {
        window.dispatchEvent(new Event('rg:measurement-changed'));

        expect(acknowledgements.forgetAcknowledgements).toHaveBeenCalled();
    });

    describe('what only some pages need', () => {
        it('brings Google’s sign-in button only to a page that hands Google its settings', async () => {
            pageIn();
            await settle();
            expect(loaded.google).toBe(0);

            meta('rg-google-sign-in', '{}');
            pageIn();
            await settle();
            expect(loaded.google).toBe(1);
        });

        it.each([
            ['with notifications on', () => vi.stubGlobal('Notification', { permission: 'granted' })],
            ['running as the installed app', () => vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(display-mode: standalone)' }))],
        ])('tells push.js of each page in a browser %s', async (_, browser) => {
            browser();

            pageIn();
            await settle();

            expect(push.pageIn).toHaveBeenCalledTimes(1);
        });

        it('leaves push.js out of a page of any other browser', async () => {
            vi.stubGlobal('Notification', { permission: 'default' });

            pageIn();
            await settle();

            expect(loaded.push).toBe(0);
        });

        it('tells push.js the site was installed, on any page', async () => {
            window.dispatchEvent(new Event('appinstalled'));
            await settle();

            expect(push.appInstalled).toHaveBeenCalled();
        });

        it('brings live updates to a page that names their settings, once the page has nothing better to do', async () => {
            const idle = [];
            vi.stubGlobal('requestIdleCallback', (callback, options) => idle.push({ callback, options }));
            meta('rg-live-updates', '{}');

            pageIn();
            expect(idle[0].options).toEqual({ timeout: 3000 });
            idle[0].callback();
            await settle();

            expect(liveUpdates.pageIn).toHaveBeenCalledTimes(1);
        });

        it('waits a second for that in a browser that cannot tell when it is idle', async () => {
            vi.useFakeTimers();
            vi.stubGlobal('requestIdleCallback', undefined);
            meta('rg-live-updates', '{}');

            pageIn();
            await settle();
            expect(liveUpdates.pageIn).not.toHaveBeenCalled();

            await vi.advanceTimersByTimeAsync(1_000);
            expect(liveUpdates.pageIn).toHaveBeenCalledTimes(1);
        });

        it('tells live updates of a page signed out after one with them, to let the connection go', async () => {
            meta('rg-live-updates', '{}');
            pageIn();
            await settle();
            document.querySelector('meta[name="rg-live-updates"]').remove();

            pageIn();
            await settle();

            expect(liveUpdates.pageIn).toHaveBeenCalledTimes(2);
        });

        it('tries again on the next page when the live updates could not be fetched', async () => {
            meta('rg-live-updates', '{}');
            liveUpdates.fail = true;
            pageIn();
            await settle();
            expect(liveUpdates.pageIn).not.toHaveBeenCalled();

            liveUpdates.fail = false;
            pageIn();
            await settle();

            expect(liveUpdates.pageIn).toHaveBeenCalledTimes(1);
        });

        it('asks nothing of live updates on a guest’s page', async () => {
            pageIn();
            await settle();

            expect(loaded.liveUpdates).toBe(0);
        });
    });

    describe('the theme', () => {
        it('shows and keeps the theme the visitor chose, and tells the theme buttons', () => {
            const applied = vi.fn();
            window.addEventListener('rg-theme-applied', applied);

            window.rgSetTheme('light');

            expect(root.dataset.theme).toBe('light');
            expect(root.dataset.themePreference).toBe('light');
            expect(localStorage.getItem(KEY)).toBe('light');
            expect(applied).toHaveBeenCalled();
        });

        it('follows the system for System', () => {
            vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(prefers-color-scheme: dark)' }));

            window.rgSetTheme('system');

            expect(root.dataset.theme).toBe('dark');
            expect(root.dataset.themePreference).toBe('system');
        });

        it('applies the browser’s choice again on a page wire:navigate brought, which the server drew dark, and tells its theme buttons', () => {
            localStorage.setItem(KEY, 'light');
            root.dataset.theme = 'dark';
            const named = [];
            window.addEventListener('rg-theme-applied', () => named.push(root.dataset.theme));

            pageIn();

            expect(root.dataset.theme).toBe('light');
            expect(named).toEqual(['light']);
        });

        it('applies the account’s choice on that page over the browser’s', () => {
            localStorage.setItem(KEY, 'light');
            root.dataset.themeSource = 'user';
            root.dataset.themePreference = 'dark';

            pageIn();

            expect(root.dataset.theme).toBe('dark');
        });

        it('keeps nothing as it applies it: the first theme a browser saw is not its choice', () => {
            root.dataset.themePreference = 'dark';

            pageIn();

            expect(localStorage.getItem(KEY)).toBeNull();
        });
    });
});
