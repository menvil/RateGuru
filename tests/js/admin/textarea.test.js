import { describe, expect, it } from 'vitest';
import { textarea } from '../../../resources/js/admin/textarea.js';
import { component, html } from '../support.js';

describe('a textarea of the kit’s', () => {
    it('starts from the text it was drawn with, its length and its limit', () => {
        const field = component(textarea({ length: 3, limit: 160, current: 'Hi!' }));

        expect([field.length, field.limit, field.current]).toEqual([3, 160, 'Hi!']);
    });

    it('puts a preset in the field as if it were typed, and focuses it', () => {
        const root = html('<div><div><button type="button" class="rg-admin-preset">Spam</button></div><textarea></textarea></div>');
        const chip = root.querySelector('button');
        const input = root.querySelector('textarea');
        const typed = [];
        input.addEventListener('input', (event) => typed.push([event.bubbles, input.value]));
        // As Alpine calls it from the chip's x-on:click: $el is the chip, $root the field's root.
        const field = component(textarea({ length: 0, limit: 160, current: '' }), { $el: chip, $root: root });

        field.choose('Thanks for voting');

        expect(input.value).toBe('Thanks for voting');
        expect(typed).toEqual([[true, 'Thanks for voting']]);
        expect(document.activeElement).toBe(input);
    });
});
