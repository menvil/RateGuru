// Whether the focus has nowhere to be once an overlay has gone and its trap has let go: the control that opened it
// (`opener`) has left the page, and nothing holds the focus (`active`, the page's body when nothing does).
export function focusLost(opener, active, body) {
    return ! (opener?.isConnected || (active && active !== body));
}

/*
 * The layer under the confirmation dialog and the drawer (x-admin.ui.overlay): open for as long as it is rendered.
 * dismiss() hides it at once and dispatches `dismiss` for the screen to forget it — with `asks`, it only dispatches,
 * and the screen closes it or asks first; hide() hides it without a word. Gone, it gives the focus to the page's
 * heading when the control that opened it has gone too.
 *
 * The layer passes whether it asks.
 */
export const overlay = (config) => ({
    closing: false,
    opener: document.activeElement,
    hide() {
        this.closing = true;
    },
    dismiss() {
        if (this.closing) {
            return;
        }

        if (! config.asks) {
            this.hide();
        }

        this.$dispatch('dismiss');
    },
    destroy() {
        const opener = this.opener;

        // Once the trap has returned focus, or found nothing to return it to.
        setTimeout(() => {
            if (! focusLost(opener, document.activeElement, document.body)) {
                return;
            }

            const heading = document.querySelector('main h1') ?? document.querySelector('h1');

            heading?.setAttribute('tabindex', '-1');
            heading?.focus();
        }, 50);
    },
});
