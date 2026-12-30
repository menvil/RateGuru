import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, override } from './support.js';

// jsdom lays nothing out, so the header's row is measured as a browser would measure it here: the brand's name takes
// 6 px a pixel of its font size and gets the width the shown controls leave it; each control takes the width it names
// while shown. The row runs past its end when the brand and the controls together are wider than it.
const BRAND_PER_PX = 6;

function layOut(row, width) {
    const controls = () => [...row.querySelectorAll('[data-width]')].filter((control) => control.style.display !== 'none');
    const controlsWidth = () => controls().reduce((sum, control) => sum + Number(control.dataset.width), 0);
    const brand = row.querySelector('[data-header-fit-brand-size]');
    const name = row.querySelector('[data-header-fit-brand]');
    const textWidth = () => parseFloat(brand.style.fontSize || brand.dataset.headerFitBrandSize) * BRAND_PER_PX;
    // The name may shrink with its ellipsis, down to the least room it is given.
    const nameWidth = () => Math.max(40, Math.min(textWidth(), width - controlsWidth()));

    Object.defineProperty(row, 'clientWidth', { configurable: true, get: () => width });
    Object.defineProperty(row, 'scrollWidth', { configurable: true, get: () => Math.max(width, nameWidth() + controlsWidth()) });
    name.getBoundingClientRect = () => ({ width: nameWidth() });
    override(document, 'createRange', () => ({
        selectNodeContents() {},
        getBoundingClientRect: () => ({ width: textWidth() }),
    }));

    return { setWidth: (next) => (width = next) };
}

// The controls stand in another order than their importance, as on the page.
const header = ({ search = '' } = {}) => html(`
    <div data-header-fit-row>
        <a data-header-fit-brand-size="30" data-header-fit-brand-min-size="20"><span data-header-fit-brand>RateGuru</span></a>
        <button data-header-fit="3" data-header-fit-display="block" data-width="40" data-testid="theme">Theme</button>
        <span data-header-fit="2" data-header-fit-display="flex" data-width="80" data-header-fit-long="lang" data-testid="language">English</span>
        <span data-header-fit-short="lang" data-header-fit-display="inline" data-width="30" data-testid="language-short">EN</span>
        <button data-header-fit="1" data-header-fit-display="inline-flex" data-width="60" data-testid="upload">Upload</button>
        ${search}
    </div>
`);

const shown = (row, testid) => row.querySelector(`[data-testid="${testid}"]`).style.display !== 'none';

