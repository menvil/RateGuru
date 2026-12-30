import { describe, expect, it, vi } from 'vitest';
import { engagementMedals, filteredAddress, medalShown } from '../../../resources/js/admin/engagement-medals.js';
import { component, html, watcher } from '../support.js';

// The medals' rows as the page reads them from its table.
const ROWS = [
    { search: 'first vote voting', status: 'live', collection: 'voting' },
    { search: 'ten duels duels', status: 'live', collection: 'duels' },
    { search: 'old badge voting', status: 'retired', collection: 'voting' },
];

function medals(config = {}, at = '/admin/engagement/medals') {
    history.replaceState(null, '', at);
    const watch = watcher();
    const data = component(engagementMedals({ status: 'all', query: '', collection: '', ...config }), { $watch: watch.$watch });
    data.init();
    data.rows = ROWS;

    // Changed as a control bound to it changes it: Alpine tells the watcher.
    const set = (name, value) => {
        data[name] = value;
        watch.changed(name, value);
    };

    return { data, set };
}

describe('the medals’ table', () => {
    it('shows a row of the status picked, holding what is typed, of the collection picked', () => {
        const filters = { status: 'all', needle: '', collection: '' };

        expect(medalShown(ROWS[0], filters)).toBe(true);
        expect(medalShown(ROWS[2], { ...filters, status: 'live' })).toBe(false);
        expect(medalShown(ROWS[1], { ...filters, needle: 'duel' })).toBe(true);
        expect(medalShown(ROWS[0], { ...filters, needle: 'duel' })).toBe(false);
        expect(medalShown(ROWS[1], { ...filters, collection: 'voting' })).toBe(false);
    });

    it('writes the filters set into the address, and leaves out the empty ones', () => {
        const url = filteredAddress('https://example.test/admin/medals?q=old&page=2', { status: 'live', q: '', collection: 'voting' });

        expect(url.search).toBe('?page=2&status=live&collection=voting');
    });

    it('counts the rows the filters show, the search trimmed and lower-cased', () => {
        const { data, set } = medals();

        expect(data.shown).toBe(3);

        set('query', '  VOTING ');
        expect(data.shown).toBe(2);

        set('status', 'retired');
        expect(data.shown).toBe(1);

        set('collection', 'duels');
        expect(data.shown).toBe(0);
    });

    it('keeps the filters in the address as they change, All left out', () => {
        const { set } = medals();

        set('status', 'retired');
        set('query', ' old ');
        set('collection', 'voting');
        expect(location.search).toBe('?status=retired&q=old&collection=voting');

        set('status', 'all');
        expect(location.search).toBe('?q=old&collection=voting');
    });

    it('leaves the history alone when the address does not change, and keeps Livewire’s state in it', () => {
        const { set } = medals({ status: 'live' }, '/admin/engagement/medals?status=live');
        history.replaceState({ livewire: true }, '', location.href);
        const replace = vi.spyOn(history, 'replaceState');

        set('status', 'live');
        expect(replace).not.toHaveBeenCalled();

        set('query', 'old');
        expect(history.state).toEqual({ livewire: true });
        expect(location.search).toBe('?status=live&q=old');
    });

    it('clears the search and the collection, back to the search field', () => {
        const search = html('<input id="rg-admin-engagement-medals-search">');
        const { data, set } = medals({ status: 'live', query: 'old', collection: 'voting' });

        data.clear();
        set('query', data.query);

        expect([data.status, data.query, data.collection]).toEqual(['live', '', '']);
        expect(document.activeElement).toBe(search);
    });
});
