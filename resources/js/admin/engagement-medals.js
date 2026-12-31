// Whether a medal's row is shown: of the status picked (or any, with 'all'), its search text holding what is typed
// (`needle`, lower-cased), and of the collection picked (or any, with '').
export function medalShown(row, { status, needle, collection }) {
    return (status === 'all' || row.status === status)
        && (needle === '' || row.search.includes(needle))
        && (collection === '' || row.collection === collection);
}

// The address `href` with the filters in its query: each set, or left out where it is empty.
export function filteredAddress(href, values) {
    const url = new URL(href);

    Object.entries(values).forEach(([key, value]) => value === '' ? url.searchParams.delete(key) : url.searchParams.set(key, value));

    return url;
}

/*
 * The medals' table (filament.pages.engagement-medals): the status tabs, the search and the collection filter, run
 * in the browser over the rows the page drew, and kept in the address as they change.
 *
 * The page passes the filters it was opened with.
 */
export const engagementMedals = (config) => ({
    status: config.status,
    query: config.query,
    collection: config.collection,
    rows: [],
    init() {
        ['status', 'query', 'collection'].forEach((key) => this.$watch(key, () => this.remember()));
    },
    get needle() {
        return this.query.trim().toLowerCase();
    },
    matches(row) {
        return medalShown(row, { status: this.status, needle: this.needle, collection: this.collection });
    },
    get shown() {
        return this.rows.filter((row) => this.matches(row)).length;
    },
    remember() {
        const url = filteredAddress(location.href, { status: this.status === 'all' ? '' : this.status, q: this.query.trim(), collection: this.collection });

        if (url.href !== location.href) {
            history.replaceState(history.state, '', url);
        }
    },
    clear() {
        this.query = '';
        this.collection = '';
        this.$nextTick(() => document.getElementById('rg-admin-engagement-medals-search')?.focus());
    },
});
