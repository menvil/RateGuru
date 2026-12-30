import { describe, expect, it } from 'vitest';
import { gameFrameTheme, openedTheme } from '../../../resources/js/admin/game-frame-theme.js';
import { component, html } from '../support.js';

// An editor pane's frame holding the game's page, its root as the page drew it.
const frameWith = (theme) => {
    const root = html(`<div${theme === undefined ? '' : ` data-theme="${theme}"`}></div>`);

    return { root, frame: { contentDocument: { documentElement: root } } };
};

describe('the theme of a game’s page in an editor pane’s frame', () => {
    it.each([
        ['dark', 'dark'],
        ['light', 'light'],
        ['sepia', 'light'],
        [undefined, 'light'],
    ])('reads a page opened as %s as %s', (theme, opened) => {
        expect(openedTheme(theme)).toBe(opened);
    });

    it('shows the page in the theme it opened in until one is chosen', () => {
        const { root, frame } = frameWith('dark');
        const pane = component(gameFrameTheme(), { $refs: { frame } });

        pane.apply();

        expect([pane.theme, root.dataset.theme]).toEqual(['dark', 'dark']);
    });

    it('keeps the theme chosen from one step to the next', () => {
        const pane = component(gameFrameTheme(), { $refs: { frame: frameWith('dark').frame } });
        pane.apply();
        pane.theme = 'light';
        const next = frameWith('dark');
        pane.$refs.frame = next.frame;

        pane.apply();

        expect(next.root.dataset.theme).toBe('light');
    });

    it('waits for a frame with a page in it', () => {
        const pane = component(gameFrameTheme(), { $refs: {} });
        pane.apply();

        pane.$refs.frame = { contentDocument: null };
        pane.apply();

        expect(pane.theme).toBeNull();
    });
});
