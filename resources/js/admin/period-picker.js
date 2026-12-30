import { placePanel, windowBars } from './placement.js';

/*
 * The period picker of the report pages (filament.pages.elements.period-picker): a trigger opening one panel with the
 * page's presets beside the date range field drawn in place. A range is taken the moment its last day is clicked, and
 * sent to the page's applyRange; Escape or a click outside leave the period as it was, and drop a start picked without
 * an end.
 */
export const periodPicker = () => ({
    open: false,
    upward: false,
    show() {
        this.open = true;
        this.$nextTick(() => this.place(this.$refs.trigger, this.$refs.panel));
    },
    // Under the trigger, or over it, between the window's bars, as the filter menu (placePanel).
    place(trigger, panel) {
        this.upward = placePanel(trigger, panel, windowBars());
    },
    close(returnFocus) {
        if (! this.open) {
            return;
        }

        this.open = false;
        // A start picked without an end is dropped, wherever the focus was: the calendar hears only its own Escape.
        window.Alpine.$data(this.$root.querySelector('.rg-admin-date-range')).reset();

        if (returnFocus) {
            this.$refs.trigger.focus();
        }
    },
    takeRange(range) {
        this.open = false;
        this.$wire.applyRange(range.from, range.to);
    },
});
