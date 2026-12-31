// The value a step `by` from `current` comes to along `values`, round from the last to the first and back; from the
// first where `current` is none of them.
export function steppedChoice(values, current, by) {
    const at = Math.max(0, values.indexOf(current));

    return values[(at + by + values.length) % values.length];
}

/*
 * A radio group of the kit's — the segmented control (x-admin.ui.segmented) and the radio cards
 * (x-admin.ui.radio-cards): one value chosen, the component's own state exposed to x-model and wire:model
 * (x-modelable). The arrow keys, Home and End move the choice, and the focus with it.
 *
 * The group passes the value chosen and every value, in order.
 */
export const radioGroup = (config) => ({
    selected: config.selected,
    values: config.values,
    move(by) {
        this.choose(steppedChoice(this.values, this.selected, by));
    },
    choose(value) {
        this.selected = value;
        this.$nextTick(() => this.$root.querySelector('[aria-checked=true]')?.focus());
    },
});
