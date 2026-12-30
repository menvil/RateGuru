import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, meta, settle } from './support.js';

const SETTINGS = { client: 'client-1', script: 'https://accounts.google.com/gsi/client', nonce: 'nonce-1', endpoint: '/auth/google/token' };

// Google's identity script as the page uses it: it draws a button where asked, unless told not to.
const googleIdentity = ({ draws = true } = {}) => {
    const id = {
        initialize: vi.fn(),
        prompt: vi.fn(),
        renderButton: vi.fn((holder, options) => {
            id.lastOptions = options;
            if (draws) {
                holder.append(document.createElement('iframe'));
            }
        }),
    };

    return id;
};

// The page's watchers: what comes on screen, and the wrapper's width changing.
const watchers = () => {
    const seen = [];
    const resized = [];

    vi.stubGlobal('IntersectionObserver', class {
        constructor(callback) {
            this.callback = callback;
            this.observed = [];
            seen.push(this);
        }

        observe(element) {
            this.observed.push(element);
        }

        unobserve(element) {
            this.observed = this.observed.filter((observed) => observed !== element);
        }
    });
    vi.stubGlobal('ResizeObserver', class {
        constructor(callback) {
            this.callback = callback;
            this.disconnect = vi.fn();
            resized.push(this);
        }

        observe() {}
    });

    return {
        seen,
        resized,
        // Told only by the observers watching it, as the browser tells them.
        onScreen: (element) => seen
            .filter((observer) => observer.observed.includes(element))
            .forEach((observer) => observer.callback([{ isIntersecting: true, target: element }])),
    };
};

const wrapper = ({ surface = { _auth_surface: 'page' }, width = 320, extra = '' } = {}) => {
    const element = html(`<div data-google-sign-in='${JSON.stringify(surface)}' ${extra}><a href="/auth/google">Continue with Google</a></div>`);
    Object.defineProperty(element, 'clientWidth', { configurable: true, get: () => width });

    return element;
};

