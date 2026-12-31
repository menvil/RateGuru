import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, onScreen, settle } from './support.js';

const SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

// Cloudflare's widget as its script gives it: each widget drawn, with what it was given.
const cloudflare = () => {
    const drawn = [];
    const turnstile = {
        render: vi.fn((element, options) => {
            drawn.push({ element, options });

            return `widget-${drawn.length}`;
        }),
        remove: vi.fn(),
    };

    return { turnstile, drawn };
};

const form = () => html(`
    <form>
        <div data-rg-turnstile data-sitekey="site-key" data-action="register" data-field="cf-turnstile-response"></div>
        <p data-rg-turnstile-error hidden>The check did not load.</p>
    </form>
`);

describe('turnstile', () => {
    let mountTurnstile;

    beforeEach(async () => {
        ({ mountTurnstile } = await load('turnstile'));
    });

    afterEach(() => {
        delete window.turnstile;
    });

    const scriptTag = () => document.head.querySelector(`script[src="${SCRIPT}"]`);

    it('loads Cloudflare’s script only once a form with a challenge is on screen, and draws it', async () => {
        const { turnstile, drawn } = cloudflare();
        const element = onScreen(form().querySelector('[data-rg-turnstile]'));
        document.documentElement.dataset.theme = 'light';

        mountTurnstile();
        expect(scriptTag().async).toBe(true);

        window.turnstile = turnstile;
        scriptTag().onload();
        await settle();

        expect(drawn).toHaveLength(1);
        expect(drawn[0].element).toBe(element);
        expect(drawn[0].options).toMatchObject({ sitekey: 'site-key', action: 'register', 'response-field-name': 'cf-turnstile-response', size: 'flexible', theme: 'light', 'refresh-expired': 'auto' });
    });

    it('draws nothing for a form not on screen', () => {
        form();

        mountTurnstile();

        expect(scriptTag()).toBeNull();
    });

    it('draws a widget once, however often it is asked', async () => {
        const { turnstile } = cloudflare();
        window.turnstile = turnstile;
        onScreen(form().querySelector('[data-rg-turnstile]'));

        mountTurnstile();
        mountTurnstile();
        await settle();

        expect(turnstile.render).toHaveBeenCalledTimes(1);
    });

    it.each([
        [undefined, 'auto'],
        ['dark', 'dark'],
        ['system', 'auto'],
    ])('follows the page’s theme %s as %s', async (pageTheme, widgetTheme) => {
        const { turnstile, drawn } = cloudflare();
        window.turnstile = turnstile;
        if (pageTheme) {
            document.documentElement.dataset.theme = pageTheme;
        }
        onScreen(form().querySelector('[data-rg-turnstile]'));

        mountTurnstile(document);
        await settle();

        expect(drawn[0].options.theme).toBe(widgetTheme);
    });

    it('says so when the script does not load, and loads it again for the next form', async () => {
        const shown = form();
        onScreen(shown.querySelector('[data-rg-turnstile]'));

        mountTurnstile();
        scriptTag().onerror();
        await settle();

        expect(shown.querySelector('[data-rg-turnstile-error]').hidden).toBe(false);
        expect(scriptTag()).toBeNull();

        mountTurnstile();
        expect(scriptTag()).not.toBeNull();
    });

    it('says so when the widget fails, and takes it back once it works', async () => {
        const { turnstile, drawn } = cloudflare();
        window.turnstile = turnstile;
        const shown = form();
        onScreen(shown.querySelector('[data-rg-turnstile]'));
        mountTurnstile();
        await settle();
        const error = shown.querySelector('[data-rg-turnstile-error]');

        expect(drawn[0].options['error-callback']()).toBe(true);
        expect(error.hidden).toBe(false);

        drawn[0].options.callback();
        expect(error.hidden).toBe(true);
    });

    it('draws nothing for a form the person left while the script loaded', async () => {
        const { turnstile } = cloudflare();
        const shown = form();
        onScreen(shown.querySelector('[data-rg-turnstile]'));

        mountTurnstile();
        shown.remove();
        window.turnstile = turnstile;
        scriptTag().onload();
        await settle();

        expect(turnstile.render).not.toHaveBeenCalled();
    });

    it('draws the widgets anew on a page Livewire brings back, rather than its dead copy', async () => {
        const { turnstile } = cloudflare();
        window.turnstile = turnstile;
        const element = onScreen(form().querySelector('[data-rg-turnstile]'));
        mountTurnstile();
        await settle();

        document.dispatchEvent(new Event('livewire:navigating'));

        expect(turnstile.remove).toHaveBeenCalledWith('widget-1');
        expect(element.dataset.rgTurnstileMounted).toBeUndefined();

        mountTurnstile();
        await settle();
        expect(turnstile.render).toHaveBeenCalledTimes(2);
    });

    it('draws anew a form still waiting for the script when the page is kept', async () => {
        const { turnstile } = cloudflare();
        const element = onScreen(form().querySelector('[data-rg-turnstile]'));
        mountTurnstile();

        document.dispatchEvent(new Event('livewire:navigating'));
        window.turnstile = turnstile;
        scriptTag().onload();
        await settle();

        expect(element.dataset.rgTurnstileMounted).toBeUndefined();
        expect(turnstile.render).not.toHaveBeenCalled();
    });
});
