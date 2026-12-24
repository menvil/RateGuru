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
// Whether asked for or there already, it is washed with colour for a moment, to be found at a glance (app.css).

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgCommentsSection', () => ({
        init() {
            this.follow = () => this.revealLinked();
            // Another comment's link on the same page changes the address alone.
            window.addEventListener('hashchange', this.follow);
            this.revealLinked();
        },

        destroy() {
            window.removeEventListener('hashchange', this.follow);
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

            // Only while the focus is where the button left it — on the button, or let fall to the page as the button
            // was disabled for the answer: a viewer who went on to something else meanwhile, a reply of the same
            // thread included, keeps their place.
            const focused = document.activeElement;
            const focusFollows = focused === null || focused === document.body || focused === button;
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
