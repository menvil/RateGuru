// Whether `text` is a whole number as the stepper takes one: digits, with a minus before them at most, spaces around
// them allowed. Anything else — the field emptied, a sign alone — is not.
export function isWhole(text) {
    return /^-?\d+$/.test(String(text).trim());
}

// The number a step `by` from `text` comes to: from the whole number the text starts with, or from `min` (0 without
// one) where it starts with none, never under `min` nor over `max` where they are set (null where they are not).
export function steppedValue(text, by, min, max) {
    const current = Number.parseInt(text, 10);
    let next = (Number.isNaN(current) ? (min ?? 0) : current) + by;

    if (min !== null) {
        next = Math.max(min, next);
    }

    if (max !== null) {
        next = Math.min(max, next);
    }

    return next;
}

/*
 * The number stepper (x-admin.ui.number-stepper): a whole number typed straight in, or stepped with its minus and plus
 * and the arrow keys. A step starts from what the field holds, stays within min and max, and tells the input it
 * changed, so wire:model or x-model sees a step as it sees typing. The field's own listeners keep anything but a whole
 * number from wire:model, and give the field its last number back when it is left without one.
 *
 * The stepper passes its min and max.
 */
export const numberStepper = (config) => ({
    min: config.min,
    max: config.max,
    // Focused by a click: the click's mouseup would put the caret
    // in and lose the selection focusing made, so that one is held.
    justFocused: false,
    // The last whole number the field held, as wire:model last saw it.
    kept: null,
    // The value a change last reported, for a listener that hears
    // only changes and never the input events kept follows.
    committed: null,
    whole(text) {
        return isWhole(text);
    },
    restore(input) {
        input.value = this.kept ?? input.defaultValue;
    },
    step(by) {
        const input = this.$refs.input;

        input.value = String(steppedValue(input.value, by, this.min, this.max));
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    },
});
