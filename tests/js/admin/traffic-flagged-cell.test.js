import { beforeEach, describe, expect, it, vi } from 'vitest';
import { tipPlace, trafficFlaggedCell } from '../../../resources/js/admin/traffic-flagged-cell.js';
import { alpineScope, box, component, html, sized, watcher } from '../support.js';

const BARS = { ceiling: 0, floor: 768 };

// A row's figure as filament.pages.traffic-sources.flagged-cell draws it, with its card teleported to the body, as
// Alpine builds it: x-id names the card, and the page's own x-data is around it. Opened and closed as a pointer, the
// focus or the card's own buttons do it, Alpine telling the watcher once `open` changes.
function cell(page = {}, { id = 'flag-tip-1', figure: at = { top: 100, bottom: 120, right: 600 } } = {}) {
    const figure = html('<button>12%</button>');
    const tip = sized(html(`<div id="${id}"></div>`), { offsetHeight: 80, offsetWidth: 240 });
    const watch = watcher();
    figure.getBoundingClientRect = box(at);

    const data = alpineScope(component(trafficFlaggedCell(), { $el: figure, $id: () => id, $watch: watch.$watch }), page);
    data.init();

    const tell = (change) => {
        const was = data.open;
        change();

        if (data.open !== was) {
            watch.changed('open', data.open);
        }
    };

    return { data, figure, tip, tell };
}

const scroll = () => window.dispatchEvent(new Event('scroll'));

describe('a Sites & zones row’s flagged visits', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    describe('where the card goes', () => {
        it('goes under the figure, its right edge on the figure’s', () => {
            expect(tipPlace({ top: 100, bottom: 120, right: 600 }, 80, 240, BARS, 1024)).toEqual({ top: '126px', left: '360px' });
        });

        it('goes over the figure where there is no room under it', () => {
            expect(tipPlace({ top: 700, bottom: 720, right: 600 }, 80, 240, BARS, 1024)).toEqual({ top: '614px', left: '360px' });
        });

        it('takes the roomier side where neither has room, kept between the bars', () => {
            expect(tipPlace({ top: 300, bottom: 320, right: 600 }, 500, 240, { ceiling: 64, floor: 700 }, 1024).top).toBe('192px');
            expect(tipPlace({ top: 460, bottom: 480, right: 600 }, 500, 240, { ceiling: 64, floor: 700 }, 1024).top).toBe('72px');
        });

        it('never goes past either side of the window', () => {
            expect(tipPlace({ top: 100, bottom: 120, right: 100 }, 80, 240, BARS, 1024).left).toBe('8px');
            expect(tipPlace({ top: 100, bottom: 120, right: 1100 }, 80, 240, BARS, 1024).left).toBe('776px');
        });
    });

    describe('the card', () => {
        it('names itself as Alpine’s x-id gives it', () => {
            expect(cell().data.id).toBe('flag-tip-1');
        });

        it('opens while a mouse points at the figure, placed beside it', () => {
            const { data, tip, tell } = cell();

            tell(() => data.point());

            expect(data.open).toBe(true);
            expect([tip.style.top, tip.style.left]).toEqual(['126px', '360px']);
        });

        it('closes a moment after the mouse leaves, unless it comes back meanwhile', () => {
            const { data, tell } = cell();
            tell(() => data.point());

            data.unpoint();
            vi.advanceTimersByTime(100);
            data.point();
            vi.advanceTimersByTime(100);
            expect(data.open).toBe(true);

            data.unpoint();
            vi.advanceTimersByTime(150);
            expect(data.open).toBe(false);
        });

        it('stays open while the figure has the focus', () => {
            const { data, tell } = cell();

            tell(() => {
                data.focused = true;
            });

            expect(data.open).toBe(true);
        });

        it('stays open on a scroll that leaves the figure where it was', () => {
            const { data, tell } = cell();
            tell(() => data.point());

            scroll();

            expect(data.open).toBe(true);
        });

        it('closes when the figure moves, letting go of the focus it had', () => {
            const { data, figure, tell } = cell();
            figure.focus();
            tell(() => {
                data.focused = true;
                data.point();
            });

            figure.getBoundingClientRect = box({ top: 60, bottom: 80, right: 600 });
            window.dispatchEvent(new Event('resize'));

            expect(data.hovered).toBe(false);
            expect(document.activeElement).not.toBe(figure);
        });

        it('listens to nothing once closed, nor once the row is gone', () => {
            const { data, figure, tell } = cell();
            const blur = vi.spyOn(figure, 'blur');
            tell(() => data.point());
            tell(() => data.dismiss());
            figure.getBoundingClientRect = box({ top: 60, bottom: 80, right: 600 });
            data.focused = true;

            scroll();
            expect(blur).not.toHaveBeenCalled();

            data.hovered = true;
            data.unpoint();
            data.destroy();
            vi.advanceTimersByTime(150);
            expect(data.hovered).toBe(true);
        });

        it('keeps each figure’s own, two cells on one page', () => {
            const page = {};
            const first = cell(page, { id: 'flag-tip-1' });
            const second = cell(page, { id: 'flag-tip-2', figure: { top: 300, bottom: 320, right: 600 } });
            first.tell(() => first.data.point());
            second.tell(() => second.data.point());

            first.figure.getBoundingClientRect = box({ top: 60, bottom: 80, right: 600 });
            scroll();

            expect([first.data.open, second.data.open]).toEqual([false, true]);
            expect(Object.keys(page)).toEqual([]);
        });
    });
});
