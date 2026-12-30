import { describe, expect, it } from 'vitest';
import { analyticsFunnels, focusSelector } from '../../../resources/js/admin/analytics-funnels.js';
import { component, html } from '../support.js';

describe('the focus Analytics → Funnels gives back', () => {
    it('finds a radio group’s checked radio by the group, any other control by its id', () => {
        expect(focusSelector('rg-period', 'p-7')).toBe('#rg-period [aria-checked=true]');
        expect(focusSelector(null, 'rg-open-funnel-3')).toBe('#rg-open-funnel-3');
        expect(focusSelector(null, '')).toBe('');
    });

    // A list drawn anew by its Livewire component, as funnel-list draws it: the period's radios and the funnels' links.
    const drawn = () => html(`
        <div>
            <h2 class="rg-admin-funnels__heading" tabindex="-1">Funnels</h2>
            <div role="radiogroup" id="rg-period"><button role="radio" aria-checked="false"></button><button role="radio" aria-checked="true"></button></div>
            <a id="rg-open-funnel-3" href="#">Sign-ups</a>
        </div>
    `);

    it('gives the focus back to the period chosen, in the list drawn anew', () => {
        const funnels = component(analyticsFunnels());
        const old = drawn();
        funnels.remember(old.querySelector('[role=radio]'));
        old.remove();

        const list = drawn();
        funnels.restore(list, '.rg-admin-funnels__heading');

        expect(document.activeElement).toBe(list.querySelectorAll('[role=radio]')[1]);
    });

    it('gives it back to the control by its id', () => {
        const funnels = component(analyticsFunnels());
        const old = drawn();
        funnels.remember(old.querySelector('a'));
        old.remove();

        const list = drawn();
        funnels.restore(list);

        expect(document.activeElement).toBe(list.querySelector('a'));
    });

    it('gives it to what the control led to where the control is no more', () => {
        const funnels = component(analyticsFunnels());
        funnels.remember(drawn().querySelector('a'));
        document.body.innerHTML = '';

        const screen = html('<div><h2 class="rg-admin-funnel__title" tabindex="-1">Sign-ups</h2></div>');
        funnels.restore(screen, '.rg-admin-funnel__title');

        expect(document.activeElement).toBe(screen.querySelector('h2'));
    });

    it('moves nothing where the focus is somewhere already, nothing was focused, or nothing is found', () => {
        const funnels = component(analyticsFunnels());
        const field = html('<input>');
        funnels.remember(drawn().querySelector('a'));
        field.focus();

        funnels.restore(drawn());
        expect(document.activeElement).toBe(field);

        field.blur();
        const unnamed = component(analyticsFunnels());
        unnamed.remember(html('<button></button>'));
        unnamed.restore(drawn(), '.rg-admin-funnels__heading');
        expect(document.activeElement).toBe(document.body);

        document.body.innerHTML = '';
        funnels.restore(html('<div></div>'));
        funnels.restore(html('<div></div>'), '.missing');
        expect(document.activeElement).toBe(document.body);
    });
});
