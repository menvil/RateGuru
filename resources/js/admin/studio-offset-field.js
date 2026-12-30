// A moment `seconds` after the post as a number of units of `perUnit` seconds each, as the field shows it: rounded to
// two places, as text.
export function offsetValue(seconds, perUnit) {
    return String(Math.round((seconds / perUnit) * 100) / 100);
}

// The moment after the post, in seconds, that `text` typed in units of `perUnit` seconds says: the whole field as a
// number — `2h` is not 2 — a comma read as a point. Null for anything else, for a moment before the post, or for one
// too large to count in whole seconds, which the server cannot take, as the comment dialog's moment refuses one.
export function typedOffset(text, perUnit) {
    const trimmed = String(text).trim().replace(',', '.');
    const number = trimmed === '' ? Number.NaN : Number(trimmed);
    const seconds = Math.round(number * perUnit);

    return number >= 0 && Number.isSafeInteger(seconds) ? seconds : null;
}

/*
 * A moment after the post as a publication's Timing tabs set it (livewire.admin.studio-plan-offset-field): a number in
 * minutes, hours or days, saved as soon as it changes. The units are one radio group: one tab stop, the arrows, Home
 * and End move the choice.
 *
 * The field passes the moment it has in seconds, the unit it is shown in, the units (their seconds, by name) and
 * `save`, which saves a new moment — a promise it returns is waited for before the field shows the moment it has.
 */
export const studioOffsetField = (config) => ({
    seconds: config.seconds,
    unit: config.unit,
    units: config.units,
    get value() {
        return offsetValue(this.seconds, this.units[this.unit]);
    },
    commit(input) {
        const seconds = typedOffset(input.value, this.units[this.unit]);

        // Anything but a new moment: the field goes back to the moment it has.
        if (seconds === null || seconds === this.seconds) {
            input.value = this.value;

            return;
        }

        // Saved or not, the field shows the moment the plan has.
        Promise.resolve(config.save(seconds)).then(() => {
            input.value = this.value;
        }, () => {
            input.value = this.value;
        });
    },
    move(by) {
        const order = Object.keys(this.units);
        const at = Math.max(0, order.indexOf(this.unit));

        this.choose(order[(at + by + order.length) % order.length]);
    },
    choose(unit) {
        this.unit = unit;
        this.$nextTick(() => this.$root.querySelector('[role=radio][aria-checked=true]')?.focus());
    },
});
