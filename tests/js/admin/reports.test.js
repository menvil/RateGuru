import { describe, expect, it, vi } from 'vitest';
import { keyStepsReports, reports } from '../../../resources/js/admin/reports.js';
import { component, html } from '../support.js';

// The window, wide enough for the chain to dock or not, what listens for it to change, and what it tells them when
// it does.
function windowOf(wide) {
    const listeners = [];
    const query = {
        matches: wide,
        addEventListener: (type, listener) => listeners.push([type, listener]),
        removeEventListener: (type, listener) => {
            const index = listeners.findIndex(([one, added]) => one === type && added === listener);

            index !== -1 && listeners.splice(index, 1);
        },
    };
    const matchMedia = vi.fn(() => query);
    vi.stubGlobal('matchMedia', matchMedia);

    return { matchMedia, listeners, change: (matches) => listeners.forEach(([type, listener]) => type === 'change' && listener({ matches })) };
}

function screen() {
    const $wire = { step: vi.fn() };
    const data = component(reports(), { $wire });
    data.init();

    return { data, $wire };
}

const key = (target, modifiers = {}) => ({ target, metaKey: false, ctrlKey: false, altKey: false, ...modifiers });

describe('Reports', () => {
    it.each([
        [{}, false, true],
        [{ inField: true }, false, false],
        [{ metaKey: true }, false, false],
        [{ ctrlKey: true }, false, false],
        [{ altKey: true }, false, false],
        [{}, true, false],
    ])('steps with J or K pressed with %o, a dialog open %s: %s', (pressed, dialogOpen, steps) => {
        expect(keyStepsReports({ inField: false, metaKey: false, ctrlKey: false, altKey: false, ...pressed }, dialogOpen)).toBe(steps);
    });

    it('docks the chain beside the list while the main column is wide enough, as the window changes', () => {
        const media = windowOf(true);
        const { data } = screen();

        expect(media.matchMedia).toHaveBeenCalledWith('(min-width: 1348px), (min-width: 1116px) and (max-width: 1279px)');
        expect(data.wide).toBe(true);

        media.change(false);
        expect(data.wide).toBe(false);
    });

    it('listens to the window no more once the screen is gone', () => {
        const media = windowOf(false);
        const { data } = screen();
        expect(media.listeners).toHaveLength(1);

        media.change(true);
        expect(data.wide).toBe(true);

        data.destroy();
        media.change(false);

        expect(media.listeners).toEqual([]);
        expect(data.wide).toBe(true);
    });

    it('steps to the next or the previous report from anywhere on the page', () => {
        windowOf(false);
        const { data, $wire } = screen();

        data.step(key(html('<div><button></button></div>').firstElementChild), 1);

        expect($wire.step).toHaveBeenCalledWith(1);
    });

    it.each([
        ['typed in a field', () => key(html('<label><input></label>').firstElementChild)],
        ['typed in an editor', () => key(html('<div contenteditable="true"><p></p></div>').firstElementChild)],
        ['with a modifier', () => key(document.body, { metaKey: true })],
    ])('leaves J and K %s alone', (_, pressed) => {
        windowOf(false);
        const { data, $wire } = screen();

        data.step(pressed(), -1);

        expect($wire.step).not.toHaveBeenCalled();
    });

    it('leaves them alone while a dialog is open', () => {
        windowOf(false);
        html('<div class="rg-admin-dialog"></div>');
        const { data, $wire } = screen();

        data.step(key(document.body), 1);

        expect($wire.step).not.toHaveBeenCalled();
    });
});
