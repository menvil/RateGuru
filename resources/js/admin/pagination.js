// The pages a footer offers for page `page` of `last`: the first and the last pages and the ones either side of `page`,
// in order, with a gap where pages are left out. Each is { key, page }, and a gap { key, gap: true }.
export function pageLinks(page, last) {
    const pages = [...new Set([1, page - 1, page, page + 1, last])].filter((number) => number >= 1 && number <= last).sort((a, b) => a - b);

    return pages.flatMap((number, index) => index > 0 && number - pages[index - 1] > 1
        ? [{ key: 'gap-' + number, gap: true }, { key: number, page: number }]
        : [{ key: number, page: number }]);
}

// What the footer says of page `page` of `last`, a page holding `perPage` of `total` `noun`: the range shown, from the
// page and its size as the server's footer says it, then `note` after a dot where there is one (null where there is
// not). A page past the last one holds nothing, and says so.
export function pageRange({ page, last, total, perPage }, noun, note) {
    const figure = (number) => Number(number).toLocaleString('en-US');

    if (total === 0 || page > last) {
        return 'No ' + noun;
    }

    return figure((page - 1) * perPage + 1) + '–' + figure(Math.min(total, page * perPage)) + ' of ' + figure(total) + ' ' + noun + (note !== null ? ' · ' + note : '');
}

/*
 * The footer of a list the browser holds whole and draws a page of at a time (x-admin.ui.pagination with client): the
 * range shown, then the pages between Previous and Next, from the screen's own figures.
 *
 * The footer passes the screen's figures as `client`, a function that reads them ({ page, last, total, perPage }),
 * and what the list counts (noun) with its note.
 */
export const clientPagination = (config) => ({
    get pagination() {
        return config.client();
    },
    get links() {
        const { page, last } = this.pagination;

        return pageLinks(page, last);
    },
    get range() {
        return pageRange(this.pagination, config.noun, config.note);
    },
});
