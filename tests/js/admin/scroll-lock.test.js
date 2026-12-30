import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load, override, stubAlpine } from '../support.js';

const root = document.documentElement;
const locked = () => root.classList.contains('rg-admin-scroll-locked');

describe('the lock under the admin’s dialogs and drawers', () => {
    let lock;
    let alpine;

    beforeEach(async () => {
        lock = await load('admin/scroll-lock');
        alpine = stubAlpine();
        lock.registerScrollLock(window.Alpine);
        override(root, 'clientWidth', 1009);
    });

    // An overlay drawn with x-admin-scroll-lock="…": its expression's value as the test sets it, run again as Alpine
    // runs the directive's effect when it changes, and its clean-up when Alpine takes the overlay away.
    const overlay = (expression = '! closing', holds = true) => {
        const element = html('<div></div>');
        let value = holds;
        let effect;
        let cleanup;
        const evaluateLater = vi.fn(() => (callback) => callback(value));

        alpine.directives['admin-scroll-lock'](element, { expression }, {
            effect: (callback) => {
                effect = callback;
                callback();
            },
            evaluateLater,
            cleanup: (callback) => {
                cleanup = callback;
            },
        });

        return {
            element,
            evaluateLater,
            set: (next) => {
                value = next;
                effect();
            },
            leave: () => cleanup(),
        };
    };

    it('stills the page while an overlay holds it, keeping the scrollbar’s room', () => {
        overlay();

        expect(locked()).toBe(true);
        expect(root.style.getPropertyValue('--rg-admin-scrollbar-width')).toBe('15px');
    });

    it('holds it always for an overlay with no expression', () => {
        const { evaluateLater } = overlay('');

        expect(evaluateLater).toHaveBeenCalledWith('true');
        expect(locked()).toBe(true);
    });

    it('lets the page scroll again once the last overlay over it has gone, whichever goes first', () => {
        const drawer = overlay();
        const confirmation = overlay();

        drawer.leave();
        expect(locked()).toBe(true);

        confirmation.leave();
        expect(locked()).toBe(false);
        expect(root.style.getPropertyValue('--rg-admin-scrollbar-width')).toBe('');
    });

    it('lets go while an overlay is closing, and holds again when it opens', () => {
        const drawer = overlay();

        drawer.set(false);
        expect(locked()).toBe(false);

        drawer.set(true);
        expect(locked()).toBe(true);
    });

    it('takes no scrollbar for less than nothing', () => {
        override(root, 'clientWidth', 2000);

        overlay();

        expect(root.style.getPropertyValue('--rg-admin-scrollbar-width')).toBe('0px');
    });

    it('is registered as a directive that skips Alpine’s clones', () => {
        const skip = vi.fn((handler) => handler);
        window.Alpine.skipDuringClone = skip;

        lock.registerScrollLock(window.Alpine);

        expect(skip).toHaveBeenCalledWith(expect.any(Function));
    });

    describe('an overlay whose clean-up never ran', () => {
        it('holds nothing once the server’s answer has taken it away', () => {
            const morphed = [];
            window.Livewire = { hook: vi.fn((name, callback) => morphed.push([name, callback])) };
            lock.watchScrollLock();
            const drawer = overlay();

            drawer.element.remove();
            morphed.forEach(([name, callback]) => name === 'morphed' && callback());

            expect(locked()).toBe(false);
        });

        it('is checked from when Livewire starts, where it starts after the lock', () => {
            const hook = vi.fn();
            lock.watchScrollLock();
            const drawer = overlay();

            window.Livewire = { hook };
            document.dispatchEvent(new Event('livewire:init'));

            expect(hook).toHaveBeenCalledWith('morphed', expect.any(Function));

            drawer.element.remove();
            hook.mock.calls[0][1]();

            expect(locked()).toBe(false);
        });

        it('holds nothing once a page wire:navigate brings in is in', () => {
            window.Livewire = { hook: vi.fn() };
            lock.watchScrollLock();
            const drawer = overlay();

            drawer.element.remove();
            document.dispatchEvent(new Event('livewire:navigated'));

            expect(locked()).toBe(false);
        });

        it('leaves the lock with an overlay still on the page', () => {
            window.Livewire = { hook: vi.fn() };
            lock.watchScrollLock();
            overlay();

            document.dispatchEvent(new Event('livewire:navigated'));

            expect(locked()).toBe(true);
        });
    });
});
