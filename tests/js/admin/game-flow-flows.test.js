import { describe, expect, it } from 'vitest';
import { flowListed, gameFlowFlows } from '../../../resources/js/admin/game-flow-flows.js';
import { box, component, html, sized } from '../support.js';

describe('the menu of a game’s flows', () => {
    it('lists every flow while the search is blank, and those whose name or steps hold it', () => {
        expect(flowListed('Main flow · Intro, Vote', '   ')).toBe(true);
        expect(flowListed('Main flow · Intro, Vote', ' VOTE ')).toBe(true);
        expect(flowListed('Main flow · Intro, Vote', 'share')).toBe(false);
    });

    it('lists the flows by its own search', () => {
        const menu = component(gameFlowFlows());

        menu.query = 'intro';

        expect([menu.shows('Main flow · Intro'), menu.shows('Duel flow · Pick')]).toEqual([true, false]);
    });

    it('opens its panel under its trigger, or over it near the window’s foot', () => {
        const menu = component(gameFlowFlows());
        const trigger = html('<button></button>');
        const panel = sized(html('<div></div>'), { offsetHeight: 300 });

        trigger.getBoundingClientRect = box({ top: 100, bottom: 130 });
        menu.place(trigger, panel);
        expect([menu.upward, panel.style.maxHeight]).toEqual([false, '622px']);

        trigger.getBoundingClientRect = box({ top: 600, bottom: 630 });
        menu.place(trigger, panel);
        expect(menu.upward).toBe(true);
    });
});
