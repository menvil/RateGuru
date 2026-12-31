import { describe, expect, it, vi } from 'vitest';
import { gameFlowInsert, narrowPanelRoom, panelShift } from '../../../resources/js/admin/game-flow-insert.js';
import { box, component, html, sized } from '../support.js';

const phone = (narrow) => vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(max-width: 639.98px)' && narrow }));

// The steps beside a connector's +, as filament.pages.games.flow.insert draws them: `at` where they are now.
function insert(at, height = 300) {
    const panel = sized(html('<div class="rg-admin-games__connector-panel"></div>'), { offsetHeight: height });
    panel.getBoundingClientRect = box(at);

    return { data: component(gameFlowInsert(), { $el: panel }), panel };
}

describe('the steps beside a connector’s +', () => {
    const room = { ceiling: 8, floor: 760 };

    describe('on a phone', () => {
        it('open under the + where they fit there', () => {
            expect(narrowPanelRoom(200, 300, room)).toEqual({ upward: false, maxHeight: 560 });
        });

        it('open over it when the room under is too short and the room over longer', () => {
            expect(narrowPanelRoom(600, 300, room)).toEqual({ upward: true, maxHeight: 560 });
        });

        it('stay under it when the room over is shorter still', () => {
            expect(narrowPanelRoom(400, 500, room)).toEqual({ upward: false, maxHeight: 360 });
        });

        it('are never less than nothing tall', () => {
            expect(narrowPanelRoom(770, 300, { ceiling: 760, floor: 760 }).maxHeight).toBe(0);
            expect(narrowPanelRoom(20, 900, room)).toMatchObject({ maxHeight: 740 });
        });

        it('are fitted between the window’s bars, 8 from them', () => {
            phone(true);
            html('<div data-admin-ceiling></div>').getBoundingClientRect = box({ bottom: 56 });
            const { data, panel } = insert({ top: 600, bottom: 900 });

            data.fit();

            expect(panel.classList.contains('rg-admin-games__connector-panel--up')).toBe(true);
            expect(panel.style.maxHeight).toBe('504px');

            panel.getBoundingClientRect = box({ top: 200, bottom: 500 });
            data.fit();
            expect(panel.classList.contains('rg-admin-games__connector-panel--up')).toBe(false);
        });
    });

    describe('beside the +', () => {
        it.each([
            ['past the foot', { top: 600, bottom: 800 }, -40],
            ['over the top', { top: 0, bottom: 200 }, 8],
            ['inside', { top: 100, bottom: 400 }, 0],
        ])('move just as far as they must, %s', (_, at, shift) => {
            expect(panelShift(at, room)).toBe(shift);
        });

        it('are held to the room between the bars and moved into it', () => {
            phone(false);
            const { data, panel } = insert({ top: 600, bottom: 800 });

            data.fit();

            expect(panel.style.maxHeight).toBe('752px');
            // `0 -40px` as the browser reads it back.
            expect(panel.style.translate).toBe('0px -40px');
        });

        it('stay where they are when they are whole in it', () => {
            phone(false);
            const { data, panel } = insert({ top: 100, bottom: 400 });
            panel.style.translate = '0 -12px';

            data.fit();

            expect(panel.style.translate).toBe('');
        });

        it('have no room at all between bars that meet', () => {
            phone(false);
            html('<div data-admin-ceiling></div>').getBoundingClientRect = box({ bottom: 400 });
            html('<div data-admin-floor></div>').getBoundingClientRect = box({ top: 390 });
            const { data, panel } = insert({ top: 400, bottom: 400 });

            data.fit();

            expect(panel.style.maxHeight).toBe('0px');
        });
    });
});
