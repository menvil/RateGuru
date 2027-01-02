import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, html, later, load, meta, recordNavigations, settle, stubAlpine, stubFetch } from './support.js';

const root = document.documentElement;
const answer = (status) => new Response(status === 204 ? null : '{}', { status });

describe('the switchers of a page', () => {
    let data;
    let dispatch;

    beforeEach(async () => {
        dispatch = vi.fn();
        window.Livewire = { interceptRequest: vi.fn(), dispatch };
        window.rgSetTheme = vi.fn((theme) => {
            root.dataset.theme = theme;
        });
        meta('csrf-token', 'token-1');
        const alpine = stubAlpine();
        await load('switchers');
        document.dispatchEvent(new Event('alpine:init'));
        data = (name, ...config) => alpine.factories[name](...config);
    });

    describe('the theme’s', () => {
        const button = (keepAt) => {
            const $el = html(`<button data-label-light="Theme: Light" data-label-dark="Theme: Dark"${keepAt ? ` data-keep-at="${keepAt}"` : ''}></button>`);

            return component(data('rgThemeSwitcher'), { $el });
        };

        it('names the theme the page shows, as it starts and as it changes', () => {
            root.dataset.theme = 'dark';
            const switcher = button();

            switcher.init();
            expect([switcher.$el.title, switcher.$el.getAttribute('aria-label')]).toEqual(['Theme: Dark', 'Theme: Dark']);

            root.dataset.theme = 'light';
            switcher.name();
            expect([switcher.$el.title, switcher.$el.getAttribute('aria-label')]).toEqual(['Theme: Light', 'Theme: Light']);
        });

        it('turns the theme the other way from the one shown, a guest’s without telling the site', async () => {
            root.dataset.theme = 'light';
            const fetch = stubFetch(answer(204));
            const switcher = button();

            switcher.turn();
            switcher.turn();
            await settle();

            expect(window.rgSetTheme.mock.calls).toEqual([['dark'], ['light']]);
            expect(fetch).not.toHaveBeenCalled();
        });

        it('keeps a member’s on their account, one press after another, so the last is the one kept', async () => {
            root.dataset.theme = 'light';
            const first = later();
            const fetch = stubFetch(() => first.promise, answer(204));
            const switcher = button('/account/theme');

            switcher.turn();
            switcher.turn();
            await settle();
            expect(fetch).toHaveBeenCalledTimes(1);

            first.resolve(answer(204));
            await settle();

            expect(fetch.mock.calls.map(([url, init]) => [url, init.method, JSON.parse(init.body), init.headers['X-CSRF-TOKEN']])).toEqual([
                ['/account/theme', 'POST', { theme: 'dark' }, 'token-1'],
                ['/account/theme', 'POST', { theme: 'light' }, 'token-1'],
            ]);
        });
    });

    describe('the content mode’s', () => {
        const labels = { all: 'All', sfw: 'SFW', nsfw: 'NSFW' };
        const switcher = ($root = html('<div data-mode="nsfw"></div>')) => {
            const one = component(data('rgContentModeSwitcher', { labels, keepAt: '/content-mode' }), { $root });
            one.init();

            return one;
        };

        it('says which mode is shown', () => {
            const one = switcher();

            expect([one.label, one.named('Show'), one.shows('nsfw'), one.shows('sfw')]).toEqual(['NSFW', 'Show: NSFW', 'true', 'false']);
        });

        it('tells the page once the choice is kept, and every switcher follows what the page is told', async () => {
            const kept = later();
            const fetch = stubFetch(() => kept.promise);
            const one = switcher();

            const chosen = one.choose('sfw');
            await settle();
            expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ mode: 'sfw' });
            expect(dispatch).not.toHaveBeenCalled();

            kept.resolve(answer(204));
            await chosen;
            expect(dispatch).toHaveBeenCalledWith('content-mode-changed', { mode: 'sfw' });

            one.follow({ mode: 'sfw' });
            expect(one.mode).toBe('sfw');
            one.follow({ mode: 'neon' });
            expect(one.mode).toBe('sfw');
        });

        it('shows what was chosen on it once more when the page it was chosen on is brought back from its markup', () => {
            const one = switcher();
            one.follow({ mode: 'sfw' });

            expect(switcher(html(one.$root.outerHTML)).label).toBe('SFW');
        });

        it('changes nothing when the visitor is turned away first, and goes where the site sends them', async () => {
            const navigations = recordNavigations();
            const turnedAway = new Response('<html></html>', { status: 200 });
            Object.defineProperties(turnedAway, { redirected: { value: true }, url: { value: 'http://localhost:3000/login' } });
            stubFetch(turnedAway);
            const one = switcher();

            await one.choose('sfw');

            expect(dispatch).not.toHaveBeenCalled();
            expect([one.mode, one.$root.dataset.mode]).toEqual(['nsfw', 'nsfw']);
            expect(navigations).toHaveLength(1);
        });

        it.each([
            ['the site refused it', () => answer(429), 'Too many requests.'],
            ['there was no connection', () => Promise.reject(new TypeError('Failed to fetch')), 'Something went wrong.'],
        ])('changes nothing when the choice was not kept, and says why: %s', async (_, answered, said) => {
            meta('rg-failed-request', JSON.stringify({ limited: 'Too many requests.', failed: 'Something went wrong.' }));
            const toasts = [];
            window.addEventListener('toast', (event) => toasts.push(event.detail.message));
            stubFetch(answered);
            const one = switcher();

            await one.choose('sfw');

            expect(dispatch).not.toHaveBeenCalled();
            expect([one.mode, one.$root.dataset.mode]).toEqual(['nsfw', 'nsfw']);
            expect(toasts).toEqual([said]);
        });

        it('changes nothing without a connection, and the next choice is sent', async () => {
            const fetch = stubFetch(new TypeError('Failed to fetch'), answer(204));
            const one = switcher();

            await one.choose('sfw');
            expect(dispatch).not.toHaveBeenCalled();

            await one.choose('all');
            expect(fetch).toHaveBeenCalledTimes(2);
            expect(dispatch).toHaveBeenCalledWith('content-mode-changed', { mode: 'all' });
        });
    });
});
