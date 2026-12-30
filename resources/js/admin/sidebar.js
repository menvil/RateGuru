/*
 * The admin's sidebar (livewire.admin.sidebar): the full sidebar, the rail or nothing by the window's width, opened as
 * an overlay from the rail's expand button or the top bar's menu button and closed back to the button that opened it;
 * the rail's labels as a tooltip; the list's place kept from page to page; and ⌘K / Ctrl+K to the admin search.
 */
export const sidebar = () => ({
    open: false,
    trigger: null,
    tip: { text: '', top: 0, shown: false },
    show(trigger) {
        this.trigger = trigger ?? null;
        this.open = true;
        this.$dispatch('rg-admin-nav-state', { open: true });
        this.$nextTick(() => this.$refs.close?.focus());
    },
    hide(restoreFocus = true) {
        if (! this.open) {
            return;
        }

        this.open = false;
        this.$dispatch('rg-admin-nav-state', { open: false });

        if (restoreFocus) {
            this.$nextTick(() => this.trigger?.focus());
        }
    },
    showTip(el) {
        if (this.open || ! window.matchMedia('(min-width: 1024px) and (max-width: 1279.98px)').matches) {
            return;
        }

        const box = el.getBoundingClientRect();

        this.tip = { text: el.dataset.tooltip, top: box.top + box.height / 2, shown: true };
    },
    hideTip() {
        this.tip.shown = false;
    },
    // The list keeps its place from page to page, and always shows the page you are on: put back where
    // it was, then moved only as far as that page needs to be in view, at the middle.
    keepPlace(nav) {
        try {
            const saved = Number(sessionStorage.getItem('rg-admin-sidebar-scroll'));

            if (Number.isFinite(saved) && saved > 0) {
                nav.scrollTop = saved;
            }
        } catch {
            // The browser may refuse its storage: the sidebar then keeps the place it opens at.
        }

        const current = nav.querySelector('[aria-current=page]');
        const frame = nav.getBoundingClientRect();

        if (! current || frame.height === 0) {
            return;
        }

        const box = current.getBoundingClientRect();

        if (box.top < frame.top || box.bottom > frame.bottom) {
            nav.scrollTop += box.top - frame.top - (frame.height - box.height) / 2;
        }
    },
    rememberPlace(nav) {
        try {
            sessionStorage.setItem('rg-admin-sidebar-scroll', String(Math.round(nav.scrollTop)));
        } catch {
            // The browser may refuse its storage: the sidebar then keeps the place it opens at.
        }
    },
    focusSearch(event) {
        const search = document.getElementById('rg-admin-search');

        // A rich text editor keeps ⌘K / Ctrl+K for inserting a link, and
        // an open dialog or drawer keeps focus inside itself.
        if (! search || event.defaultPrevented || event.target.isContentEditable || event.target.closest?.('[aria-modal=true]')) {
            return;
        }

        event.preventDefault();

        // Collapsed into the rail or hidden on a narrow screen: open the
        // full sidebar first, so the field is there to type in.
        if (! this.open && ! window.matchMedia('(min-width: 1280px)').matches) {
            this.show(document.activeElement);
        }

        this.$nextTick(() => search.focus());
    },
});
