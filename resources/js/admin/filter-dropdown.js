import { placePanel, sideShift, windowBars } from './placement.js';

/*
 * A secondary filter next to the search (x-admin.ui.filter-dropdown): a button that reads "Field: value" over a menu
 * of the values, the chosen one checked. The value is the component's own state, exposed to x-model.
 *
 * The filter passes the chosen value, and what the button shows for each value (triggers).
 */
export const filterDropdown = (config) => ({
    selected: config.selected,
    expanded: false,
    upward: false,
    triggers: config.triggers,
    items() {
        return [...this.$refs.menu.querySelectorAll('[role=menuitemradio]')];
    },
    show() {
        this.expanded = true;
        // Focused once it is drawn where it was placed: focused sooner, the window scrolls to where it is leaving.
        this.$nextTick(() => {
            this.place(this.$refs.trigger, this.$refs.menu);
            requestAnimationFrame(() => (this.items().find((item) => item.getAttribute('aria-checked') === 'true') ?? this.items()[0])?.focus());
        });
    },
    // Under the trigger, or over it, between the window's bars (placePanel); inside the window's sides too, 16 from
    // each (sideShift).
    place(trigger, panel) {
        this.upward = placePanel(trigger, panel, windowBars());

        panel.style.translate = '';
        const shift = sideShift(panel.getBoundingClientRect(), document.documentElement.clientWidth);
        panel.style.translate = shift === 0 ? '' : `${shift}px 0`;
    },
    close(returnFocus) {
        if (! this.expanded) {
            return;
        }

        this.expanded = false;

        if (returnFocus) {
            this.$refs.trigger.focus();
        }
    },
    step(by) {
        const items = this.items();
        const at = items.indexOf(document.activeElement);

        items[(at + by + items.length) % items.length]?.focus();
    },
    pick(value) {
        this.selected = value;
        this.close(true);
    },
});
