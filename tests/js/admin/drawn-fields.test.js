import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, later, load, settle } from '../support.js';

describe('a field that shows what the server drew', () => {
    let fields;
    let hooks;
    let root;
    let input;

    // The server's answer drawn: the field's attribute as Livewire's morph leaves it, and the page told of it.
    const redraw = (value) => {
        input.setAttribute('value', value);
        hooks.morphed({ el: root });
    };
    const type = (value) => {
        input.focus();
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const commit = () => input.dispatchEvent(new Event('change', { bubbles: true }));

    beforeEach(async () => {
        hooks = {};
        window.Livewire = { hook: (name, callback) => { hooks[name] = callback; } };
        fields = await load('admin/drawn-fields');
        fields.watchDrawnFields();
        root = html('<div><input value="2" data-rg-drawn><input value="7" class="other"></div>');
        input = root.querySelector('[data-rg-drawn]');
    });

    it('shows a count the buttons beside it changed, typed in before or not', async () => {
        type('3');
        commit();
        await fields.sent(input, Promise.resolve());
        redraw('3');
        redraw('4');

        expect(input.value).toBe('4');
    });

    it('leaves text still being typed, until the field is left', () => {
        type('12');
        redraw('5');

        expect(input.value).toBe('12');

        input.dispatchEvent(new Event('focusout', { bubbles: true }));

        expect(input.value).toBe('5');
    });

    it('leaves the number just sent as the field is left', async () => {
        const answer = later();

        type('3');
        commit();
        fields.sent(input, answer.promise);
        input.dispatchEvent(new Event('focusout', { bubbles: true }));

        expect(input.value).toBe('3');

        redraw('3');
        answer.resolve();
        await settle();

        expect(input.value).toBe('3');
    });

    it('keeps a value on its way through the answers to earlier ones, and shows what the last one left', async () => {
        const answers = [later(), later()];

        type('3');
        commit();
        fields.sent(input, answers[0].promise);
        type('4');
        commit();
        fields.sent(input, answers[1].promise);

        redraw('3');
        answers[0].resolve();
        await settle();
        expect(input.value).toBe('4');

        redraw('4');
        answers[1].resolve();
        await settle();
        expect(input.value).toBe('4');
    });

    it('goes back to what the server has when a value was not taken, or its request failed', async () => {
        type('99');
        commit();
        await fields.sent(input, Promise.resolve());
        expect(input.value).toBe('2');

        type('98');
        commit();
        await fields.sent(input, Promise.reject(new Error('offline')));
        expect(input.value).toBe('2');
    });

    it('keeps the number of a field just entered selected, for the next one to replace it', () => {
        input.value = '1';
        input.focus();
        input.select();
        redraw('14');

        expect(input.value).toBe('14');
        expect([input.selectionStart, input.selectionEnd]).toEqual([0, 2]);

        // Where the caret was put by hand, nothing is selected.
        input.setSelectionRange(2, 2);
        redraw('156');

        expect([input.selectionStart, input.selectionEnd]).toEqual([3, 3]);
    });

    it('tells the field of the number it shows now, typed in before or not, and of none over text still being typed', () => {
        const told = [];
        input.addEventListener('rg-drawn', () => told.push(input.value));

        redraw('5');
        input.value = '9';
        redraw('6');
        type('12');
        redraw('7');

        expect(told).toEqual(['5', '6']);
    });

    it('reaches a field its component draws elsewhere on the page', () => {
        input.value = '3';
        input.setAttribute('value', '4');
        hooks.morphed({ el: html('<div></div>') });

        expect(input.value).toBe('4');
    });

    it('touches no other field', () => {
        const other = root.querySelector('.other');

        other.value = 'typed';
        redraw('5');

        expect(other.value).toBe('typed');
    });

    it('watches from Livewire’s start when the script runs before it', async () => {
        delete window.Livewire;
        const again = await load('admin/drawn-fields');
        const hook = vi.fn();

        again.watchDrawnFields();
        window.Livewire = { hook };
        document.dispatchEvent(new Event('livewire:init'));

        expect(hook).toHaveBeenCalledWith('morphed', expect.any(Function));
    });
});
