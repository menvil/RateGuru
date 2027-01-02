/*
 * A field that shows what the server drew, with no wire:model to keep it so: marked data-rg-drawn, its value given to
 * the server by its own x-on:change, through rgAdminSent().
 *
 * A browser shows a field's `value` attribute only until the field is typed in, or given a value by a script; from then
 * on it keeps its own text, whatever the server draws into the attribute. So a count typed once stayed on screen while
 * the buttons beside it changed the count, and the next step was counted from the old one. Here each such field is given
 * what was drawn once an answer from the server is drawn — never over text still being typed, nor while a value of its
 * own is on its way.
 */
const typing = new WeakSet();
// Per field, the values of its own on their way.
const sending = new WeakMap();

const isDrawn = (target) => target instanceof HTMLInputElement && target.hasAttribute('data-rg-drawn');

const show = (input) => {
    if (typing.has(input) || sending.get(input)) {
        return;
    }

    if (input.value !== input.defaultValue) {
        put(input, input.defaultValue);
    }

    // For a field that remembers the number it held (the number stepper): it is this one now. Said of a number the
    // browser took from the attribute by itself too, as it does in a field never typed in.
    input.dispatchEvent(new CustomEvent('rg-drawn'));
};

const put = (input, value) => {
    // Just entered, its number is selected for the next one to replace it: a new value would let go of the selection,
    // and the digit typed next would be added to the number.
    const selected = input === document.activeElement && input.selectionStart === 0 && input.selectionEnd === input.value.length;

    input.value = value;

    if (selected) {
        input.select();
    }
};

// A value of the field's, sent: `answer` is the promise of its saving. Once in, or refused, the field shows what the
// server has, if the value was not taken as it was typed.
export function sent(input, answer) {
    sending.set(input, (sending.get(input) ?? 0) + 1);

    const settled = () => {
        sending.set(input, sending.get(input) - 1);
        show(input);
    };

    return Promise.resolve(answer).then(settled, settled);
}

// Run once: a module runs once in a document, so a page wire:navigate brings in keeps these listeners.
export function watchDrawnFields() {
    document.addEventListener('input', ({ target }) => isDrawn(target) && typing.add(target), true);
    document.addEventListener('change', ({ target }) => isDrawn(target) && typing.delete(target), true);
    // Left, it is typed in no more: it shows what was drawn meanwhile, unless a value of its own has just been sent.
    document.addEventListener('focusout', ({ target }) => {
        if (isDrawn(target)) {
            typing.delete(target);
            show(target);
        }
    });

    // Across the page, not under the component drawn: what it teleports elsewhere is its own too.
    const watch = () => window.Livewire.hook('morphed', () => document.querySelectorAll('input[data-rg-drawn]').forEach(show));

    window.Livewire ? watch() : document.addEventListener('livewire:init', watch, { once: true });
}