describe('google-sign-in', () => {
    let screen;
    let submitted;

    beforeEach(() => {
        vi.useFakeTimers();
        screen = watchers();
        meta('csrf-token', 'csrf-1');
        submitted = [];
        vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(function () {
            submitted.push({ action: this.getAttribute('action'), fields: Object.fromEntries(new FormData(this)) });
        });
        document.documentElement.lang = 'hi';
    });

    afterEach(() => {
        delete window.google;
    });

    const start = async (settings = SETTINGS) => {
        if (settings !== null) {
            meta('rg-google-sign-in', JSON.stringify(settings));
        }

        await load('google-sign-in');
    };

    const scriptTag = () => document.head.querySelector(`script[src="${SETTINGS.script}"]`);

    it.each([
        ['names no settings', null],
        ['names no client', { ...SETTINGS, client: '' }],
    ])('does nothing on a page that %s', async (_, settings) => {
        wrapper();

        await start(settings);

        expect(screen.seen).toEqual([]);
    });

    it('loads Google’s script only once a button is on screen, and once', async () => {
        const first = wrapper();
        const second = wrapper();
        await start();
        expect(scriptTag()).toBeNull();

        screen.onScreen(first);
        screen.onScreen(second);

        expect(document.head.querySelectorAll('script')).toHaveLength(1);
        expect(scriptTag().async).toBe(true);
    });

    it('draws Google’s button in place of the site’s link once it is there, as wide as the column', async () => {
        const id = googleIdentity();
        const place = wrapper({ width: 350, extra: 'data-google-sign-in-text="signup_with"' });
        await start();

        screen.onScreen(place);
        window.google = { accounts: { id } };
        scriptTag().onload();
        await settle();

        expect(id.initialize).toHaveBeenCalledWith(expect.objectContaining({ client_id: 'client-1', nonce: 'nonce-1', ux_mode: 'popup', auto_select: false }));
        expect(id.lastOptions).toMatchObject({ width: 350, text: 'signup_with', locale: 'hi', theme: 'outline', size: 'large' });
        expect(place.querySelector('[data-testid="google-sign-in-button"]')).not.toBeNull();
        expect(place.querySelector('a').hidden).toBe(true);
    });

    it.each([
        [150, 200],
        [520, 400],
        [0, 320],
    ])('draws it %ipx wide as %ipx: Google allows 200 to 400', async (width, drawn) => {
        const id = googleIdentity();
        window.google = { accounts: { id } };
        const place = wrapper({ width });
        await start();

        screen.onScreen(place);
        await settle();

        expect(id.lastOptions.width).toBe(drawn);
    });

    it('leaves the site’s link working when Google draws nothing within a few seconds', async () => {
        window.google = { accounts: { id: googleIdentity({ draws: false }) } };
        const place = wrapper();
        await start();

        screen.onScreen(place);
        await settle();
        await vi.advanceTimersByTimeAsync(5_000);

        expect(place.querySelector('[data-testid="google-sign-in-button"]')).toBeNull();
        expect(place.querySelector('a').hidden).toBe(false);
        expect(place.dataset.googleSignInDrawn).toBeUndefined();
    });

    it('leaves the link working when Google’s script is blocked, and asks for it again later', async () => {
        const place = wrapper();
        await start();

        screen.onScreen(place);
        scriptTag().onerror();
        await settle();

        expect(place.querySelector('a').hidden).toBe(false);
        expect(place.dataset.googleSignInDrawn).toBeUndefined();
    });

    it('draws the button again, as wide, when its column changes width', async () => {
        const id = googleIdentity();
        window.google = { accounts: { id } };
        let width = 320;
        const place = wrapper();
        Object.defineProperty(place, 'clientWidth', { configurable: true, get: () => width });
        await start();
        screen.onScreen(place);
        await settle();

        width = 260;
        screen.resized[0].callback();
        await settle();

        expect(id.renderButton).toHaveBeenCalledTimes(2);
        expect(id.lastOptions.width).toBe(260);
    });

    describe('signing in', () => {
        const signedIn = async (place, response) => {
            const id = googleIdentity();
            window.google = { accounts: { id } };
            await start();
            screen.onScreen(place);
            await settle();
            id.lastOptions.click_listener();

            id.initialize.mock.calls[0][0].callback({ credential: 'id-token', select_by: 'btn', ...response });
            await settle();
        };

        it('posts Google’s token on as a form, with the surface it was pressed on', async () => {
            await signedIn(wrapper({ surface: { _auth_surface: 'page', intent: 'register' } }));

            expect(submitted).toEqual([{ action: '/auth/google/token', fields: { _token: 'csrf-1', credential: 'id-token', _auth_surface: 'page', intent: 'register' } }]);
        });

        it('sends the sign-in dialog back to the page it stands on now', async () => {
            window.history.replaceState(null, '', '/posts/9?sort=top');

            await signedIn(wrapper({ surface: { _auth_surface: 'modal', _auth_return_to: '/drawn-on' } }));

            expect(submitted[0].fields._auth_return_to).toBe('/posts/9?sort=top');
        });

        it('counts a press in a game before the sign-in goes on', async () => {
            const component = { call: vi.fn(async () => {}) };
            window.Livewire = { find: vi.fn(() => component) };
            const game = html('<div wire:id="game-1"></div>');
            const place = wrapper({ extra: `data-google-sign-in-count='["google","save-block"]'` });
            game.append(place);

            await signedIn(place);

            expect(window.Livewire.find).toHaveBeenCalledWith('game-1');
            expect(component.call).toHaveBeenCalledWith('signUpStarted', 'google', 'save-block');
            expect(submitted).toHaveLength(1);
        });

        it('goes on after three seconds when the count does not answer', async () => {
            window.Livewire = { find: () => ({ call: () => new Promise(() => {}) }) };
            const game = html('<div wire:id="game-1"></div>');
            const place = wrapper({ extra: `data-google-sign-in-count='["google"]'` });
            game.append(place);

            await signedIn(place);
            expect(submitted).toEqual([]);

            await vi.advanceTimersByTimeAsync(3_000);
            expect(submitted).toHaveLength(1);
        });
    });

    describe('Google’s own sign-in card', () => {
        it('is offered where the page asks for it, and signs in with its surface', async () => {
            const id = googleIdentity();
            window.google = { accounts: { id } };
            html(`<div data-google-sign-in-card='{"_auth_surface":"game-lock"}'></div>`);

            await start();
            await settle();
            id.initialize.mock.calls[0][0].callback({ credential: 'id-token', select_by: 'user' });
            await settle();

            expect(id.prompt).toHaveBeenCalledTimes(1);
            expect(submitted[0].fields).toMatchObject({ credential: 'id-token', _auth_surface: 'game-lock' });
        });

        it('is not offered once the lock went while the script loaded', async () => {
            const id = googleIdentity();
            const card = html('<div data-google-sign-in-card="{}"></div>');
            await start();

            card.remove();
            window.google = { accounts: { id } };
            scriptTag().onload();
            await settle();

            expect(id.prompt).not.toHaveBeenCalled();
        });
    });

    it('draws the buttons afresh on a page Livewire brought back from its history', async () => {
        const id = googleIdentity();
        window.google = { accounts: { id } };
        const place = wrapper();
        await start();
        screen.onScreen(place);
        await settle();

        document.body.replaceWith(document.createElement('body'));
        document.body.append(place);
        document.dispatchEvent(new Event('livewire:navigated'));
        await settle();

        expect(place.querySelector('a').hidden).toBe(false);
        expect(place.querySelector('[data-testid="google-sign-in-button"]')).toBeNull();

        screen.onScreen(place);
        await settle();
        expect(id.renderButton).toHaveBeenCalledTimes(2);
    });

    it('leaves the buttons drawn when Livewire tells of the first page', async () => {
        window.google = { accounts: { id: googleIdentity() } };
        const place = wrapper();
        await start();
        screen.onScreen(place);
        await settle();

        document.dispatchEvent(new Event('livewire:navigated'));

        expect(place.querySelector('[data-testid="google-sign-in-button"]')).not.toBeNull();
    });
});
