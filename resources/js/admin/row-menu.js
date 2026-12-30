// Where a menu `height` tall and `width` wide goes beside its trigger's box, in a window `innerWidth` by `innerHeight`:
// under the trigger, or over it when it doesn't fit under and there is more room over. Fitting neither way, it is as
// high as the roomier side has room for, and scrolls. Right-aligned under the trigger, never past the window's left
// edge. The styles as the menu takes them.
export function menuPlacement(box, height, width, { innerWidth, innerHeight }) {
    const [under, over] = [innerHeight - 8 - box.bottom - 6, box.top - 6 - 8];
    const below = height <= under || (height > over && under >= over);
    const room = Math.floor(below ? under : over);

    return {
        maxHeight: height > room ? `${room}px` : '',
        overflowY: height > room ? 'auto' : '',
        top: below ? `${Math.round(box.bottom + 6)}px` : 'auto',
        bottom: below ? 'auto' : `${Math.round(innerHeight - box.top + 6)}px`,
        right: `${Math.max(8, Math.min(Math.round(innerWidth - box.right), innerWidth - 8 - width))}px`,
    };
}

/*
 * A row's ellipsis menu (x-admin.ui.row-menu): a menu button over a menu fixed to the window, opened on its first item
 * or its last, moved through with the arrows, Home and End, and closed by choosing an item, Escape, Tab, a click
 * outside, a scroll that moves its button or a resize.
 */
export const rowMenu = () => ({
    expanded: false,
    // Declared here, so Alpine keeps them on this menu rather than on the page's component, where every menu's would
    // take the place of the last one's: the open menu's listeners, and where its button was when it opened.
    onScroll: null,
    onResize: null,
    anchor: null,
    items() {
        return [...this.$refs.menu.querySelectorAll('[role=menuitem]')];
    },
    show(last = false) {
        this.expanded = true;
        // A scroll closes it only once its button has moved: the scroll that brought the
        // button into view is reported after it was pressed, and moves nothing.
        this.onScroll = () => this.position() !== this.anchor && this.close(false);
        this.onResize = () => this.close(false);
        window.addEventListener('scroll', this.onScroll, true);
        window.addEventListener('resize', this.onResize);

        // Shown, placed and focused at once, before anything is painted. Not x-show, which
        // shows on the next frame: the menu has to be on screen to be measured and focused.
        this.$refs.menu.hidden = false;
        this.place();
        this.reach(this.items().at(last ? -1 : 0));
    },
    // Focus itself never scrolls: the menu is fixed, but the card that scrolls sideways is its
    // ancestor. Only the menu does, to an item out of its sight.
    reach(item) {
        if (! item) {
            return;
        }

        item.focus({ preventScroll: true });
        const menu = this.$refs.menu;
        const [box, frame] = [item.getBoundingClientRect(), menu.getBoundingClientRect()];

        if (item === this.items()[0]) {
            menu.scrollTop = 0;
        } else if (box.top < frame.top) {
            menu.scrollTop -= Math.ceil(frame.top - box.top) + 6;
        } else if (box.bottom > frame.bottom) {
            menu.scrollTop += Math.ceil(box.bottom - frame.bottom) + 6;
        }
    },
    position() {
        const box = this.$refs.trigger.getBoundingClientRect();

        return `${Math.round(box.top)} ${Math.round(box.right)}`;
    },
    place() {
        const menu = this.$refs.menu;
        menu.style.maxHeight = '';

        Object.assign(menu.style, menuPlacement(this.$refs.trigger.getBoundingClientRect(), menu.offsetHeight, menu.offsetWidth, window));
        this.anchor = this.position();
    },
    close(returnFocus) {
        if (! this.expanded) {
            return;
        }

        this.expanded = false;
        this.$refs.menu.hidden = true;
        window.removeEventListener('scroll', this.onScroll, true);
        window.removeEventListener('resize', this.onResize);

        if (returnFocus) {
            this.$refs.trigger.focus();
        }
    },
    step(by) {
        const items = this.items();
        const at = items.indexOf(document.activeElement);

        this.reach(items[(at + by + items.length) % items.length]);
    },
    chose(event) {
        const item = event.target.closest('[role=menuitem]');

        if (item && item.getAttribute('aria-disabled') !== 'true') {
            this.close(true);
        }
    },
    destroy() {
        this.close(false);
    },
});
