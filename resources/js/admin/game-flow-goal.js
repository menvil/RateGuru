import { placePanel, windowBars } from './placement.js';

/*
 * The flow's goal over a game flow's canvas (filament.pages.games.flow.goal): Change opens the goals in a list under
 * it, or over it, which works from the keyboard as the kit's filter dropdown does.
 */
export const gameFlowGoal = () => ({
    open: false,
    upward: false,
    // Under the trigger, or over it, between the window's bars, as the filter menu (placePanel).
    place(trigger, panel) {
        this.upward = placePanel(trigger, panel, windowBars());
    },
    options() {
        return [...this.$refs.menu.querySelectorAll('[role=option]')];
    },
    show() {
        this.open = true;
        // Focused once it is drawn where it was placed: focused sooner, the window scrolls to where it is leaving.
        this.$nextTick(() => {
            this.place(this.$refs.trigger, this.$refs.menu);
            requestAnimationFrame(() => (this.options().find((option) => option.getAttribute('aria-selected') === 'true') ?? this.options()[0])?.focus());
        });
    },
    close(returnFocus) {
        if (! this.open) {
            return;
        }

        this.open = false;

        if (returnFocus) {
            this.$refs.trigger.focus();
        }
    },
    step(by) {
        const options = this.options();
        const at = options.indexOf(document.activeElement);

        options[(at + by + options.length) % options.length]?.focus();
    },
});
