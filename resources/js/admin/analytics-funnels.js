// What finds a control again once the list or the screen it is in is drawn anew: the checked radio of the radio group
// it is in, by the group's id (`groupId`, null when it is in none), or else the control by its own `id` — '' for a
// control without one.
export function focusSelector(groupId, id) {
    return groupId !== null ? `#${groupId} [aria-checked=true]` : (id && `#${id}`);
}

/*
 * Analytics → Funnels (filament.pages.analytics.funnels): the list of funnels, or the one opened from it, is another
 * Livewire component for each period, list or screen, so the control that asked for it is drawn anew with it. This
 * remembers the control focused, and gives the focus back to it once the new one is drawn — or, where it is no more,
 * to what the `otherwise` selector finds in the new one: what it led to.
 */
export const analyticsFunnels = () => ({
    focused: '',
    remember(control) {
        const choice = control.closest('[role=radiogroup][id]');

        this.focused = focusSelector(choice ? choice.id : null, control.id);
    },
    restore(drawn, otherwise = null) {
        this.$nextTick(() => {
            if (document.activeElement === document.body && this.focused) {
                (drawn.querySelector(this.focused) ?? (otherwise && drawn.querySelector(otherwise)))?.focus({ preventScroll: true });
            }
        });
    },
});
