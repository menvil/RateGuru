import { describe, expect, it } from 'vitest';
import { clientPagination, pageLinks, pageRange } from '../../../resources/js/admin/pagination.js';
import { component } from '../support.js';

// The footer's pages as numbers, a gap as an ellipsis.
const shown = (links) => links.map((link) => (link.gap ? '…' : link.page));

describe('a footer the browser draws', () => {
    describe('its pages', () => {
        it.each([
            [1, 1, [1]],
            [1, 2, [1, 2]],
            [1, 10, [1, 2, '…', 10]],
            [5, 10, [1, '…', 4, 5, 6, '…', 10]],
            [3, 10, [1, 2, 3, 4, '…', 10]],
            [10, 10, [1, '…', 9, 10]],
            [4, 5, [1, '…', 3, 4, 5]],
        ])('of page %i of %i are %o', (page, last, pages) => {
            expect(shown(pageLinks(page, last))).toEqual(pages);
        });

        it('keys each page by its number and each gap by the page after it', () => {
            expect(pageLinks(5, 10).map((link) => link.key)).toEqual([1, 'gap-4', 4, 5, 6, 'gap-10', 10]);
        });
    });

    describe('what it says', () => {
        it('says the range shown, with its note', () => {
            expect(pageRange({ page: 2, last: 3, total: 2500, perPage: 1000 }, 'texts', null)).toBe('1,001–2,000 of 2,500 texts');
            expect(pageRange({ page: 3, last: 3, total: 2500, perPage: 1000 }, 'texts', '12 hidden')).toBe('2,001–2,500 of 2,500 texts · 12 hidden');
        });

        it('says there is nothing on no list, or past its last page', () => {
            expect(pageRange({ page: 1, last: 1, total: 0, perPage: 25 }, 'texts', null)).toBe('No texts');
            expect(pageRange({ page: 4, last: 3, total: 60, perPage: 25 }, 'texts', 'note')).toBe('No texts');
        });
    });

    it('follows the screen’s own figures as they change', () => {
        const figures = { page: 1, last: 4, total: 100, perPage: 25 };
        const footer = component(clientPagination({ client: () => figures, noun: 'lines', note: null }));

        expect([footer.range, shown(footer.links)]).toEqual(['1–25 of 100 lines', [1, 2, '…', 4]]);

        figures.page = 4;

        expect([footer.range, shown(footer.links)]).toEqual(['76–100 of 100 lines', [1, '…', 3, 4]]);
        expect(footer.pagination).toBe(figures);
    });
});
