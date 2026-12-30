// What a search for `query` looks for in the rows' lower-cased search texts: the query trimmed and lower-cased.
export function searchNeedle(query) {
    return query.trim().toLowerCase();
}

// Whether a row whose search text is `search` is shown by a search for `needle`: every row is while it is empty.
export function rowMatches(search, needle) {
    return needle === '' || search.includes(needle);
}

// The address `href`, read against `base` where it is relative, with the search `query` in it as ?q= — trimmed, or left
// out where it is blank.
export function addressWithQuery(href, query, base) {
    const url = new URL(href, base);
    const trimmed = query.trim();

    if (trimmed === '') {
        url.searchParams.delete('q');
    } else {
        url.searchParams.set('q', trimmed);
    }

    return url;
}

/*
 * The browser's search over the rows of Categories, Tags and Languages: the lists are bounded and already on the
 * page, so typing filters them here, without a request per keystroke, and keeps the query in the address (?q=) with
 * replaceState, so a link or a reload opens the same view. The screen reads its rows' search texts into `rows` when it
 * draws them, so the count follows a change the server makes to them; withQuery carries the query along to another of
 * the screen's addresses, and clear() empties it and gives the field back the focus.
 *
 * The screen passes the id of its search field.
 */
export const rowSearch = (field) => ({
    query: new URLSearchParams(location.search).get('q') ?? '',
    rows: [],
    init() {
        this.$watch('query', () => this.remember());
    },
    get needle() {
        return searchNeedle(this.query);
    },
    matches(search) {
        return rowMatches(search, this.needle);
    },
    get shown() {
        return this.rows.filter((search) => this.matches(search)).length;
    },
    remember() {
        const url = addressWithQuery(location.href, this.query);

        // Livewire keeps the state Back needs in history.state; it stays as it is.
        if (url.href !== location.href) {
            history.replaceState(history.state, '', url);
        }
    },
    withQuery(href) {
        return addressWithQuery(href, this.query, location.href).href;
    },
    clear() {
        this.query = '';
        this.$nextTick(() => document.getElementById(field)?.focus());
    },
});
