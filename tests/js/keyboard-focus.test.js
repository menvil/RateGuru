import { beforeEach, describe, expect, it } from 'vitest';
import { load } from './support.js';

const root = document.documentElement;

describe('keyboard-focus', () => {
    beforeEach(async () => {
        await load('keyboard-focus');
    });

    it('marks the page as gone over with the keyboard from the first Tab', () => {
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab' }));

        expect(root.hasAttribute('data-keyboard')).toBe(true);
    });

    it('takes no other key for going over the page', () => {
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'a' }));

        expect(root.hasAttribute('data-keyboard')).toBe(false);
    });

    it('lets the mark go at the next press of a pointer', () => {
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab' }));
        document.dispatchEvent(new Event('pointerdown'));

        expect(root.hasAttribute('data-keyboard')).toBe(false);
    });

    it('hears the keyboard before the page does, even where the page stops the key', () => {
        const field = document.body.appendChild(document.createElement('input'));
        field.addEventListener('keydown', (event) => event.stopPropagation());

        field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));

        expect(root.hasAttribute('data-keyboard')).toBe(true);
    });

    it('puts the mark back on a page wire:navigate brought, whose <html> came without it', () => {
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab' }));
        root.removeAttribute('data-keyboard');

        document.dispatchEvent(new Event('livewire:navigated'));

        expect(root.hasAttribute('data-keyboard')).toBe(true);
    });

    it('leaves a page brought by wire:navigate unmarked when a pointer was last', () => {
        document.dispatchEvent(new Event('pointerdown'));

        document.dispatchEvent(new Event('livewire:navigated'));

        expect(root.hasAttribute('data-keyboard')).toBe(false);
    });
});
