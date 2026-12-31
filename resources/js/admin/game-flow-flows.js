import { placePanel, windowBars } from './placement.js';

// Whether a flow whose name and steps read `text` is listed by the search `query`: every flow is while it is blank.
export function flowListed(text, query) {
    const needle = query.trim().toLowerCase();

    return needle === '' || text.toLowerCase().includes(needle);
}

/*
 * The menu that switches between a game's flows (filament.pages.games.flow.flows): a search over their names and
 * steps, the active ones, the archived ones folded away. Its panel opens under its trigger, or over it, as the filter
 * menu's (placePanel).
 */
export const gameFlowFlows = () => ({
    open: false,
    archived: false,
    query: '',
    upward: false,
    shows(text) {
        return flowListed(text, this.query);
    },
    place(trigger, panel) {
        this.upward = placePanel(trigger, panel, windowBars());
    },
});
