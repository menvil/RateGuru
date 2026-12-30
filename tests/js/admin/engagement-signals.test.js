import { describe, expect, it, vi } from 'vitest';
import { engagementSignals, signalNeedle, signalShown, signalsAddress } from '../../../resources/js/admin/engagement-signals.js';
import { component, html, watcher } from '../support.js';

// The signals' rows as the page reads them from its table.
const ROWS = [
    { search: "voter's streak", group: 'voting' },
    { search: 'duel won', group: 'duels' },
    { search: 'first vote', group: 'voting' },
];

function signals(config = {}, at = '/admin/engagement/signals') {
    history.replaceState(null, '', at);
    const watch = watcher();
    const data = component(engagementSignals({ query: '', group: '', ...config }), { $watch: watch.$watch });
    data.init();
    data.rows = ROWS;

    // Changed as a control bound to it changes it: Alpine tells the watcher.
    const set = (name, value) => {
        data[name] = value;
        watch.changed(name, value);
    };

    return { data, set };
}

describe('the signals’ table', () => {
    it('looks for the query trimmed and lower-cased, a typographic apostrophe as a plain one', () => {
        expect(signalNeedle('  Voter’s ')).toBe("voter's");
    });

    it('shows a row holding what is typed, of the group picked', () => {
        expect(signalShown(ROWS[0], { needle: '', group: '' })).toBe(true);
        expect(signalShown(ROWS[0], { needle: 'duel', group: '' })).toBe(false);
        expect(signalShown(ROWS[1], { needle: 'duel', group: 'voting' })).toBe(false);
        expect(signalShown(ROWS[2], { needle: 'vote', group: 'voting' })).toBe(true);
    });

    it('writes the search and the group into the address, and leaves out the empty ones', () => {
        expect(signalsAddress('https://example.test/admin/signals?page=2', { query: ' won ', group: 'duels' }).search).toBe('?page=2&q=won&group=duels');
        expect(signalsAddress('https://example.test/admin/signals?q=won&group=duels', { query: ' ', group: '' }).search).toBe('');
    });

    it('counts the rows the search and the group show', () => {
        const { data, set } = signals();

        expect(data.shown).toBe(3);

        set('query', 'VOTE');
        expect(data.shown).toBe(2);

        set('group', 'duels');
        expect(data.shown).toBe(0);

        set('query', 'won');
        expect(data.shown).toBe(1);
    });

    it('keeps the search and the group in the address as they change', () => {
        const { set } = signals();

        set('query', ' streak ');
        set('group', 'voting');
        expect(location.search).toBe('?q=streak&group=voting');

        set('query', '');
        expect(location.search).toBe('?group=voting');
    });

    it('leaves the history alone when the address does not change', () => {
        const { set } = signals({ group: 'voting' }, '/admin/engagement/signals?group=voting');
        const replace = vi.spyOn(history, 'replaceState');

        set('group', 'voting');

        expect(replace).not.toHaveBeenCalled();
    });

    it('clears the search and the group, back to the search field', () => {
        const field = html('<input id="rg-admin-engagement-signals-search">');
        const { data } = signals({ query: 'won', group: 'duels' });

        data.clear();

        expect([data.query, data.group]).toEqual(['', '']);
        expect(document.activeElement).toBe(field);
    });
});
