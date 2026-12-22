// The feed without pages (docs/architecture/performance.md, "The endless feed"; livewire.feed.partials.endless). As
// the visitor nears the feed's end, its component (PostFeed::more()) answers with the next posts' cards, which go
// after the last one: what is on the page already is never drawn again, so nothing under the visitor moves, a panel
// or a menu open on a card stays, and a vote on its way comes back to its card.
//
// The component keeps which posts it has shown, so none comes twice and none is left out, however the feed changes
// while it is looked through. A post deleted or hidden is taken off the page here, and a count of comments put on its
// card, for the same reason: drawing the feed again would bring the visitor back to its beginning.

// How far before the feed's end the next posts are asked for: about two phone screens, so that on a slow connection
// they are in by the time the end is.
const AHEAD = '1600px';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgEndlessFeed', () => ({
        loading: false,
        watcher: null,

        init() {
            this.watcher = new IntersectionObserver((entries) => {
                // Several at once when the end came near and went, or was watched anew, in one frame: the last is how
                // it is now.
                if (entries.at(-1).isIntersecting) {
                    this.more();
                }
            }, { rootMargin: `0px 0px ${AHEAD} 0px` });
            this.watcher.observe(this.$refs.end);
        },

        destroy() {
            this.watcher?.disconnect();
        },

        // The watcher tells of a change alone. Asked anew, it tells where the end is now: still near after a few
        // short cards, or on a tall screen.
        watchAnew() {
            this.$nextTick(() => {
                this.watcher.unobserve(this.$refs.end);
                this.watcher.observe(this.$refs.end);
            });
        },

        async more() {
            if (this.loading || ! this.$wire.hasMore) {
                return;
            }

            // The button leaves while it works, and the focus with it: whoever pressed it is taken to the first of the
            // posts it brought.
            const pressed = document.activeElement === this.$refs.more;
            const last = this.$refs.posts.lastElementChild;
            this.loading = true;

            try {
                this.$refs.posts.insertAdjacentHTML('beforeend', await this.$wire.more());
            } catch (_) {
                // Livewire tells of it; the button is there to try again, and nothing asks by itself meanwhile.
                return;
            } finally {
                this.loading = false;
            }

            if (pressed) {
                last?.nextElementSibling?.querySelector('[data-post-card-open]')?.focus({ preventScroll: true });
            }

            this.watchAnew();
        },

        // Drawn again from its beginning, where the post just uploaded is.
        startOver() {
            window.scrollTo({ top: 0 });
            this.watchAnew();
        },

        card(postId) {
            return this.$refs.posts.querySelector(`:scope > [data-post-id="${Number(postId)}"]`);
        },

        // A post deleted or hidden leaves the page; with the last one the component draws what to say instead.
        take(postId) {
            this.card(postId)?.remove();
        },

        count({ postId, count, label }) {
            const card = this.card(postId);

            card?.querySelector('[data-comments-count]')?.replaceChildren(String(count));
            card?.querySelector('[data-comments-label]')?.replaceChildren(label);
        },
    }));
});
