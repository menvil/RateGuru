import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load } from './support.js';

const box = (rect) => () => ({ top: 0, bottom: 0, height: 0, ...rect });

const pointer = (type, { y = 0, id = 1, button = 0 } = {}) => new PointerEvent(type, { bubbles: true, clientY: y, pointerId: id, button });

describe('modal', () => {
    beforeEach(async () => {
        await load('modal');
    });

    describe('a dialog placed below the header', () => {
        const dialog = () => html(`
            <div>
                <div data-testid="modal-backdrop"></div>
                <div data-modal-panel><div data-modal-body></div></div>
            </div>
        `);

        const measure = (element, { frame, header, panelHeight = 600, bodyHeight = 500, padding = '12px' }) => {
            element.querySelector('[data-testid="modal-backdrop"]').getBoundingClientRect = box(frame);
            if (header) {
                html('<header data-app-header></header>').getBoundingClientRect = box(header);
            }
            Object.defineProperty(element.querySelector('[data-modal-panel]'), 'offsetHeight', { value: panelHeight });
            Object.defineProperty(element.querySelector('[data-modal-body]'), 'offsetHeight', { value: bodyHeight });
            vi.spyOn(window, 'getComputedStyle').mockReturnValue({ paddingTop: padding, paddingBottom: padding });
        };

        const room = (element) => ['--rg-modal-top', '--rg-modal-height', '--rg-modal-chrome'].map((name) => element.style.getPropertyValue(name));

        it('stands between the header’s bottom and the screen’s, told how much room that is', () => {
            const element = dialog();
            measure(element, { frame: { top: 0, height: 800 }, header: { bottom: 64 } });

            window.rgPlaceModalBelowHeader(element);

            // Its chrome: the title row and borders (600 − 500) and the body’s own padding.
            expect(room(element)).toEqual(['64px', '736px', '124px']);
        });

        it('is placed against a panel that moved, not against the screen', () => {
            const element = dialog();
            measure(element, { frame: { top: 40, height: 700 }, header: { bottom: 64 } });

            window.rgPlaceModalBelowHeader(element);

            expect(room(element).slice(0, 2)).toEqual(['24px', '676px']);
        });

        it('takes the whole frame on a page without the header', () => {
            const element = dialog();
            measure(element, { frame: { top: 0, height: 800 } });

            window.rgPlaceModalBelowHeader(element);

            expect(room(element).slice(0, 2)).toEqual(['0px', '800px']);
        });

        it('leaves alone a dialog not drawn yet, or one without its parts', () => {
            const element = dialog();
            measure(element, { frame: { top: 0, height: 0 }, header: { bottom: 64 } });

            window.rgPlaceModalBelowHeader(element);
            window.rgPlaceModalBelowHeader(html('<div></div>'));

            expect(room(element)).toEqual(['', '', '']);
        });
    });

    describe('a sheet pulled down to close', () => {
        let panel;
        let close;

        const sheet = (isSheet = true) => {
            vi.stubGlobal('matchMedia', () => ({ matches: isSheet }));
            panel = html('<div><div data-modal-grab><span>Title</span><button>Close</button></div><input></div>');
            panel.setPointerCapture = vi.fn();
            close = vi.fn();
            window.rgSheetSwipe(panel, close);
        };

        const pull = (from, by, { on = panel.querySelector('span'), end = 'pointerup' } = {}) => {
            on.dispatchEvent(pointer('pointerdown', { y: from }));
            panel.dispatchEvent(pointer('pointermove', { y: from + by }));
            const moved = panel.style.transform;
            panel.dispatchEvent(pointer(end, { y: from + by }));

            return moved;
        };

        it('follows the finger down from its title row and closes past 90 pixels', () => {
            sheet();

            const moved = pull(100, 120);

            expect(moved).toBe('translateY(120px)');
            expect(close).toHaveBeenCalled();
            expect(panel.style.transform).toBe('');
            expect(panel.setPointerCapture).toHaveBeenCalledWith(1);
        });

        it('goes back when let go before 90 pixels', () => {
            sheet();

            pull(100, 60);

            expect(close).not.toHaveBeenCalled();
            expect(panel.style.transform).toBe('');
        });

        it('moves no higher than where it stands', () => {
            sheet();

            expect(pull(100, -50)).toBe('translateY(0px)');
        });

        it('goes back when the browser takes the pull over', () => {
            sheet();

            pull(100, 200, { end: 'pointercancel' });

            expect(close).not.toHaveBeenCalled();
        });

        it.each([
            ['a button', 'button'],
            ['a field', 'input'],
        ])('is never pulled from %s', (_, selector) => {
            sheet();

            expect(pull(100, 200, { on: panel.querySelector(selector) })).toBe('');
            expect(close).not.toHaveBeenCalled();
        });

        it('is pulled only while it is a sheet', () => {
            sheet(false);

            pull(100, 200);

            expect(close).not.toHaveBeenCalled();
        });

        it('is moved by the one pointer pulling it, not a second one', () => {
            sheet();
            panel.querySelector('span').dispatchEvent(pointer('pointerdown', { y: 100, id: 1 }));

            panel.dispatchEvent(pointer('pointermove', { y: 300, id: 2 }));
            panel.dispatchEvent(pointer('pointerup', { y: 300, id: 2 }));

            expect(panel.style.transform).toBe('');
            expect(close).not.toHaveBeenCalled();
        });
    });
});
