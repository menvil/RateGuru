import { describe, expect, it, vi } from 'vitest';
import { fixed, overlap, scaleMap, scaleRuler } from '../../../resources/js/admin/rating-scales.js';
import { box, component, html } from '../support.js';

// A question of five options, and two regional scales over it: one of its own five, one of two halves.
const ROWS = [
    { id: 1, name: 'Default', options: [0, 1, 2, 3, 4].map((at) => ({ label: String(at + 1), from: at, to: at + 1 })) },
    { id: 2, name: 'India', options: [{ label: 'Low', from: 0, to: 2.5 }, { label: 'High', from: 2.5, to: 5 }] },
];

describe('a question’s regional scales', () => {
    describe('what they count with', () => {
        it('shares a stretch by how much of it another covers', () => {
            expect(overlap(0, 2.5, 2, 3)).toBe(0.2);
            expect(overlap(2, 3, 0, 2.5)).toBe(0.5);
            expect(overlap(0, 1, 3, 4)).toBe(0);
        });

        it('writes a number to the places asked for, without trailing zeros', () => {
            expect([fixed(0.5, 2), fixed(1 / 3, 2), fixed(2, 1)]).toEqual(['0.5', '0.33', '2']);
        });
    });

    describe('the map', () => {
        it('starts on the first option of the second scale', () => {
            const map = component(scaleMap(ROWS, 5));

            expect([map.picked.row.id, map.picked.option.label]).toEqual([2, 'Low']);
            expect(map.others.map((row) => row.id)).toEqual([1]);
            expect(map.ticks).toEqual([0, 1, 2, 3, 4, 5]);
        });

        it('starts on the only scale there is', () => {
            expect(component(scaleMap([ROWS[0]], 5)).picked.row.id).toBe(1);
        });

        it('reads a vote for the option picked as it counts in every other scale', () => {
            const map = component(scaleMap(ROWS, 5));

            expect(map.readAs(ROWS[0])).toBe('1 0.4 · 2 0.4 · 3 0.2');
            expect(map.share(ROWS[1], ROWS[1].options[1])).toBe(0);

            map.pick(ROWS[0], 2);

            expect(map.isPicked(ROWS[0], 2)).toBe(true);
            expect(map.isPicked(ROWS[1], 2)).toBe(false);
            expect(map.readAs(ROWS[1])).toBe('Low 0.5 · High 0.5');
        });

        it('draws each option over its stretch of the line, as dark as its share', () => {
            const map = component(scaleMap(ROWS, 5));

            expect(map.segmentStyle(ROWS[1].options[1], 0.25)).toBe('left: 50%; width: 50%; --rg-admin-scale-share: 0.25');
        });

        it('falls back to the first scale and option for a pick that is no longer there', () => {
            const map = component(scaleMap(ROWS, 5));

            map.pick({ id: 9 }, 7);

            expect([map.picked.row.id, map.picked.option.label]).toEqual([1, '1']);
        });
    });

    describe('the drawer’s ruler', () => {
        // The scale being edited, India's halves, in the draft — its bounds as Livewire's draftOptions hold them.
        const ruler = ({ locked = false, draft = [{ id: 21, to: 2.5 }, { id: 22, to: 5 }], cast = [{ id: 21, from: 0, to: 2.5, votes: 10 }, { id: 22, from: 2.5, to: 5, votes: 4 }] } = {}) => {
            const track = html('<div></div>');
            const $wire = { draftOptions: draft };
            track.getBoundingClientRect = box({ left: 100, width: 500 });

            return {
                data: component(scaleRuler({ length: 5, own: ['1', '2', '3', '4', '5'], cast, locked }), { $wire, $refs: { track } }),
                $wire,
            };
        };

        it('reads each option’s stretch from the draft, the last one to the line’s end', () => {
            const { data } = ruler();

            expect([data.from(0), data.to(0), data.from(1), data.to(1)]).toEqual([0, 2.5, 2.5, 5]);
            expect([data.stretch(1), data.segmentStyle(1), data.handleStyle(0)]).toEqual(['2.5–5', 'left: 50%; width: 50%', 'left: 50%']);
            expect(data.ticks).toEqual([0, 1, 2, 3, 4, 5]);
        });

        it('says how a vote for an option shares over the question’s own', () => {
            expect(ruler().data.sharesOf(0)).toBe('1 0.4 · 2 0.4 · 3 0.2');
        });

        it('has no options without a draft', () => {
            const { data, $wire } = ruler();
            $wire.draftOptions = undefined;

            expect(data.options).toEqual([]);
        });

        it('moves an end by a tenth at a time, kept a tenth from its neighbours', () => {
            const { data, $wire } = ruler();

            data.nudge(0, 0.1);
            expect($wire.draftOptions[0].to).toBe(2.6);

            data.setEnd(0, 3.04);
            expect($wire.draftOptions[0].to).toBe(3);

            data.setEnd(0, 9);
            expect($wire.draftOptions[0].to).toBe(4.9);

            data.setEnd(0, -3);
            expect($wire.draftOptions[0].to).toBe(0.1);
        });

        it('moves no last end, nothing while locked, and writes nothing that does not move', () => {
            const { data, $wire } = ruler();
            const draft = $wire.draftOptions;

            data.setEnd(1, 3);
            data.setEnd(0, 2.52);
            expect(draft).toEqual([{ id: 21, to: 2.5 }, { id: 22, to: 5 }]);

            const locked = ruler({ locked: true });
            locked.data.setEnd(0, 3);
            expect(locked.$wire.draftOptions[0].to).toBe(2.5);
        });

        it('drags an end with the pointer until it is let go', () => {
            const { data, $wire } = ruler();
            const handle = html('<button></button>');
            const event = { preventDefault: vi.fn(), currentTarget: handle };

            data.drag(0, event);
            expect(event.preventDefault).toHaveBeenCalled();
            expect(document.activeElement).toBe(handle);

            window.dispatchEvent(Object.assign(new Event('pointermove'), { clientX: 400 }));
            expect($wire.draftOptions[0].to).toBe(3);

            window.dispatchEvent(new Event('pointerup'));
            window.dispatchEvent(Object.assign(new Event('pointermove'), { clientX: 200 }));
            expect($wire.draftOptions[0].to).toBe(3);
        });

        it('lets go of a drag the browser takes over, and drags nothing while locked', () => {
            const { data, $wire } = ruler();
            data.drag(0, { preventDefault: vi.fn(), currentTarget: html('<button></button>') });
            window.dispatchEvent(new Event('pointercancel'));
            window.dispatchEvent(Object.assign(new Event('pointermove'), { clientX: 400 }));
            expect($wire.draftOptions[0].to).toBe(2.5);

            const locked = ruler({ locked: true });
            const event = { preventDefault: vi.fn(), currentTarget: html('<button></button>') };
            locked.data.drag(0, event);
            expect(event.preventDefault).not.toHaveBeenCalled();
        });

        it('says which of the question’s options the moved bounds change, before and after', () => {
            const { data } = ruler();
            expect(data.effect).toEqual([]);

            data.setEnd(0, 3);

            expect(data.sameOptions).toBe(true);
            expect(data.effect).toEqual(['1: 4 → 3.3', '2: 4 → 3.3', '3: 2.8 → 3.3', '4: 1.6 → 2', '5: 1.6 → 2']);
        });

        it('says nothing of the votes when the options themselves changed, or none were cast', () => {
            const added = ruler({ draft: [{ id: 21, to: 2 }, { id: 23, to: 4 }, { id: 22, to: 5 }] });
            expect([added.data.sameOptions, added.data.effect]).toEqual([false, []]);

            const replaced = ruler({ draft: [{ id: 21, to: 2 }, { id: 99, to: 5 }] });
            expect(replaced.data.sameOptions).toBe(false);

            expect(ruler({ cast: [] }).data.sameOptions).toBe(false);
        });
    });
});
