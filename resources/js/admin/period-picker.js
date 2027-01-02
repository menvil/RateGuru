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
        this.fitCalendar();
        this.open = true;
        this.$nextTick(() => this.place(this.$refs.trigger, this.$refs.panel));
    },
    // The calendar's months fitted to the room the panel gives it now, before the panel shows a day. A window widened
    // or narrowed while the panel was closed would otherwise open on the months that fitted before and change them a
    // frame later, under a click. The panel is drawn for the measure and hidden again in the same task: nothing of it
    // is painted.
    fitCalendar() {
        const panel = this.$refs.panel;
        const field = panel.querySelector('.rg-admin-date-range');
        const display = panel.style.display;

        panel.style.display = '';
        const room = field.clientWidth;
        panel.style.display = display;

        window.Alpine.$data(field).fit(room);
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
