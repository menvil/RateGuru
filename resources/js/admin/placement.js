/*
 * Where the admin's menus, lists and panels open beside the control that opens them: the room between the bars kept
 * at the window's top and foot, and the arithmetic of placing a panel in it.
 */

// Where the window's room starts and ends between the bars kept at its top and foot ([data-admin-ceiling],
// [data-admin-floor]).
export function windowBars() {
    return {
        ceiling: Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom)),
        floor: Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top)),
    };
}

// Whether a panel `height` tall opens over its trigger's box rather than under it — when the room under it is too
// short and the room over it longer, between `ceiling` and `floor` — and the most it may be tall in the room it opens
// into: never more than `most`, its stylesheet's own.
export function panelRoom(box, { ceiling, floor }, height, most) {
    const below = floor - box.bottom - 16;
    const above = box.top - ceiling - 16;
    const upward = height > below && above > below;

    return { upward, maxHeight: Math.max(0, Math.min(most, upward ? above : below)) };
}

// How far a panel whose sides are `left` and `right` moves along to be whole inside a window `width` wide, 16 from each
// side: left by as far as it passes the right one, never past the left one, and right as far as a panel opening
// leftwards passes the left one.
export const sideShift = ({ left, right }, width) => Math.max(16 - left, Math.min(0, width - 16 - right));

// Puts a panel under its trigger, or over it when the room under it is too short and the room over it longer; never
// taller than the room it opens into, scrolling inside instead, whatever it comes to hold while open. Says whether it
// opens upward.
export function placePanel(trigger, panel, bars) {
    const box = trigger.getBoundingClientRect();

    panel.style.maxHeight = '';
    // Its own most height, where its stylesheet sets one.
    const most = parseFloat(getComputedStyle(panel).maxHeight) || Infinity;
    const { upward, maxHeight } = panelRoom(box, bars, panel.offsetHeight, most);
    panel.style.maxHeight = `${maxHeight}px`;

    return upward;
}
