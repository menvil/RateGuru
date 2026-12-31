// The theme a game's page opened in, from its root's data-theme: dark, or else light.
export function openedTheme(dataTheme) {
    return dataTheme === 'dark' ? 'dark' : 'light';
}

/*
 * The theme of the game's page in an editor pane's frame — the step preview beside a game flow's canvas
 * (filament.pages.game-flow) and the live preview of a game's content (filament.pages.games.content.live-preview):
 * shown light or dark as chosen, the one it opened in until one is. The pane applies it each time it is chosen
 * (its x-init), and the frame each time it loads (filament.pages.games.phone); the pane keeps it from one step or round
 * to the next.
 */
export const gameFrameTheme = () => ({
    theme: null,
    apply() {
        const root = this.$refs.frame?.contentDocument?.documentElement;

        if (! root) {
            return;
        }

        this.theme ??= openedTheme(root.dataset.theme);
        root.dataset.theme = this.theme;
    },
});
