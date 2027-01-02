import { typingIn } from './email-first.js';

// A post's comments (livewire.comments.comments-section; docs/architecture/performance.md, "Replies on demand"): what
// the section asks of its component beyond drawing itself again.
//
// "Show more replies" brings the rest of one thread alone. CommentsSection::showAllReplies() answers with that
// thread's replies, drawn as the section draws them (livewire.comments.partials.replies), and they go into the
// thread's list here: nothing else on the page is drawn again or sent, so an open menu, a reply being written and a
// vote on its way elsewhere stay. A reply the page shows already stays the very element it was, its voting with it;
// what the answer adds goes around it, in the answer's order, so the list is what the section would have drawn, and
// drawing the section again later — a new order, "View more", a reply posted — finds it so.
//
// A link to a comment the page was drawn without (`#comment-{id}`) asks the component for it (revealComment()): a
// reply past the first few of its thread, or a thread past those listed. The fragment never reaches the server.
// Whether asked for or there already, it is washed with colour for a moment, to be found at a glance
// (resources/css/site/comment-arrived.css).
//
// A vote on a comment goes to the section too (CommentsSection::voteOnComment()), heard once for every button in it, and
// the buttons drawn anew take the place of that comment's own. They are off while the vote is on its way.
//
// Reply, and the comment button under a post, put the cursor where the words go: whoever presses one goes on to write.

// Whether the focus is still where pressing the button left it: on the button, or on whatever holds it — the page, a
// panel, the comment — in a browser that gives a pressed button no focus, or once the button is disabled or gone. A
// viewer who went on to something else meanwhile keeps their place.
const stillAt = (button) => [null, document.body].includes(document.activeElement) || document.activeElement.contains(button);

// A phone brings up its keyboard only for a field given the focus in the tap itself, and keeps it up while the focus
// goes on to another field. The field of a reply comes with the server's answer, so this one, out of sight, holds the
// keyboard until then. It stands level with the button, for the page not to scroll, and in the panel that keeps the
// focus to itself, if there is one.
const holdKeyboard = (button) => {
    if (! window.matchMedia('(pointer: coarse)').matches) {
        return null;
    }

    const holder = button.closest('[role="dialog"]') ?? document.body;
    const field = document.createElement('input');

    field.tabIndex = -1;
    field.setAttribute('aria-hidden', 'true');
    // 16 px: a smaller field makes an iPhone zoom in.
    field.style.cssText = 'position: absolute; inset-inline-start: 0; width: 1px; height: 1px; opacity: 0; font-size: 16px; pointer-events: none;';
    field.style.top = `${button.getBoundingClientRect().top - holder.getBoundingClientRect().top + holder.scrollTop}px`;
    holder.append(field);
    field.focus({ preventScroll: true });

    return field;
};

