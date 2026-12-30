// Whether an option's lower-cased search text holds what is typed in the search: every option does while it is empty.
export function matchesTerm(term, search) {
    const needle = term.trim().toLowerCase();

    return needle === '' || search.includes(needle);
}

// Where the list of `count` options opens beside the trigger's box, and how tall it may be: under the trigger, or over
// it when there is less room under than the list wants and more over — the room measured between the window's bars
// (`ceiling`, `floor`). Never under 132 nor over 340.
export function listRoom(box, { ceiling, floor }, count) {
    // The search over the list, the gap to the trigger and a margin from the edge.
    const chrome = 88;
    const below = floor - box.bottom - chrome;
    const above = box.top - ceiling - chrome;
    const wanted = Math.min(340, count * 44 + 12);
    const upward = below < wanted && above > below;

    return { upward, room: Math.max(132, Math.min(340, upward ? above : below)) };
}

/*
 * A searchable combobox (x-admin.ui.combobox): a trigger with the chosen value over a list with a search first, which
 * filters the list in the browser. Choosing dispatches a cancelable `choose` event ({ value }) and then takes the
 * value, unless a listener cancelled it.
 *
 * The component passes the chosen value, what the trigger shows of each option (display) and each option's search
 * text (searches), by value.
 */
export const combobox = (config) => ({
    selected: config.selected,
    display: config.display,
    searches: config.searches,
    expanded: false,
    upward: false,
    room: 340,
    term: '',
    active: null,
    init() {
        this.$watch('term', () => this.$nextTick(() => {
            const shown = this.shown();

            if (! shown.some((option) => option.dataset.value === this.active)) {
                this.active = shown[0]?.dataset.value ?? null;
            }
        }));
    },
    matches(search) {
        return matchesTerm(this.term, search);
    },
    shown() {
        return [...this.$refs.list.querySelectorAll('[role=option]')].filter((option) => option.style.display !== 'none');
    },
    get anyShown() {
        return Object.values(this.searches).some((search) => this.matches(search));
    },
    place() {
        const box = this.$refs.trigger.getBoundingClientRect();
        const bars = {
            ceiling: Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom)),
            floor: Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top)),
        };

        Object.assign(this, listRoom(box, bars, this.$refs.list.querySelectorAll('[role=option]').length));
    },
    show() {
        this.place();
        this.expanded = true;
        this.term = '';
        this.active = this.selected;
        this.$nextTick(() => {
            this.$refs.search.focus();
            this.reveal();
        });
    },
    close(returnFocus) {
        if (! this.expanded) {
            return;
        }

        this.expanded = false;

        if (returnFocus) {
            this.$refs.trigger.focus();
        }
    },
    move(by) {
        const shown = this.shown();
        const at = shown.findIndex((option) => option.dataset.value === this.active);
        const next = shown[at === -1 ? 0 : Math.min(shown.length - 1, Math.max(0, at + by))];

        this.active = next?.dataset.value ?? null;
        this.$nextTick(() => this.reveal());
    },
    reveal() {
        this.$refs.list.querySelector('[data-active=true]')?.scrollIntoView({ block: 'nearest' });
    },
    pick(value) {
        if (value === null || value === undefined) {
            return;
        }

        this.close(true);

        if (value === this.selected) {
            return;
        }

        const event = new CustomEvent('choose', { detail: { value }, bubbles: true, cancelable: true });

        if (this.$root.dispatchEvent(event)) {
            this.selected = value;
        }
    },
});
