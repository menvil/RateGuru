import { placePanel } from './placement.js';

/*
 * The browser's half of a publication's Discussion step (StudioPlanDiscussionEditor, StudioPlanDiscussionVotesEditor,
 * drawn by CreateStudioPlan and EditStudioPlan): the comment dialog's parent picker and the moment the comment
 * appears, and the comment votes' radio groups.
 */

// A span of seconds as the comment dialog says it: "45 min", "2 h 5 min", "3 d 4 h".
export function spanText(seconds) {
    const m = Math.round(seconds / 60);

    if (m < 60) return m + ' min';
    if (m < 1440) return Math.floor(m / 60) + ' h' + (m % 60 ? ' ' + (m % 60) + ' min' : '');

    return Math.floor(m / 1440) + ' d' + (Math.floor((m % 1440) / 60) ? ' ' + Math.floor((m % 1440) / 60) + ' h' : '');
}

// What is typed for when a comment appears, in a unit of `factor` seconds: the seconds; whether it is a number too
// large to count in seconds (tooLate), which would reach the server as no number at all; and whether it can't be
// taken (invalid) — no number, one under nothing, or one too large.
export function typedMoment(value, factor) {
    const text = String(value).trim().replace(',', '.');
    const n = text === '' ? Number.NaN : Number(text);
    const seconds = Math.round(n * factor);
    const tooLate = Number.isFinite(n) && n >= 0 && ! Number.isSafeInteger(seconds);

    return { seconds, tooLate, invalid: ! Number.isFinite(n) || n < 0 || tooLate };
}

// The radio a group's arrows, Home and End choose among `count`, from the one checked at `checked` (-1 for none, which
// counts as the first): `to` is 'first', 'last', or a step of 1 or -1 that wraps around.
export function radioIndex(count, checked, to) {
    const at = Math.max(0, checked);

    return to === 'first' ? 0 : (to === 'last' ? count - 1 : (at + to + count) % count);
}

/*
 * Replies to: the comment dialog's picker of the comment it answers, a list under its trigger or over it, between the
 * window's own edges — the dialog covers the page's bars.
 */
export const studioParentPicker = () => ({
    open: false,
    upward: false,
    place(trigger, panel) {
        this.upward = placePanel(trigger, panel, { ceiling: 0, floor: window.innerHeight });
    },
});

/*
 * Appears after: when a comment in the dialog appears, typed as a number in a unit — seconds as the Livewire
 * component's dialogSeconds, the unit as its dialogUnit — with how far that is from the post and from the comment it
 * answers, and a moment before that comment refused.
 *
 * The dialog passes the units (seconds in each), the parent's moment and label (ref), and what the moment counts from
 * (after). Whether what is typed can't be taken is offsetInvalid and offsetTooLate, which the dialog's Save reads.
 */
export const studioCommentMoment = (config) => ({
    units: config.units,
    parent: config.parent,
    ref: config.ref,
    after: config.after,
    get unit() { return this.units[this.$wire.dialogUnit] ? this.$wire.dialogUnit : 'min'; },
    get seconds() { return Number(this.$wire.dialogSeconds) || 0; },
    shown() { return String(Math.round((this.seconds / this.units[this.unit]) * 100) / 100); },
    pick(unit) {
        this.$wire.$set('dialogUnit', unit, false);
        this.offsetInvalid = false;
        this.offsetTooLate = false;
        this.$nextTick(() => { this.$refs.offset.value = this.shown(); });
    },
    set(input) {
        const typed = typedMoment(input.value, this.units[this.unit]);

        // A number too large to count in seconds would reach the server as no number at
        // all: held too, and said as the range it is past rather than as no number.
        this.offsetTooLate = typed.tooLate;
        this.offsetInvalid = typed.invalid;

        if (this.offsetInvalid) return;

        this.$wire.$set('dialogSeconds', typed.seconds, false);
    },
    rel(seconds) {
        return spanText(seconds);
    },
    get early() { return this.parent !== null && this.seconds < this.parent; },
    get hint() {
        if (this.early) return 'Earlier than its parent (' + this.ref + ' at +' + this.rel(this.parent) + '). A reply can’t come before the comment it answers.';

        return '+' + this.rel(this.seconds) + ' after ' + this.after + (this.parent !== null ? ' · ' + this.rel(this.seconds - this.parent) + ' after ' + this.ref : '');
    },
});

// Moves a radio group's choice as the arrows, Home and End do, through `choose` — a request to the server, which
// draws the choice. The focus follows the choice once it is drawn — unless it went elsewhere meanwhile; a request
// that failed leaves it where it is, and the choice as it was. A disabled radio, or the one already chosen, is left.
function moveChoice(group, to, choose) {
    const radios = [...group.querySelectorAll('[role=radio]')];
    const next = radios[radioIndex(radios.length, radios.findIndex((radio) => radio.getAttribute('aria-checked') === 'true'), to)];

    if (next.disabled || next.getAttribute('aria-checked') === 'true') return;

    choose(next.dataset.value).then(() => {
        if (group.contains(document.activeElement) || document.activeElement === document.body) {
            group.querySelector('[role=radio][aria-checked=true]')?.focus();
        }
    }, () => {});
}

// Spread over: what a boost's comments already under the post spread their votes over, one radio group.
export const studioPostedSpread = () => ({
    move(to) {
        moveChoice(this.$el, to, (value) => this.$wire.set('postedSpread', Number(value)));
    },
});

/*
 * Priority: how much of the totals the comment in the breakdown gets, one radio group.
 *
 * The breakdown passes the comment's id.
 */
export const studioCommentPriority = (config) => ({
    move(to) {
        moveChoice(this.$el, to, (value) => this.$wire.setPriority(config.id, value));
    },
});
