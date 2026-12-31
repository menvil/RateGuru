// The feed without pages (docs/architecture/performance.md, "The endless feed"; livewire.feed.partials.endless). As
// the visitor nears the feed's end, its component (PostFeed::more()) answers with the next posts' cards, which go
// after the last one: what is on the page already is never drawn again, so nothing under the visitor moves, a panel
// or a menu open on a card stays, and a vote on its way comes back to its card.
//
// The component keeps which posts it has shown, so none comes twice and none is left out, however the feed changes
// while it is looked through. A post deleted or hidden is taken off the page here, and a count of comments put on its
// card, for the same reason: drawing the feed again would bring the visitor back to its beginning.
//
// Only the cards near the screen are drawn, however long the feed grows; the rest wait in boxes of their height for
// the visitor to come back near (feed-window.js).

import { leaveUntold } from './failed-requests.js';
import { feedWindow, markupOf, NEAR } from './feed-window.js';

// How far before the feed's end the next posts are asked for: about two phone screens, so that on a slow connection
// they are in by the time the end is.
const AHEAD = '1600px';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgEndlessFeed', () => ({
        loading: false,
        // Whether the button asked for what is on its way, and not the feed by itself alone.
        pressed: false,
        watcher: null,
        unhook: null,
        // The cards drawn on each side of the screen, and the post open in the panel, as the cards hear it
        // (post-selected, clear-selected-post): undefined until the page tells of one.
        near: NEAR,
        selection: undefined,
        keeper: null,

        init() {
            // Whoever only scrolls is told nothing of an answer that failed — a deploy under way, a session that ran
            // out — by a dialog over the feed: the button is there to ask again, and then it is told
            // (failed-requests.js).
            this.unhook = this.$wire.$interceptMessage('more', ({ onError }) => onError(({ response, preventDefault }) => {
                if (! this.pressed) {
                    leaveUntold(response);
                    preventDefault();
                }
            }));

            this.watcher = new IntersectionObserver((entries) => {
                // Several at once when the end came near and went, or was watched anew, in one frame: the last is how
                // it is now.
                if (entries.at(-1).isIntersecting) {
                    this.more();
                }
            }, { rootMargin: `0px 0px ${AHEAD} 0px` });
            this.watcher.observe(this.$refs.end);

            // A feed that was over goes on again — a hidden post put back: its end is near already.
            this.$watch('$wire.hasMore', (more) => more && this.watchAnew());

            this.keeper = feedWindow(this.$refs.posts, { near: () => this.near, selection: () => this.selection });
        },

        // The visitor may leave the page while the next posts are on their way: what comes then finds no watcher, and
        // no feed to go into.
        destroy() {
            this.unhook?.();
            this.watcher?.disconnect();
            this.watcher = null;
            this.keeper?.stop();
            this.keeper = null;
        },

        // The watcher tells of a change alone. Asked anew, it tells where the end is now: still near after a few
        // short cards, or on a tall screen.
        watchAnew() {
            this.$nextTick(() => {
                this.watcher?.unobserve(this.$refs.end);
                this.watcher?.observe(this.$refs.end);
            });
        },

        async more(pressed = false) {
            if (this.loading) {
                // Pressed as the feed had just asked by itself: that answer is the press's too, failed or not.
                this.pressed ||= pressed;

                return;
            }

            if (this.watcher === null || ! this.$wire.hasMore) {
                return;
            }

            const last = this.$refs.posts.lastElementChild;
            this.pressed = pressed;
            this.loading = true;

            try {
                const cards = await this.$wire.more();

                if (this.watcher === null) {
                    return;
                }

                this.put(cards);
            } catch (_) {
                // The button is there to ask again; by itself the feed asks when its end comes near anew.
                return;
            } finally {
                this.loading = false;
            }

            // The button left while it worked, and the focus with it: whoever pressed it is taken to the first of the
            // posts it brought.
            if (this.pressed) {
                last?.nextElementSibling?.querySelector('[data-post-card-open]')?.focus({ preventScroll: true });
            }

            this.watchAnew();
        },

        // The cards after the last one — those the component has among the posts shown, and not on the page already. A
        // feed drawn again from its beginning in the answer that brought them (PostFeed::refreshAfterUpload()) shows
        // its first page alone, all of it on the page: a card read before the feed went back may be of a post that
        // has moved up into that page since, and the rest are still to come.
        put(html) {
            const shown = new Set(this.$wire.shown);
            const answer = document.createElement('template');
            answer.innerHTML = html;
            const cards = [...answer.content.children].filter((card) => shown.has(Number(card.dataset.postId)) && ! this.card(card.dataset.postId));

            this.$refs.posts.append(...cards);
            this.keeper?.changed();
        },

        // Drawn again from its beginning, where the post just uploaded is.
        startOver() {
            window.scrollTo({ top: 0 });
            this.watchAnew();
            this.keeper?.changed();
        },

        // A post's card, or the box keeping it while it is far from the screen.
        card(postId) {
            const id = Number(postId);

            return this.$refs.posts.querySelector(`:scope > [data-post-id="${id}"], :scope > [data-feed-kept="${id}"]`);
        },

        // A post deleted or hidden leaves the page; with the last one the component draws what to say instead.
        take(postId) {
            this.card(postId)?.remove();
            this.keeper?.changed();
        },

        // The count as the site wrote it for the reader's language, on a kept card's copy too.
        count({ postId, shown, label }) {
            const card = this.card(postId);
            const markup = card ? markupOf(card) : null;

            markup?.querySelector('[data-comments-count]')?.replaceChildren(shown);
            markup?.querySelector('[data-comments-label]')?.replaceChildren(label);
        },
    }));
});
