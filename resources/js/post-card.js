// A post card's own state (x-feed.post-card): whether it is the post open in the drawer, its actions menu and its
// delete dialog, the message a refused vote leaves under it, and its votes (rgCardVoting, card-voting.js).
//
// The card hears the page's events here, as listeners its data adds and takes away, rather than by an
// `x-on:….window` attribute for each: a page of the feed draws a dozen cards and more, and every one of those
// attributes was written for its card's own post, so the browser read and compiled each anew for each card.
//
// `x-data="rgPostCard(postId, selected)"`; a card drawn for a post not saved yet (a preview) has no post id, and no
// votes.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgPostCard', (postId = null, selected = false) => {
        const voting = postId === null ? null : window.rgCardVoting(postId);
        const stops = [];

        const listen = (name, listener) => {
            window.addEventListener(name, listener);
            stops.push(() => window.removeEventListener(name, listener));
        };

        return {
            ...(voting ?? {}),
            postMenuOpen: false,
            deleteOpen: false,
            postVoteError: '',
            menuId: null,
            selected,

            init() {
                voting?.init.call(this);
                this.menuId = this.$id('post-actions-menu');

                // The card of the post open in the drawer is marked as the selection happens, without the list
                // being drawn again for it.
                listen('post-selected', (event) => {
                    this.selected = event.detail.postId === postId;
                });
                listen('clear-selected-post', () => {
                    this.selected = false;
                });
                listen('post-vote-error', (event) => {
                    if (event.detail.postId === postId) {
                        this.postVoteError = event.detail.message;
                    }
                });
                listen('post-voted', (event) => {
                    if (event.detail.postId === postId) {
                        this.postVoteError = '';
                    }
                });
                listen('keydown', (event) => {
                    if (event.key === 'Escape') {
                        this.postMenuOpen = false;
                    }
                });
                // Another menu opening on the page closes this card's.
                listen('dropdown-opened', (event) => {
                    if (event.detail !== this.menuId) {
                        this.postMenuOpen = false;
                    }
                });
            },

            destroy() {
                voting?.destroy.call(this);
                stops.forEach((stop) => stop());
            },

            // A question's answers share one listener, on their row (x-voting.rating-options): the button pressed
            // carries its answer as its value. A press between the answers finds no button, which the row does not
            // contain. A disabled one answers nothing; while an answer is on its way, the row disables them all.
            answerPressed(event, key) {
                const button = event.target.closest('button[value]');

                if (! event.currentTarget.contains(button) || button.matches(':disabled')) {
                    return;
                }

                this.answerQuestion?.(key, Number(button.value));
            },
        };
    });
});
