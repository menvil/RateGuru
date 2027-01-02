// The header's and the drawer's switchers: the theme's (x-theme-switcher) and the content mode's
// (x-content-mode-switcher). The page draws several of each, and each follows what any of them chose.
import { tellOfFailure } from './failed-requests.js';

// One choice after another: the last one made is the last one kept, however long each takes to get there.
let last = Promise.resolve();

// Resolves to whether the choice was kept; why not is said as the page says it of any request.
function keep(url, field, value) {
    last = last.then(async () => {
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ [field]: value }),
                // A choice made just before the page is left is kept all the same.
                keepalive: true,
            });

            // Turned away before it was kept — the session ended meanwhile, the account gone: on to where the site sends
            // the visitor, as Livewire goes.
            if (response.redirected) {
                window.location.href = response.url;

                return false;
            }

            if (! response.ok) {
                tellOfFailure(response.status);
            }

            return response.ok;
        } catch {
            // No answer at all: no connection, as a rule.
            tellOfFailure(0);

            return false;
        }
    });

    return last;
}

const shownTheme = () => (document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light');

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgThemeSwitcher', () => ({
        init() {
            this.name();
        },

        // After the theme the page shows, whoever chose it: this button, another one, the device.
        name() {
            const label = this.$el.dataset[shownTheme() === 'dark' ? 'labelDark' : 'labelLight'];

            this.$el.title = label;
            this.$el.setAttribute('aria-label', label);
        },

        turn() {
            const next = shownTheme() === 'dark' ? 'light' : 'dark';

            window.rgSetTheme(next);

            if (this.$el.dataset.keepAt) {
                keep(this.$el.dataset.keepAt, 'theme', next);
            }
        },
    }));

    window.Alpine.data('rgContentModeSwitcher', ({ labels, keepAt }) => ({
        mode: null,
        open: false,

        // Written on the element, not given to this: Back to a page Livewire kept (wire:navigate) starts it from the
        // page's markup, which then says what was chosen on it, as the feed it kept does.
        init() {
            this.mode = this.$root.dataset.mode;
        },

        get label() {
            return labels[this.mode];
        },

        named(name) {
            return `${name}: ${this.label}`;
        },

        shows(one) {
            return String(this.mode === one);
        },

        // Kept first: the feed may open another page for it (FeedPage::followContentMode()), which reads what was kept.
        async choose(next) {
            if (await keep(keepAt, 'mode', next)) {
                window.Livewire.dispatch('content-mode-changed', { mode: next });
            }
        },

        follow({ mode: chosen }) {
            if (chosen in labels) {
                this.mode = chosen;
                this.$root.dataset.mode = chosen;
            }
        },
    }));
});
