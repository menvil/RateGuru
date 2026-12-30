import { beforeEach, describe, expect, it, vi } from 'vitest';
import { focusLost, overlay } from '../../../resources/js/admin/overlay.js';
import { component, html } from '../support.js';

describe('the layer under a dialog or a drawer', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    it('knows the focus is lost only when its opener has gone and nothing holds it', () => {
        const opener = html('<button></button>');
        const gone = document.createElement('button');
        const field = html('<input>');

        expect(focusLost(opener, document.body, document.body)).toBe(false);
        expect(focusLost(gone, field, document.body)).toBe(false);
        expect(focusLost(gone, document.body, document.body)).toBe(true);
        expect(focusLost(null, null, document.body)).toBe(true);
    });

    it('hides at once on dismissing, and tells the screen', () => {
        const layer = component(overlay({ asks: false }));

        layer.dismiss();

        expect(layer.closing).toBe(true);
        expect(layer.$dispatch).toHaveBeenCalledWith('dismiss');
    });

    it('only tells the screen when the screen asks first', () => {
        const layer = component(overlay({ asks: true }));

        layer.dismiss();

        expect(layer.closing).toBe(false);
        expect(layer.$dispatch).toHaveBeenCalledWith('dismiss');
    });

    it('tells nothing once it is closing, and hides without a word', () => {
        const layer = component(overlay({ asks: false }));

        layer.hide();
        layer.dismiss();

        expect(layer.closing).toBe(true);
        expect(layer.$dispatch).not.toHaveBeenCalled();
    });

    it('gives the focus to the page’s heading once it has gone with the control that opened it', () => {
        html('<h1>Elsewhere</h1>');
        const heading = html('<main><h1>Tags</h1></main>').firstElementChild;
        const opener = html('<button>Delete</button>');
        opener.focus();
        const layer = component(overlay({ asks: false }));

        opener.remove();
        layer.destroy();
        vi.advanceTimersByTime(49);
        expect(document.activeElement).not.toBe(heading);

        vi.advanceTimersByTime(1);
        expect(document.activeElement).toBe(heading);
        expect(heading.getAttribute('tabindex')).toBe('-1');
    });

    // A layer opened from a button that is gone once it closes: a row the dialog deleted.
    const openedFromGone = () => {
        const opener = html('<button>Delete</button>');
        opener.focus();
        const layer = component(overlay({ asks: false }));
        opener.remove();

        return layer;
    };

    it('takes any heading on a page without a main one, and none on a page without', () => {
        const heading = html('<h1>Tags</h1>');

        openedFromGone().destroy();
        vi.advanceTimersByTime(50);
        expect(document.activeElement).toBe(heading);

        heading.remove();
        openedFromGone().destroy();
        expect(() => vi.advanceTimersByTime(50)).not.toThrow();
        expect(document.activeElement).toBe(document.body);
    });

    it('leaves the focus where the trap gave it back', () => {
        const heading = html('<main><h1>Tags</h1></main>').firstElementChild;
        const opener = html('<button>Delete</button>');
        opener.focus();
        const layer = component(overlay({ asks: false }));

        layer.destroy();
        vi.advanceTimersByTime(50);

        expect(document.activeElement).toBe(opener);
        expect(heading.hasAttribute('tabindex')).toBe(false);
    });
});
