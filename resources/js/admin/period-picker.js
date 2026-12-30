import { panelRoom } from './filter-dropdown.js';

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
    // Under the trigger, or over it when the room under it is too short and the room over it longer; never taller than
    // the room it opens into, scrolling inside instead, whatever it comes to hold while open — as the filter menu.
    place(trigger, panel) {
        const box = trigger.getBoundingClientRect();
        const bars = {
            ceiling: Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom)),
            floor: Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top)),
        };

        panel.style.maxHeight = '';
        // Its own most height, where its stylesheet sets one.
        const most = parseFloat(getComputedStyle(panel).maxHeight) || Infinity;
        const { upward, maxHeight } = panelRoom(box, bars, panel.offsetHeight, most);
        this.upward = upward;
        panel.style.maxHeight = `${maxHeight}px`;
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
