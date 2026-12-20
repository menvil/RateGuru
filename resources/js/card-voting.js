// A post card's votes, kept by the card itself (docs/architecture/performance.md, "One voting per list"). The
// server draws the card's arrows and its rating questions with the card. A vote goes to the list's one voting
// component (livewire:voting.card-voting) with the card's post, and the part it draws anew takes the place of the
// card's own, morphed, so the button pressed keeps the focus. While a vote is on its way its buttons are disabled,
// as the post's own component disabled them.
//
// A card hears a vote on its post elsewhere — the open panel, or the same post's other card — by the events named
// for the post (`post-voted.{post}`, `rating-voted.{post}.{question}`), and asks for that part as it is now. Its own
// vote's events come while it waits for that vote's answer, which already draws what they would.
//
// Used as part of a card's x-data: `{ ...rgCardVoting(postId), … }`.

const VOTING = 'voting.card-voting';

const voting = () => window.Livewire.getByName(VOTING)[0] ?? null;

// The part drawn anew, put in place of the card's own. Nothing for a request that failed: Livewire tells of it, and
// the card keeps what it showed.
const draw = (element, html) => {
    if (element && typeof html === 'string' && html !== '') {
        window.Alpine.morph(element, html);
    }
};

window.rgCardVoting = function (postId) {
    let card = null;
    const stops = [];

    const arrows = () => card?.querySelector('[data-card-arrows]') ?? null;
    const question = (key) => [...(card?.querySelectorAll('[data-card-question]') ?? [])].find((el) => el.dataset.cardQuestion === key) ?? null;

    return {
        votePending: false,
        answerPending: {},

        init() {
            card = this.$el;

            const listen = (name, listener) => {
                window.addEventListener(name, listener);
                stops.push(() => window.removeEventListener(name, listener));
            };

            listen(`post-voted.${postId}`, () => this.votePending || this.redrawArrows());

            card.querySelectorAll('[data-card-question]').forEach((el) => {
                const key = el.dataset.cardQuestion;

                this.answerPending[key] = false;
                listen(`rating-voted.${postId}.${key}`, () => this.answerPending[key] || this.redrawQuestion(key));
            });
        },

        destroy() {
            stops.forEach((stop) => stop());
        },

        async castVote(type) {
            const component = voting();

            if (component === null || this.votePending) {
                return;
            }

            this.votePending = true;

            try {
                draw(arrows(), await component.vote(postId, type));
            } catch (_) {
                // Told by Livewire; the arrows stay as they were.
            } finally {
                this.votePending = false;
            }
        },

        async answerQuestion(key, optionId) {
            const component = voting();

            if (component === null || this.answerPending[key]) {
                return;
            }

            this.answerPending[key] = true;

            try {
                draw(question(key), await component.answer(postId, key, optionId));
            } catch (_) {
                // Told by Livewire; the question stays as it was.
            } finally {
                this.answerPending[key] = false;
            }
        },

        async redrawArrows() {
            try {
                draw(arrows(), await voting()?.arrows(postId));
            } catch (_) {
                // The arrows stay as they were.
            }
        },

        async redrawQuestion(key) {
            try {
                draw(question(key), await voting()?.question(postId, key));
            } catch (_) {
                // The question stays as it was.
            }
        },
    };
};
