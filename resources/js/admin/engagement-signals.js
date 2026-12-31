// What a search for `query` looks for in the signals' search texts: the query trimmed and lower-cased, a typographic
// apostrophe typed as a plain one.
export function signalNeedle(query) {
    return query.trim().toLowerCase().replaceAll('’', "'");
}

// Whether a signal's row is shown: its search text holding `needle` (any while it is empty), and of the group picked
// (any with '').
export function signalShown(row, { needle, group }) {
    return (needle === '' || row.search.includes(needle)) && (group === '' || row.group === group);
}

// The address `href` with the search and the group in its query (q, group): each set, or left out where it is empty.
export function signalsAddress(href, { query, group }) {
    const url = new URL(href);
    const trimmed = query.trim();

    if (trimmed === '') {
        url.searchParams.delete('q');
    } else {
        url.searchParams.set('q', trimmed);
    }

    if (group === '') {
        url.searchParams.delete('group');
    } else {
        url.searchParams.set('group', group);
    }

    return url;
}

/*
 * The signals' table (filament.pages.engagement-signals): the search and the group filter, run in the browser over
 * the rows the page drew, and kept in the address as they change.
 *
 * The page passes the search and the group it was opened with.
 */
export const engagementSignals = (config) => ({
    query: config.query,
    group: config.group,
    rows: [],
    init() {
        this.$watch('query', () => this.remember());
        this.$watch('group', () => this.remember());
    },
    get needle() {
        return signalNeedle(this.query);
    },
    matches(search, group) {
        return signalShown({ search, group }, { needle: this.needle, group: this.group });
    },
    get shown() {
        return this.rows.filter((row) => this.matches(row.search, row.group)).length;
    },
    remember() {
        const url = signalsAddress(location.href, { query: this.query, group: this.group });

        if (url.href !== location.href) {
            history.replaceState(history.state, '', url);
        }
    },
    clear() {
        this.query = '';
        this.group = '';
        this.$nextTick(() => document.getElementById('rg-admin-engagement-signals-search')?.focus());
    },
});
