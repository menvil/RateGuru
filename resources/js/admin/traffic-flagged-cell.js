import { windowBars } from './placement.js';

// Where a card `height` tall and `width` wide goes beside a figure's box, fixed to a window `innerWidth` wide: under
// the figure, or over it where there is no room under — on the roomier side where neither has room — kept between the
// window's bars (`ceiling`, `floor`), its right edge on the figure's, and never past either side of the window.
export function tipPlace(cell, height, width, { ceiling, floor }, innerWidth) {
    const under = floor - 8 - (cell.bottom + 6);
    const over = cell.top - 6 - (ceiling + 8);
    const below = height <= under || (height > over && under >= over);
    const top = below ? cell.bottom + 6 : cell.top - 6 - height;

    return {
        top: `${Math.round(Math.max(ceiling + 8, Math.min(top, floor - 8 - height)))}px`,
        left: `${Math.round(Math.min(innerWidth - width - 8, Math.max(8, cell.right - width)))}px`,
    };
}

/*
 * A Sites & zones row's share of flagged visits (filament.pages.traffic-sources.flagged-cell): the card naming the
 * signs, open while a mouse points at the figure or the card — a moment's grace on leaving either — or while the
 * figure has the focus, and closed by Escape, a tap elsewhere or the figure moving. The card is teleported to the body
 * and fixed to the window; only the open one listens for scrolling.
 */
export const trafficFlaggedCell = () => ({
    id: null,
    hovered: false,
    focused: false,
    leaving: null,
    at: null,
    // Declared here, so Alpine keeps it on this cell rather than on the page's component, every cell's in turn.
    onMove: null,
    get open() {
        return this.hovered || this.focused;
    },
    init() {
        this.id = this.$id('flag-tip');
        this.onMove = () => this.anchor() !== this.at && this.dismiss();
        this.$watch('open', (open) => open ? this.listen() : this.unlisten());
    },
    destroy() {
        this.unlisten();
        clearTimeout(this.leaving);
    },
    point() {
        clearTimeout(this.leaving);
        this.hovered = true;
    },
    unpoint() {
        clearTimeout(this.leaving);
        this.leaving = setTimeout(() => this.hovered = false, 150);
    },
    anchor() {
        const box = this.$el.getBoundingClientRect();

        return `${Math.round(box.top)} ${Math.round(box.right)}`;
    },
    listen() {
        this.at = this.anchor();
        window.addEventListener('scroll', this.onMove, true);
        window.addEventListener('resize', this.onMove);
        this.$nextTick(() => this.place());
    },
    unlisten() {
        window.removeEventListener('scroll', this.onMove, true);
        window.removeEventListener('resize', this.onMove);
    },
    dismiss() {
        clearTimeout(this.leaving);
        this.hovered = false;
        this.focused && this.$el.blur();
    },
    place() {
        const tip = document.getElementById(this.id);
        const cell = this.$el.getBoundingClientRect();

        Object.assign(tip.style, tipPlace(cell, tip.offsetHeight, tip.offsetWidth, windowBars(), window.innerWidth));
    },
});
