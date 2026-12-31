// Whether a kit element whose search text is `text` is listed by the search `query`: every one is while it is blank.
export function kitMatches(text, query) {
    const needle = query.trim().toLowerCase();

    return needle === '' || text.toLowerCase().includes(needle);
}

/*
 * The Dev UI kit (filament.pages.admin-ui-kit): its index searched in the browser — an element listed while its name,
 * ID or what it is used for holds what is typed — and whether anything in the kit matches.
 *
 * The page passes every element's search text.
 */
export const adminUiKit = (config) => ({
    q: '',
    all: config.all,
    matches(text) {
        return kitMatches(text, this.q);
    },
    get anyMatch() {
        return this.all.some((text) => this.matches(text));
    },
});
