// Whether a panel `height` tall opens over its trigger's box rather than under it — when the room under it is too
// short and the room over it longer, between the window's bars (`ceiling`, `floor`) — and the most it may be tall in
// the room it opens into: never more than `most`, its stylesheet's own.
export function panelRoom(box, { ceiling, floor }, height, most) {
    const below = floor - box.bottom - 16;
    const above = box.top - ceiling - 16;
    const upward = height > below && above > below;

    return { upward, maxHeight: Math.max(0, Math.min(most, upward ? above : below)) };
}

// How far a panel whose sides are `left` and `right` moves along to be whole inside a window `width` wide, 16 from each
// side: left by as far as it passes the right one, never past the left one, and right as far as a panel opening
// leftwards passes the left one.
export const sideShift = ({ left, right }, width) => Math.max(16 - left, Math.min(0, width - 16 - right));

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
    // Under the trigger, or over it when the room under it is too short and the room over it longer; never taller than
    // the room it opens into, scrolling inside instead, whatever it comes to hold while open. Inside the window's sides
    // too, 16 from each (sideShift).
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
