// Whether a J or a K pressed steps through the reports: never typed in a field (`inField`) — it is the field's — nor
// with a modifier, nor while a dialog is open.
export function keyStepsReports({ inField, metaKey, ctrlKey, altKey }, dialogOpen) {
    return ! (inField || metaKey || ctrlKey || altKey || dialogOpen);
}

/*
 * Reports (filament.pages.reports): whether the main column is wide enough for the open report's chain to dock
 * beside the list, kept as the window changes; and J and K, which step to the next and the previous report from
 * anywhere but a field or a dialog.
 */
export const reports = () => ({
    wide: false,
    query: null,
    onChange: null,
    init() {
        // The main column is the window less the sidebar: 300 from 1280, the 68 rail below.
        this.query = window.matchMedia('(min-width: 1348px), (min-width: 1116px) and (max-width: 1279px)');
        this.wide = this.query.matches;
        this.onChange = (event) => (this.wide = event.matches);
        this.query.addEventListener('change', this.onChange);
    },
    // The screen is gone — left for another page of the admin — and the window's changes are nothing to it now.
    destroy() {
        this.query.removeEventListener('change', this.onChange);
    },
    step(event, direction) {
        const pressed = {
            inField: event.target.closest('input, textarea, select, [contenteditable]') !== null,
            metaKey: event.metaKey,
            ctrlKey: event.ctrlKey,
            altKey: event.altKey,
        };

        if (! keyStepsReports(pressed, document.querySelector('.rg-admin-dialog') !== null)) {
            return;
        }

        this.$wire.step(direction);
    },
});
