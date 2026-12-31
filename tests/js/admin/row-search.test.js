import { describe, expect, it, vi } from 'vitest';
import { addressWithQuery, rowMatches, rowSearch, searchNeedle } from '../../../resources/js/admin/row-search.js';
import { component, html, watcher } from '../support.js';

// The screen as Categories, Tags or Languages draws it at `at`, its rows' search texts read into it.
function search(at = '/admin/tags') {
    history.replaceState(null, '', at);
    const watch = watcher();
    const data = component(rowSearch('rg-admin-tags-search'), { $watch: watch.$watch });
    data.init();
    data.rows = ['dogs pets', 'cats pets', 'cars'];

    // Typed in the field: Alpine tells the watcher.
    const type = (query) => {
        data.query = query;
        watch.changed('query', query);
    };

    return { data, type };
}

describe('the search over a screen’s rows', () => {
    it('looks for the query trimmed and lower-cased, and shows every row while it is empty', () => {
        expect(searchNeedle('  Pets ')).toBe('pets');
        expect(rowMatches('dogs pets', 'pets')).toBe(true);
        expect(rowMatches('cars', 'pets')).toBe(false);
        expect(rowMatches('cars', '')).toBe(true);
    });

    it('writes the query into an address, trimmed, and takes it out when blank', () => {
        expect(addressWithQuery('https://example.test/admin/tags?page=2', ' dogs ').search).toBe('?page=2&q=dogs');
        expect(addressWithQuery('https://example.test/admin/tags?q=dogs', '  ').search).toBe('');
        expect(addressWithQuery('/admin/tags/create', 'dogs', 'https://example.test/admin/tags').href).toBe('https://example.test/admin/tags/create?q=dogs');
    });

    it('opens on the query in the address', () => {
        const { data } = search('/admin/tags?q=pets');

        expect([data.query, data.shown]).toEqual(['pets', 2]);
    });

    it('counts the rows the query shows as it is typed, and keeps it in the address', () => {
        const { data, type } = search();

        expect(data.shown).toBe(3);

        type('  CAR');
        expect(data.shown).toBe(1);
        expect(location.search).toBe('?q=CAR');

        type('');
        expect(location.search).toBe('');
    });

    it('leaves the history alone when the address does not change', () => {
        const { type } = search('/admin/tags?q=pets');
        const replace = vi.spyOn(history, 'replaceState');

        type('pets ');

        expect(replace).not.toHaveBeenCalled();
    });

    it('carries the query along to another of the screen’s addresses', () => {
        const { data } = search('/admin/tags?q=pets');

        expect(data.withQuery('/admin/tags?sort=name')).toBe(`${location.origin}/admin/tags?sort=name&q=pets`);
    });

    it('empties the search and gives its field the focus back', () => {
        const field = html('<input id="rg-admin-tags-search">');
        const { data } = search('/admin/tags?q=pets');

        data.clear();

        expect(data.query).toBe('');
        expect(document.activeElement).toBe(field);
    });
});
