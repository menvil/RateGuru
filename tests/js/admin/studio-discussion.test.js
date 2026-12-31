import { describe, expect, it, vi } from 'vitest';
import {
    radioIndex,
    spanText,
    studioCommentMoment,
    studioCommentPriority,
    studioParentPicker,
    studioPostedSpread,
    typedMoment,
} from '../../../resources/js/admin/studio-discussion.js';
import { box, component, html, settle, sized } from '../support.js';

// The units the comment dialog offers, in seconds (StudioPlanDiscussionEditor::UNITS).
const UNITS = { min: 60, h: 3600, d: 86400 };

describe('a publication’s Discussion step', () => {
    describe('a span of seconds as the dialog says it', () => {
        it.each([
            [89, '1 min'],
            [45 * 60, '45 min'],
            [3600, '1 h'],
            [2 * 3600, '2 h'],
            [2 * 3600 + 5 * 60, '2 h 5 min'],
            [86400, '1 d'],
            [3 * 86400, '3 d'],
            [3 * 86400 + 4 * 3600, '3 d 4 h'],
            [3 * 86400 + 30 * 60, '3 d'],
        ])('%i seconds is %s', (seconds, text) => {
            expect(spanText(seconds)).toBe(text);
        });
    });

    describe('what is typed for when a comment appears', () => {
        it('is counted in the unit, a comma read as the decimal point and spaces left out', () => {
            expect(typedMoment('1,5', 3600)).toEqual({ seconds: 5400, tooLate: false, invalid: false });
            expect(typedMoment(' 2 ', 60)).toEqual({ seconds: 120, tooLate: false, invalid: false });
            expect(typedMoment(0, 60)).toEqual({ seconds: 0, tooLate: false, invalid: false });
        });

        it.each([['nothing', ''], ['no number', 'soon'], ['a number under nothing', '-1']])('cannot be taken as %s', (_, text) => {
            expect(typedMoment(text, 60)).toMatchObject({ tooLate: false, invalid: true });
        });

        it('cannot be taken as a number too large to count in seconds, and says so', () => {
            expect(typedMoment('1e20', 86400)).toMatchObject({ tooLate: true, invalid: true });
        });
    });

    describe('the radio the keys choose', () => {
        it.each([
            [2, 1, 3],
            [3, 1, 0],
            [0, -1, 3],
            [-1, 1, 1],
            [2, 'first', 0],
            [0, 'last', 3],
        ])('of four, from %i by %s, is %i', (checked, to, index) => {
            expect(radioIndex(4, checked, to)).toBe(index);
        });
    });

    describe('the picker of the comment answered', () => {
        const picker = (trigger) => {
            const data = component(studioParentPicker());
            const button = html('<button></button>');
            const panel = sized(html('<div></div>'), { offsetHeight: 300 });
            button.getBoundingClientRect = box(trigger);

            data.place(button, panel);

            return { data, panel };
        };

        it('opens under its trigger, as tall as the window leaves it', () => {
            const { data, panel } = picker({ top: 100, bottom: 130 });

            expect(data.upward).toBe(false);
            expect(panel.style.maxHeight).toBe('622px');
        });

        it('opens over its trigger near the window’s foot', () => {
            const { data, panel } = picker({ top: 680, bottom: 710 });

            expect(data.upward).toBe(true);
            expect(panel.style.maxHeight).toBe('664px');
        });
    });

    describe('when a comment appears', () => {
        const moment = ({ parent = null, unit = 'min', seconds = 600 } = {}) => {
            const offset = html('<input>');
            const $wire = {
                dialogUnit: unit,
                dialogSeconds: seconds,
                $set: vi.fn((name, value) => {
                    $wire[name] = value;
                }),
            };
            const data = component(studioCommentMoment({ units: UNITS, parent, ref: '#2', after: 'the post' }), { $wire, $refs: { offset } });

            return { data, $wire, offset };
        };

        it('shows the seconds in the unit chosen, to two decimals', () => {
            expect(moment().data.shown()).toBe('10');
            expect(moment({ unit: 'h' }).data.shown()).toBe('0.17');
        });

        it('counts in minutes for a unit it does not know, and from nothing for no number', () => {
            const { data } = moment({ unit: 'week', seconds: null });

            expect([data.unit, data.seconds, data.shown()]).toEqual(['min', 0, '0']);
        });

        it('shows the moment again in the unit picked, which the component keeps without a request', () => {
            const { data, $wire, offset } = moment({ seconds: 7200 });
            data.offsetInvalid = true;
            data.offsetTooLate = true;

            data.pick('h');

            expect($wire.$set).toHaveBeenCalledWith('dialogUnit', 'h', false);
            expect(offset.value).toBe('2');
            expect([data.offsetInvalid, data.offsetTooLate]).toEqual([false, false]);
        });

        it('keeps what is typed as seconds', () => {
            const { data, $wire, offset } = moment();
            offset.value = '1,5';
            data.pick('h');
            offset.value = '1,5';

            data.set(offset);

            expect($wire.$set).toHaveBeenLastCalledWith('dialogSeconds', 5400, false);
            expect(data.offsetInvalid).toBe(false);
        });

        it('holds what cannot be taken, saying whether it is too late or no number', () => {
            const { data, $wire, offset } = moment();

            offset.value = 'soon';
            data.set(offset);
            expect([data.offsetInvalid, data.offsetTooLate]).toEqual([true, false]);

            offset.value = '1e20';
            data.set(offset);
            expect([data.offsetInvalid, data.offsetTooLate]).toEqual([true, true]);

            expect($wire.$set).not.toHaveBeenCalled();
        });

        it('says how far it is from the post, and from the comment it answers', () => {
            expect(moment().data.hint).toBe('+10 min after the post');
            expect(moment({ parent: 300 }).data.hint).toBe('+10 min after the post · 5 min after #2');
        });

        it('refuses a moment before the comment it answers', () => {
            const { data } = moment({ parent: 900 });

            expect(data.early).toBe(true);
            expect(data.hint).toBe('Earlier than its parent (#2 at +15 min). A reply can’t come before the comment it answers.');
        });
    });

    describe('the votes’ radio groups', () => {
        // A group as the server draws it, each choice drawn again once the request that makes it is answered.
        const group = (checked = 0, { disabled = [] } = {}) => {
            const element = html(`
                <div role="radiogroup">
                    ${[0, 3600, 86400].map((value, index) => `<button role="radio" data-value="${value}" aria-checked="${index === checked}" ${disabled.includes(index) ? 'disabled' : ''}></button>`).join('')}
                </div>
            `);
            const draw = (value) => element.querySelectorAll('[role=radio]').forEach((radio) => radio.setAttribute('aria-checked', String(radio.dataset.value === String(value))));

            return { element, draw, radios: [...element.querySelectorAll('[role=radio]')] };
        };

        const spread = (element, answer) => {
            const $wire = { set: vi.fn(answer) };

            return { data: component(studioPostedSpread(), { $el: element, $wire }), $wire };
        };

        it('chooses the next one through the server and focuses it once it is drawn', async () => {
            const { element, draw, radios } = group(0);
            const { data, $wire } = spread(element, async (name, value) => draw(value));
            radios[0].focus();

            data.move(1);
            await settle();

            expect($wire.set).toHaveBeenCalledWith('postedSpread', 3600);
            expect(document.activeElement).toBe(radios[1]);
        });

        it('wraps from the last to the first, and starts from the first with none chosen', async () => {
            const { element, draw, radios } = group(2);
            const { data, $wire } = spread(element, async (name, value) => draw(value));

            data.move(1);
            await settle();
            expect($wire.set).toHaveBeenLastCalledWith('postedSpread', 0);
            expect(document.activeElement).toBe(radios[0]);

            draw('none');
            data.move('last');
            await settle();
            expect($wire.set).toHaveBeenLastCalledWith('postedSpread', 86400);
        });

        it('asks nothing for a disabled radio, nor for the one already chosen', () => {
            const { element } = group(0, { disabled: [1] });
            const { data, $wire } = spread(element, async () => {});

            data.move(1);
            data.move('first');

            expect($wire.set).not.toHaveBeenCalled();
        });

        it('leaves the focus where it went meanwhile', async () => {
            const { element, draw, radios } = group(0);
            const elsewhere = html('<input>');
            const { data } = spread(element, async (name, value) => {
                elsewhere.focus();
                draw(value);
            });
            radios[0].focus();

            data.move(1);
            await settle();

            expect(document.activeElement).toBe(elsewhere);
        });

        it('leaves the focus and the choice as they were when the request fails', async () => {
            const { element, radios } = group(0);
            const { data } = spread(element, async () => {
                throw new Error('offline');
            });
            radios[0].focus();

            data.move(1);
            await settle();

            expect(document.activeElement).toBe(radios[0]);
            expect(radios[0].getAttribute('aria-checked')).toBe('true');
        });

        it('sets a comment’s priority by its id', async () => {
            const { element, draw, radios } = group(1);
            const $wire = { setPriority: vi.fn(async (id, value) => draw(value)) };
            const data = component(studioCommentPriority({ id: 42 }), { $el: element, $wire });

            data.move(-1);
            await settle();

            expect($wire.setPriority).toHaveBeenCalledWith(42, '0');
            expect(document.activeElement).toBe(radios[0]);
        });
    });
});
