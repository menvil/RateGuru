// The game page's own behaviour (resources/views/livewire/games/steps), which
// only the game page loads, in its head (livewire.games.play-game). A game page
// that wire:navigate brings in runs it after Alpine has started: what it
// registers is registered at once then, before Alpine draws the page.
//
// A game round on the page (game.blade.php).
// A pick is marked the moment it is made and sent to the server with the round
// on screen, which judges it; once revealed, the Next button fills like a timer
// and moves on by itself when the round is set to, or waits to be pressed.
const register = () => {
    window.Alpine.data('rgGameRound', ({ round, revealed, auto, seconds }) => ({
        picked: null,
        progress: 0,
        frame: null,
        // Next pressed, the next round on its way: the button says so and takes no second press.
        // The next round is drawn under another key, so it starts afresh; a request that fails gives
        // the button back.
        moving: false,
        // This pair's pictures are in, or will not come: the next pair's may be fetched without slowing them.
        pairDrawn: false,

        init() {
            const pictures = [...this.$root.querySelectorAll('.rg-game__pair img')];
            const settled = (picture) => picture.complete || new Promise((resolve) => {
                picture.addEventListener('load', resolve, { once: true });
                picture.addEventListener('error', resolve, { once: true });
            });

            Promise.all(pictures.map(settled)).then(() => {
                this.pairDrawn = true;
            });

            if (! revealed || ! auto) {
                return;
            }

            const started = performance.now();
            const duration = Math.max(0.5, seconds) * 1000;
            const tick = (now) => {
                this.progress = Math.min(100, ((now - started) / duration) * 100);

                if (this.progress >= 100) {
                    this.next();

                    return;
                }

                this.frame = requestAnimationFrame(tick);
            };

            this.frame = requestAnimationFrame(tick);
        },

        destroy() {
            if (this.frame !== null) {
                cancelAnimationFrame(this.frame);
            }
        },

        choose(position) {
            if (revealed || this.picked !== null) {
                return;
            }

            this.picked = position;

            // A pick that brings no reveal back — refused, held by the rate
            // limit, or failed — leaves the round open to another tap. A reveal
            // draws the round anew under another key, so this one is gone.
            const wire = this.$wire;
            const reopen = () => {
                if (wire.reveal === null) {
                    this.picked = null;
                }
            };

            wire.choose(position, round).then(reopen, reopen);
        },

        next() {
            if (this.moving) {
                return;
            }

            if (this.frame !== null) {
                cancelAnimationFrame(this.frame);
                this.frame = null;
            }

            this.moving = true;
            const stay = () => {
                this.moving = false;
            };

            this.$wire.next().then(stay, stay);
        },
    }));

    // A game's headline (x-games.headline) sized to its column: up to 80
    // characters on one line, more on two — as large as fills the column's
    // width, from 18px up to the size's own ceiling (--rg-game-line-cap). The
    // text is measured on one line at 100px and scaled to the width it has;
    // two lines get twice the width, and come down a step at a time while
    // they still break onto a third. Below 18px it wraps as it will. The size
    // CSS guesses from its length stands until then. A headline with no width
    // to measure, hidden or not laid out yet, is left as it was and fitted as
    // soon as it has one.
    window.Alpine.data('rgGameLine', () => {
        // What watches a headline drawn with no width, until it has one.
        let waiting = null;
        // Taken off the page: a fitting still due — the fonts arriving — finds nothing to do.
        let destroyed = false;

        const stopWaiting = () => {
            waiting?.disconnect();
            waiting = null;
        };

        return {
            init() {
                this.fit();
                document.fonts?.ready.then(() => this.fit());
            },

            destroy() {
                destroyed = true;
                stopWaiting();
            },

            fit() {
                if (destroyed) {
                    return;
                }

                const el = this.$el;
                const lines = Number(el.dataset.lines ?? 1) > 1 ? 2 : 1;
                const cap = parseFloat(getComputedStyle(el).getPropertyValue('--rg-game-line-cap')) || 64;
                const was = { whiteSpace: el.style.whiteSpace, fontSize: el.style.fontSize };

                el.style.whiteSpace = 'nowrap';
                el.style.fontSize = '100px';

                const width = el.clientWidth;
                const natural = el.scrollWidth;

                if (width <= 0 || natural <= 0) {
                    // Nothing to measure: drawn as it was, not at the size it is measured at.
                    el.style.whiteSpace = was.whiteSpace;
                    el.style.fontSize = was.fontSize;

                    // Fitted once it has a width. The watching stops first, so the size it is then given is not one
                    // more change to report (a ResizeObserver loop).
                    if (width <= 0 && waiting === null) {
                        waiting = new ResizeObserver(() => {
                            if (el.clientWidth > 0) {
                                stopWaiting();
                                this.fit();
                            }
                        });
                        waiting.observe(el);
                    }

                    return;
                }

                // Two lines never break evenly: leave room for the longer one.
                let size = Math.min(cap, Math.floor((100 * width * lines * (lines > 1 ? 0.9 : 0.98)) / natural));

                el.style.whiteSpace = lines > 1 ? 'normal' : 'nowrap';
                el.style.fontSize = `${Math.max(18, size)}px`;

                if (lines > 1) {
                    const lineHeight = () => parseFloat(getComputedStyle(el).lineHeight) || size * 1.1;

                    while (size > 18 && el.clientHeight > lineHeight() * 2.5) {
                        size -= 1;
                        el.style.fontSize = `${size}px`;
                    }
                }

                if (size < 18) {
                    el.style.whiteSpace = 'normal';
                }
            },
        };
    });
};

window.Alpine ? register() : document.addEventListener('alpine:init', register, { once: true });
