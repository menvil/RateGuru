// What a toast an `rg-admin-toast` event's detail asks for is: its message, trimmed; its tone, success unless it names
// error or info; its action, where it has both a label and an event, with the event's params; and how long it stays,
// in ms — the detail's duration where it gives one, the stack's `duration` otherwise. Null where it says nothing.
export function toastFrom(detail, duration) {
    const message = String(detail?.message ?? '').trim();

    if (message === '') {
        return null;
    }

    const tone = ['success', 'error', 'info'].includes(detail?.tone) ? detail.tone : 'success';
    const action = typeof detail?.action?.label === 'string' && typeof detail?.action?.event === 'string' && detail.action.event !== ''
        ? { label: detail.action.label, event: detail.action.event, params: detail.action.params ?? {} }
        : null;

    return { tone, message, action, left: Number(detail?.duration) > 0 ? Number(detail.duration) : duration };
}

/*
 * The one toast stack of a page (x-admin.ui.toast-stack): a toast raised by an `rg-admin-toast` browser event, three
 * at most on screen, each announced once from a status or an alert region, waiting while the pointer or the focus is
 * on the stack.
 *
 * The stack passes how long a toast stays when its event doesn't say (duration, in ms).
 */
export const toastStack = (config) => ({
    toasts: [],
    count: 0,
    hovered: false,
    focused: false,
    polite: '',
    assertive: '',
    duration: config.duration,
    push(detail) {
        const asked = toastFrom(detail, this.duration);

        if (asked === null) {
            return;
        }

        const toast = { id: ++this.count, ...asked, since: 0, timer: null };

        const stack = this.$root;

        this.toasts.slice(0, -2).forEach((old) => clearTimeout(old.timer));
        this.toasts = [...this.toasts.slice(-2), toast];
        this.announce(toast);

        if (! this.hovered && ! this.focused) {
            this.start(toast);
        }

        // The toast pushed out may have had the focus, and a removed
        // element is not told it lost it: checked once the list is
        // redrawn, as remove() does.
        this.$nextTick(() => this.hold(this.hovered, stack.contains(document.activeElement)));
    },
    announce(toast) {
        const region = toast.tone === 'error' ? 'assertive' : 'polite';

        // Cleared first, and written in a later task than the clearing, so
        // the same message twice in a row is heard twice.
        this[region] = '';
        setTimeout(() => this[region] = toast.message, 50);
    },
    act(toast) {
        this.$dispatch(toast.action.event, toast.action.params);
        this.remove(toast.id);
    },
    remove(id) {
        // Taken now: called from a toast's own Dismiss button, $root is
        // looked up from that button, which is gone by the next tick.
        const stack = this.$root;

        clearTimeout(this.toasts.find((toast) => toast.id === id)?.timer);
        this.toasts = this.toasts.filter((toast) => toast.id !== id);
        this.$nextTick(() => this.hold(this.hovered, stack.contains(document.activeElement)));
    },
    hold(hovered, focused) {
        const held = this.hovered || this.focused;

        this.hovered = hovered;
        this.focused = focused;

        if ((hovered || focused) !== held) {
            this.toasts.forEach((toast) => (hovered || focused) ? this.stop(toast) : this.start(toast));
        }
    },
    start(toast) {
        toast.since = Date.now();
        toast.timer = setTimeout(() => this.remove(toast.id), toast.left);
    },
    stop(toast) {
        clearTimeout(toast.timer);
        toast.left = Math.max(0, toast.left - (Date.now() - toast.since));
    },
});