describe('header-fit', () => {
    beforeEach(() => {
        vi.stubGlobal('matchMedia', () => ({ matches: false }));
    });

    it('shows every control, at the display it names, while they all fit beside the brand at its full size', async () => {
        const row = header();
        // 180 px of brand, 180 of controls (the short form is away while the long one is shown).
        layOut(row, 400);

        await load('header-fit');

        expect(row.querySelector('[data-testid="upload"]').style.display).toBe('inline-flex');
        expect(row.querySelector('[data-testid="language"]').style.display).toBe('flex');
        expect(shown(row, 'language-short')).toBe(false);
        expect(row.querySelector('a').style.fontSize).toBe('30px');
        expect(row.dataset.headerFitted).toBe('400');
    });

    it('puts the least important control away first, marked so for its styles', async () => {
        const row = header();
        layOut(row, 350);

        await load('header-fit');

        expect(shown(row, 'upload')).toBe(false);
        expect(row.querySelector('[data-testid="upload"]').hasAttribute('data-header-fit-away')).toBe(true);
        expect(shown(row, 'language')).toBe(true);
        expect(shown(row, 'theme')).toBe(true);
    });

    it('puts away one after another until the rest fit, the short form standing in for the long one', async () => {
        const row = header();
        // Without the upload and the language's full name: 180 + 30 + 40 = 250.
        layOut(row, 260);

        await load('header-fit');

        expect(shown(row, 'upload')).toBe(false);
        expect(shown(row, 'language')).toBe(false);
        expect(shown(row, 'language-short')).toBe(true);
        expect(shown(row, 'theme')).toBe(true);
        expect(row.querySelector('a').style.fontSize).toBe('30px');
    });

    it('steps the brand down only once every control is away, to the largest size its whole name fits at', async () => {
        const row = header();
        // With the short form alone left: 30 px, so the name has 130 px, which a 21 px brand fills (126 px).
        layOut(row, 160);

        await load('header-fit');

        expect(shown(row, 'theme')).toBe(false);
        expect(row.querySelector('a').style.fontSize).toBe('21px');
    });

    it('steps it down no lower than its least size, the name then cut with its ellipsis', async () => {
        const row = header();
        layOut(row, 100);

        await load('header-fit');

        expect(row.querySelector('a').style.fontSize).toBe('20px');
    });

    it('keeps a control shown wherever its media query says it has nowhere else to go', async () => {
        vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(min-width: 1024px)' }));
        const row = header();
        row.querySelector('[data-testid="upload"]').dataset.headerFitAlways = '(min-width: 1024px)';
        layOut(row, 260);

        await load('header-fit');

        expect(shown(row, 'upload')).toBe(true);
        expect(shown(row, 'language')).toBe(false);
    });

    it('puts controls away while the desktop search is narrower than it asks, without shrinking the brand for it', async () => {
        const row = header({ search: '<input data-header-fit-search="320" data-testid="search">' });
        const search = row.querySelector('[data-testid="search"]');
        Object.defineProperty(search, 'offsetWidth', { configurable: true, get: () => 1 });
        search.getBoundingClientRect = () => {
            const controls = [...row.querySelectorAll('[data-width]')].filter((control) => control.style.display !== 'none');

            return { width: 600 - 180 - controls.reduce((sum, control) => sum + Number(control.dataset.width), 0) };
        };
        layOut(row, 600);

        await load('header-fit');

        // The search asks for 320 of the 420 px the brand leaves: the upload (60) and the language's full name (80, its
        // short form 30) give way.
        expect(shown(row, 'upload')).toBe(false);
        expect(shown(row, 'language')).toBe(false);
        expect(shown(row, 'theme')).toBe(true);
        expect(row.querySelector('a').style.fontSize).toBe('30px');
    });

    it('fits the row again, from the brand’s full size with every control shown, when a page comes in', async () => {
        const row = header();
        const layout = layOut(row, 100);
        await load('header-fit');

        layout.setWidth(400);
        document.dispatchEvent(new Event('livewire:navigated'));

        expect(shown(row, 'upload')).toBe(true);
        expect(row.querySelector('a').style.fontSize).toBe('30px');
        expect(row.dataset.headerFitted).toBe('400');
    });

    it('fits it again once Alpine has started', async () => {
        const row = header();
        const layout = layOut(row, 100);
        await load('header-fit');

        layout.setWidth(400);
        document.dispatchEvent(new Event('alpine:initialized'));

        expect(row.dataset.headerFitted).toBe('400');
    });

    it('fits it again when its width changes', async () => {
        const observers = [];
        vi.stubGlobal('ResizeObserver', class {
            constructor(callback) {
                this.callback = callback;
                this.observed = [];
                observers.push(this);
            }

            observe(element) {
                this.observed.push(element);
            }

            unobserve() {}
        });
        const row = header();
        const layout = layOut(row, 100);
        await load('header-fit');

        layout.setWidth(400);
        observers[0].callback();

        expect(observers[0].observed).toEqual([row]);
        expect(row.dataset.headerFitted).toBe('400');
    });

    it('fits it again once the fonts are in', async () => {
        let fontsIn;
        override(document, 'fonts', { ready: new Promise((resolve) => (fontsIn = resolve)), addEventListener: vi.fn() });
        const row = header();
        const layout = layOut(row, 100);
        await load('header-fit');

        layout.setWidth(400);
        fontsIn();
        await document.fonts.ready;

        expect(row.dataset.headerFitted).toBe('400');
        expect(document.fonts.addEventListener).toHaveBeenCalledWith('loadingdone', expect.any(Function));
    });

    it('only fits the row when run again by a page wire:navigate brought, its listeners already set', async () => {
        const row = header();
        layOut(row, 400);
        await load('header-fit');
        const fit = vi.fn();
        window.rgFitHeader = fit;
        const listening = vi.spyOn(document, 'addEventListener');

        await load('header-fit');

        expect(fit).toHaveBeenCalledTimes(1);
        expect(listening).not.toHaveBeenCalled();
    });

    it('tells the drawer whether a brand’s whole name is drawn', async () => {
        const row = header();
        const layout = layOut(row, 400);
        await load('header-fit');
        const name = row.querySelector('[data-header-fit-brand]');

        expect(window.rgBrandDrawnWhole(name)).toBe(true);

        layout.setWidth(100);
        expect(window.rgBrandDrawnWhole(name)).toBe(false);
    });

    it('asks nothing of a page without the header', async () => {
        await expect(load('header-fit')).resolves.toBeDefined();
        expect(typeof window.rgFitHeader).toBe('function');
    });
});