// The comment button leads to the comments, and a member goes on to write one: the cursor goes into their field, the
// scroll there left to the button. A guest's field takes no words from them (comment-form), and is not marked. A post
// opened from its card comes with the server's answer, and whoever is typing elsewhere by then — in the search — types
// on there.
window.rgWriteComment = (within) => {
    if (! typingIn(document.body)) {
        within?.querySelector('[data-comment-field]')?.focus({ preventScroll: true });
    }
};

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgCommentsSection', () => ({
        // The comments a vote of the viewer's is on its way to.
        voting: new Set(),

        init() {
            // Back to a page Livewire kept (wire:navigate) as it was left, a vote still on its way: no answer comes to
            // it here.
            this.$root.querySelectorAll('[data-comment-voting][data-held]').forEach((voting) => this.hold(voting, false));

            this.follow = () => this.revealLinked();
            // Another comment's link on the same page changes the address alone.
            window.addEventListener('hashchange', this.follow);
            this.revealLinked();
        },

        destroy() {
            window.removeEventListener('hashchange', this.follow);
        },

        // A comment's vote buttons, off while its vote is on its way; marked, to tell them from buttons the viewer
        // may not press at all.
        hold(voting, held) {
            voting?.toggleAttribute('data-held', held);
            voting?.querySelectorAll('button[value]').forEach((button) => {
                button.disabled = held;
            });
        },

        revealLinked() {
            const linked = window.location.hash.match(/^#comment-(\d+)$/);
            // In this section: the same post's comments can be on the page twice (the feed's panel beside the list,
            // and its overlay on a narrow screen), and the other may hold the comment this one was drawn without.
            const target = () => linked && this.$root.querySelector(`#${CSS.escape(`comment-${linked[1]}`)}`);
            const wash = () => {
                const comment = target();
                comment?.classList.remove('rg-comment-arrived');
                // Laid out without it, so one washed before is washed anew.
                void comment?.offsetWidth;
                comment?.classList.add('rg-comment-arrived');
            };

            if (! linked) {
                return;
            }

            if (target()) {
                wash();

                return;
            }

            this.$wire.revealComment(Number(linked[1]))
                // Only while the address still points at it: a viewer who followed another link meanwhile stays
                // there.
                .then(() => {
                    if (window.location.hash === linked[0]) {
                        target()?.scrollIntoView({ block: 'center' });
                        wash();
                    }
                })
                .catch(() => {});
        },

        async reply(comment, button) {
            // The section by the button, not this.$root: the comment around the button has data of its own.
            const section = button.closest('[data-testid="comments-section"]');
            const field = () => section.querySelector(`[data-reply-field="${Number(comment)}"]`);

            // Open already: on with what is being written, which opening it anew would wipe.
            if (field()) {
                field().focus();

                return;
            }

            const keyboard = holdKeyboard(button);

            try {
                await this.$wire.startReply(Number(comment));

                // The first letters, typed before the field was there.
                if (field() && keyboard?.value) {
                    field().value = keyboard.value;
                    field().dispatchEvent(new Event('input', { bubbles: true }));
                }

                if (document.activeElement === keyboard || stillAt(button)) {
                    field()?.focus();
                }
            } catch (_) {
                // Nothing opened: the button stays, to ask again.
            } finally {
                keyboard?.remove();
            }
        },

        async votePressed(event) {
            const button = event.target.closest('[data-comment-voting] button[value]');

            if (button === null || button.disabled) {
                return;
            }

            const comment = Number(button.closest('[data-comment-voting]').dataset.commentVoting);

            // Once more before the answer would take the vote back, the section having drawn the buttons anew
            // meanwhile.
            if (this.voting.has(comment)) {
                return;
            }

            const focused = document.activeElement === button;
            // Found again each time: the section may be drawn anew, or the comment gone from it, before the answer.
            const shown = () => this.$root.querySelector(`[data-comment-voting="${comment}"]`);

            this.voting.add(comment);
            this.hold(shown(), true);

            try {
                const html = await this.$wire.voteOnComment(comment, button.value);

                if (shown()) {
                    window.Alpine.morph(shown(), html);
                }
            } catch (_) {
                // Not cast: the page tells of it (failed-requests.js), and the buttons are there to press again.
                this.hold(shown(), false);
            } finally {
                this.voting.delete(comment);
            }

            // A button turned off lets go of the focus: back to it, for whoever votes by the keyboard.
            if (focused && stillAt(button)) {
                button.focus({ preventScroll: true });
            }
        },

        async showRestOfThread(thread, button) {
            let html;

            try {
                html = await this.$wire.showAllReplies(Number(thread));
            } catch (_) {
                // The button stays, to ask again.
                return;
            }

            // This section's list: the same post's comments can be on the page twice (the feed's panel beside the
            // list, and its overlay on a narrow screen), each section with lists of the same ids.
            const list = this.$root.querySelector(`#${CSS.escape(`comment-replies-${Number(thread)}`)}`);

            if (! html || ! list) {
                return;
            }

            // Asked before the answer takes the button away.
            const focusFollows = stillAt(button);
            const first = this.put(list, html);

            // A thread whose every reply went meanwhile: no list, as the section draws it.
            if (! list.querySelector(':scope > *')) {
                list.remove();

                return;
            }

            // The button left with the answer, and the focus with it: whoever pressed it goes on from the first reply
            // it brought.
            if (focusFollows) {
                first?.focus();
            }
        },

        // The answer into the list, keeping each reply already there where the answer has it, and taking away what
        // the answer has not: the button, and a reply gone meanwhile. Returns the first reply added.
        put(list, html) {
            const answer = document.createElement('template');
            answer.innerHTML = html;

            let cursor = list.firstChild;
            let first = null;
            const removeUpTo = (end) => {
                while (cursor && cursor !== end) {
                    const next = cursor.nextSibling;
                    cursor.remove();
                    cursor = next;
                }
            };

            for (const node of [...answer.content.childNodes]) {
                const kept = node.nodeType === Node.ELEMENT_NODE && node.id !== ''
                    ? list.querySelector(`:scope > #${CSS.escape(node.id)}`)
                    : null;

                if (kept === null) {
                    list.insertBefore(node, cursor);
                    first ??= node.nodeType === Node.ELEMENT_NODE && node.tagName === 'ARTICLE' ? node : null;

                    continue;
                }

                if (cursor !== null && (kept === cursor || cursor.compareDocumentPosition(kept) & Node.DOCUMENT_POSITION_FOLLOWING)) {
                    removeUpTo(kept);
                } else {
                    list.insertBefore(kept, cursor);
                }

                cursor = kept.nextSibling;
            }

            removeUpTo(null);

            return first;
        },
    }));
});
