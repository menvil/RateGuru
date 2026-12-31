import { openedTheme } from './game-frame-theme.js';

// How far a game's Preview draws the game down to fit a stage `width` wide: the phone (402 wide) or the desktop's
// browser window (1000), with 24 either side; never over its own size, nor under a fifth of it.
export function stageScale(width, view) {
    return Math.max(0.2, Math.min(1, (width - 48) / (view === 'mobile' ? 402 : 1000)));
}

// The device Preview draws for the view picked (mobile or desktop) and, on the desktop, the display (a browser
// window, or the whole page).
export function previewDevice(view, display) {
    return view === 'mobile' ? 'mobile' : (display === 'page' ? 'page' : 'desktop');
}

/*
 * A game's Preview (filament.pages.game-preview): the game on the stage in a frame, light or dark, on a phone or a
 * desktop, in a browser window or as the whole page, fitted to the stage; Journey marks the step on screen as the frame
 * moves through the flow, Restart plays it again and Fullscreen lays it over the window.
 *
 * The page passes the view and the display it was drawn with.
 */
export const gamePreview = (config) => ({
    fs: false,
    theme: null,
    step: null,
    view: config.view,
    display: config.display,
    scale: 1,
    // Declared here, so Alpine keeps it on Preview rather than on the page's component around it: what watches the
    // step on screen in the page the frame loaded last.
    observer: null,
    // Run once, by the page's x-init: never by init(), which runs again each time the view or the display draws the
    // page anew with new ones.
    start() {
        this.$watch('theme', () => this.apply());
        this.$watch('view', (value) => {
            this.fit();
            this.$wire.set('device', previewDevice(value, this.display));
        });
        this.$watch('display', (value) => this.$wire.set('device', value === 'page' ? 'page' : 'desktop'));
        // Fitted on the next frame, so the frame's new size never feeds back into the same observation.
        new ResizeObserver(() => requestAnimationFrame(() => this.fit())).observe(this.$refs.body);

        // A frame that finished before this page's scripts ran has fired its load already, and nothing would read it.
        if (this.$refs.frame?.contentDocument?.readyState === 'complete' && this.$refs.frame.contentWindow.location.href !== 'about:blank') {
            this.apply();
        }
    },
    restart() {
        // eslint-disable-next-line no-self-assign -- the frame given its address again loads it again
        this.$refs.frame.src = this.$refs.frame.src;
    },
    apply() {
        const root = this.$refs.frame?.contentDocument?.documentElement;

        if (! root) {
            return;
        }

        this.theme ??= openedTheme(root.dataset.theme);
        root.dataset.theme = this.theme;

        // Journey marks the step on screen as the frame moves through the flow.
        const read = () => {
            this.step = root.querySelector('[data-testid=game-page]')?.dataset.step || null;
        };

        read();
        this.observer?.disconnect();
        this.observer = new MutationObserver(read);
        this.observer.observe(root, { subtree: true, childList: true, attributes: true, attributeFilter: ['data-step'] });
    },
    fit() {
        const stage = this.$refs.stage;

        if (! stage) {
            return;
        }

        const scale = stageScale(stage.clientWidth, this.view);

        if (Math.abs(scale - this.scale) > 0.001) {
            this.scale = scale;
        }
    },
});
