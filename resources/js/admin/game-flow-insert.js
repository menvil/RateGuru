import { windowBars } from './placement.js';

// On a phone, where the steps that fit beside a connector's + open: under the +, their top `top` down the window, or
// over it when the room under it is too short for their `height` and the room over it longer — their foot 16 above the
// +'s middle, 32 over where their top would be — between `ceiling` and `floor`. Says whether they open upward and how
// tall they may be.
export function narrowPanelRoom(top, height, { ceiling, floor }) {
    const below = floor - top;
    const above = top - 32 - ceiling;
    const upward = height > below && above > below;

    return { upward, maxHeight: Math.max(0, upward ? above : below) };
}

// Beside the +, how far up (less than 0) or down the panel whose box is `box` moves to be whole between `ceiling` and
// `floor`: just as far as it must, and not at all when it is.
export function panelShift(box, { ceiling, floor }) {
    return box.bottom > floor ? floor - box.bottom : (box.top < ceiling ? ceiling - box.top : 0);
}

/*
 * The steps that fit beside a connector's + on a game flow's canvas (filament.pages.games.flow.insert), once it is
 * open: always between the bars kept at the window's top and foot, 8 from them, scrolling inside when it is taller than
 * the room it has. Beside the + it moves up or down just as far as it must; under the + on a phone, it opens over it
 * when the room under it is too short and the room over it longer.
 */
export const gameFlowInsert = () => ({
    fit() {
        const panel = this.$el;
        const bars = windowBars();
        const room = { ceiling: bars.ceiling + 8, floor: bars.floor - 8 };

        if (window.matchMedia('(max-width: 639.98px)').matches) {
            const { upward, maxHeight } = narrowPanelRoom(panel.getBoundingClientRect().top, panel.offsetHeight, room);

            panel.classList.toggle('rg-admin-games__connector-panel--up', upward);
            panel.style.maxHeight = `${maxHeight}px`;

            return;
        }

        panel.style.maxHeight = `${Math.max(0, room.floor - room.ceiling)}px`;
        const shift = panelShift(panel.getBoundingClientRect(), room);

        panel.style.translate = shift === 0 ? '' : `0 ${Math.round(shift)}px`;
    },
});
