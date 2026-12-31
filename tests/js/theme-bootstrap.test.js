import { beforeEach, describe, expect, it, vi } from 'vitest';
import { load } from './support.js';

const KEY = 'rateguru.theme.preference';
const root = document.documentElement;

// The operating system's theme, and what follows its changes.
const systemTheme = (dark) => {
    const followers = [];
    const media = { matches: dark, addEventListener: (type, follower) => followers.push(follower) };
    vi.stubGlobal('matchMedia', vi.fn(() => media));

    return (nowDark) => followers.forEach((follower) => follower({ matches: nowDark }));
};

describe('theme-bootstrap', () => {
    beforeEach(() => {
        systemTheme(false);
    });

    it('shows the theme this browser kept', async () => {
        localStorage.setItem(KEY, 'light');
        root.dataset.themePreference = 'dark';

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe('light');
        expect(root.dataset.themePreference).toBe('light');
    });

    it('shows the page’s own preference where the browser kept none', async () => {
        root.dataset.themePreference = 'dark';

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe('dark');
    });

    it.each([
        [true, 'dark'],
        [false, 'light'],
    ])('follows the system for System (dark: %s)', async (dark, theme) => {
        systemTheme(dark);
        localStorage.setItem(KEY, 'system');

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe(theme);
        expect(root.dataset.themePreference).toBe('system');
    });

    it('takes System where nothing names a preference', async () => {
        systemTheme(true);

        await load('theme-bootstrap');

        expect(root.dataset.themePreference).toBe('system');
        expect(root.dataset.theme).toBe('dark');
    });

    it('lets a choice saved to the signed-in account win over the browser’s, and keeps it', async () => {
        localStorage.setItem(KEY, 'light');
        root.dataset.themeSource = 'user';
        root.dataset.themePreference = 'dark';

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe('dark');
        expect(localStorage.getItem(KEY)).toBe('dark');
    });

    it('keeps nothing for a guest: the browser’s own choice stays as it was', async () => {
        root.dataset.themePreference = 'dark';

        await load('theme-bootstrap');

        expect(localStorage.getItem(KEY)).toBeNull();
    });

    it('draws a preference it does not know dark', async () => {
        localStorage.setItem(KEY, 'solarized');

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe('dark');
    });

    it('works where the browser keeps no storage', async () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new DOMException('Private', 'SecurityError');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new DOMException('Private', 'SecurityError');
        });
        root.dataset.themeSource = 'user';
        root.dataset.themePreference = 'light';

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe('light');
    });

    it('draws System light in a browser that cannot tell the system’s theme', async () => {
        vi.stubGlobal('matchMedia', undefined);

        await load('theme-bootstrap');

        expect(root.dataset.theme).toBe('light');
    });

    it('follows the system’s theme as it changes while System is chosen, and tells the theme buttons', async () => {
        const turn = systemTheme(false);
        const applied = vi.fn();
        window.addEventListener('rg-theme-applied', applied);
        await load('theme-bootstrap');

        turn(true);

        expect(root.dataset.theme).toBe('dark');
        expect(applied).toHaveBeenCalledTimes(1);
    });

    it('leaves a chosen theme alone when the system’s changes', async () => {
        const turn = systemTheme(false);
        localStorage.setItem(KEY, 'light');
        await load('theme-bootstrap');

        turn(true);

        expect(root.dataset.theme).toBe('light');
    });

    it('follows the system from the moment System is chosen later on the page', async () => {
        const turn = systemTheme(false);
        localStorage.setItem(KEY, 'light');
        await load('theme-bootstrap');

        root.dataset.themePreference = 'system';
        turn(true);

        expect(root.dataset.theme).toBe('dark');
    });
});
