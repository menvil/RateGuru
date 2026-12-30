// The bar of `count` a pointer at `clientX` points at, across the bars' box (its `left` and `width`): the whole
// column is the target, not the painted bar. Never before the first nor past the last.
export function barAt(clientX, { left, width }, count) {
    return Math.min(count - 1, Math.max(0, Math.floor((clientX - left) / width * count)));
}

// The bar of `count` an arrow key moves to by `by` from the bar `at`, or from none (null): from none, the first going
// on and the last going back. Never before the first nor past the last.
export function steppedBar(at, by, count) {
    return at === null ? (by > 0 ? 0 : count - 1) : Math.min(count - 1, Math.max(0, at + by));
}

/*
 * The chart on Analytics → Overview (filament.pages.analytics.overview): its readout says the count of the bar pointed
 * at, tapped or arrowed to — the busiest one's while none is — so the exact figure never waits on a hover a phone
 * can't do.
 *
 * The chart passes how many bars it has.
 */
export const analyticsChart = (config) => ({
    at: null,
    count: config.count,
    pick(event) {
        this.at = barAt(event.clientX, this.$refs.bars.getBoundingClientRect(), this.count);
    },
    step(by) {
        this.at = steppedBar(this.at, by, this.count);
    },
    get readout() {
        return this.at === null ? this.$refs.readout.dataset.peak : this.$refs.bars.children[this.at].dataset.title;
    },
});
