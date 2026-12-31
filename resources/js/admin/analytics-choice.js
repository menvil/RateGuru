// Which of `count` radios a key moves the choice to from the checked one, `at`: 'first', 'last', or a step (1 or -1)
// round from the last to the first and back.
export function radioTarget(to, at, count) {
    return to === 'first' ? 0 : (to === 'last' ? count - 1 : (at + to + count) % count);
}

/*
 * A radio group on an Analytics tab whose choice is the page's — Retention's cohorts (filament.pages.analytics.retention)
 * and Site engagement's two sources (filament.pages.analytics.engagement): one tab stop, and the arrows, Home and End
 * choose, as every radio group here, by setting the page's property; the page draws the choice.
 *
 * The group passes the name of the property it sets.
 */
export const analyticsChoice = (property) => ({
    move(to) {
        const radios = [...this.$el.querySelectorAll('[role=radio]')];
        const at = Math.max(0, radios.findIndex((radio) => radio.getAttribute('aria-checked') === 'true'));
        const next = radios[radioTarget(to, at, radios.length)];

        if (next.getAttribute('aria-checked') === 'true') {
            return;
        }

        // The focus follows the choice once it is drawn — unless it went elsewhere meanwhile.
        this.$wire.$set(property, next.dataset.value).then(() => {
            if (this.$el.contains(document.activeElement) || document.activeElement === document.body) {
                this.$el.querySelector('[role=radio][aria-checked=true]')?.focus();
            }
        }, () => {});
    },
});
