// A post card's votes, kept by the card itself (docs/architecture/performance.md, "One voting per list"). The
// server draws the card's arrows and its rating questions with the card. A vote goes to the list's one voting
// component (livewire:voting.card-voting) with the card's post, and the part it draws anew takes the place of the
// card's own, morphed, so the button pressed keeps the focus. While a vote is on its way its buttons are disabled,
// as the post's own component disabled them.
//
// A card hears a vote on its post elsewhere — the open panel, or the same post's other card — by the events named
// for the post (`post-voted.{post}`, `rating-voted.{post}.{question}`), and asks for that part as it is now.
//
// The list's voting answers a redraw in a request of its own, beside the votes, which queue one after another, so
// replies can come back in another order than they were asked: each part numbers its calls, and a reply older than
// one already drawn is dropped.
// While a vote is on its way, its own event comes back from the list's voting before its reply; any other event for
// that part — the panel's vote at the same moment — may have been saved after the reply was read, so the part is
// asked for again once the reply is in.
//
// Used as part of a card's x-data: `{ ...rgCardVoting(postId), … }`; each question watches itself
// (`watchQuestion(key)`), so a card hears the questions it has, those a list redraw brought too.

const VOTING = 'voting.card-voting';

const voting = () => window.Livewire.getByName(VOTING)[0] ?? null;

window.rgCardVoting = function (postId) {
    let card = null;
    const stops = [];
    const questions = new Set();
    // Per part — `arrows`, or `question:{key}` — the last call numbered and the newest reply drawn.
    const asked = {};
    const drawn = {};
    // Per part, while a vote on it is on its way: whether its own event came back, and whether another did.
    const heard = {};

    const arrows = () => card?.querySelector('[data-card-arrows]') ?? null;
    const question = (key) => [...(card?.querySelectorAll('[data-card-question]') ?? [])].find((el) => el.dataset.cardQuestion === key) ?? null;

    const listen = (name, listener) => {
        window.addEventListener(name, listener);
        const stop = () => window.removeEventListener(name, listener);
        stops.push(stop);

        return stop;
    };

    // One call for a part, drawn unless a newer one for the same part was drawn first. Nothing is drawn for a call
    // that failed: the page tells of it (failed-requests.js), and the card keeps what it showed.
    const ask = async (part, element, call) => {
        const turn = (asked[part] = (asked[part] ?? 0) + 1);
        let html;

        try {
            html = await call();
        } catch (_) {
            return;
        }

        if (typeof html !== 'string' || html === '' || turn < (drawn[part] ?? 0)) {
            return;
        }

        drawn[part] = turn;

        const target = element();

        if (target) {
            window.Alpine.morph(target, html);
        }
    };

    // A vote on a part heard while the card's own vote on it is on its way: the first from the list's voting is
    // that vote's own; any other is kept for when its reply is in.
    const hear = (part, event, pending, redraw) => {
        if (! pending) {
            redraw();

            return;
        }

        const state = (heard[part] ??= { own: false, other: false });

        if (! state.own && event.target === voting()?.$el) {
            state.own = true;
        } else {
            state.other = true;
        }
    };

    // A vote on a part, sent; whether another vote on it came while its reply was on its way.
    const send = async (part, element, call) => {
        heard[part] = { own: false, other: false };

        try {
            await ask(part, element, call);

            return heard[part].other;
        } finally {
            delete heard[part];
        }
    };

    return {
        votePending: false,
        answerPending: {},

        init() {
            card = this.$el;

            listen(`post-voted.${postId}`, (event) => hear('arrows', event, this.votePending, () => this.redrawArrows()));
        },

        destroy() {
            stops.forEach((stop) => stop());
        },

        // Called by each question as it is drawn: the card hears its answers from then on, for as long as the
        // question is on the card.
        watchQuestion(key) {
            if (questions.has(key)) {
                return;
            }

            questions.add(key);
            this.answerPending[key] = false;

            const stop = listen(`rating-voted.${postId}.${key}`, (event) => {
                if (question(key) === null) {
                    stop();
                    questions.delete(key);

                    return;
                }

                hear(`question:${key}`, event, this.answerPending[key], () => this.redrawQuestion(key));
            });
        },

        async castVote(type) {
            const component = voting();

            if (component === null || this.votePending) {
                return;
            }

            this.votePending = true;
            let missed = false;

            try {
                missed = await send('arrows', arrows, () => component.vote(postId, type));
            } finally {
                this.votePending = false;
            }

            if (missed) {
                this.redrawArrows();
            }
        },

        async answerQuestion(key, optionId) {
            const component = voting();

            if (component === null || this.answerPending[key]) {
                return;
            }

            this.answerPending[key] = true;
            let missed = false;

            try {
                missed = await send(`question:${key}`, () => question(key), () => component.answer(postId, key, optionId));
            } finally {
                this.answerPending[key] = false;
            }

            if (missed) {
                this.redrawQuestion(key);
            }
        },

        redrawArrows() {
            const component = voting();

            return component === null ? null : ask('arrows', arrows, () => component.arrows(postId));
        },

        redrawQuestion(key) {
            const component = voting();

            return component === null ? null : ask(`question:${key}`, () => question(key), () => component.question(postId, key));
        },
    };
};
