// Alpine.js component data for the global authentication modal
// (resources/views/components/auth/modal.blade.php).
window.rgAuthModal = function ({ open = false, mode = 'login', carried = '' } = {}) {
    // The states of the dialog (App\Enums\AuthModalMode); anything else is login.
    const modes = ['login', 'register', 'forgot-password'];
    const normalize = (value) => (modes.includes(value) ? value : 'login');
    // Log in and Create account are one screen (x-auth.email-first); the reset-link request is the other.
    const panelOf = (mode) => (mode === 'forgot-password' ? 'forgot-password' : 'sign-in');

    return {
        open: Boolean(open),
        mode: normalize(mode),
        // The state the dialog was opened in: the email step is named for it again when the person goes back to it.
        opened: normalize(mode),
        // What opened the dialog (App\Enums\AuthTrigger), kept while it stays open: a switch between its states inside
        // it names no opener of its own. The tracker keeps the first opener of a visit.
        trigger: 'other',
        // The sign-in screen's address the reset-link form last took; both start with the one a link has just been sent to.
        carried,
        // Counts the screens shown, one after another: an answer is for the one it was asked on (password-link.js).
        visit: 0,

        init() {
            // Opened by the server: a failed submission or a provider round
            // trip brought the person back to this page.
            if (this.open) {
                this.syncReturnPath();
                this.focusFirstField();
                this.tellTraffic();
                this.showChallenge();
            }
        },

        // Opens the dialog, or switches the state of the one already open — to what was just `sent`, where a link was, or,
        // `blank`, to the reset-link form with no address in it.
        show(detail) {
            // Opened anew, in whichever state, the sign-in screen starts from the email again, whatever step it was
            // left on: a person who closed it on a password and pressed Sign up wants the start, not that password.
            // Moving between the dialog's own states, from the reset-link request back to the password, keeps the step.
            const fresh = ! this.open;
            const left = panelOf(this.mode);

            this.trigger = detail?.trigger ?? (this.open ? this.trigger : 'other');
            this.mode = normalize(detail?.mode);
            this.opened = this.mode;
            this.visit++;

            // What the server said of the last try was drawn with the page, and stays in it until it is taken away: it no
            // longer stands once the person has closed the dialog or gone to its other screen.
            if (fresh || panelOf(this.mode) !== left) {
                this.$root.querySelectorAll('[data-server-error]').forEach((element) => element.remove());
            }

            if (fresh) {
                this.screen()?.change?.();
            }

            // After the last try's words are gone: the new screen comes with its own.
            if (detail?.sent) {
                this.draw(detail.sent);
            }

            if (detail?.blank) {
                this.blankForm();
            } else {
                this.carryAddress();
            }

            this.nameForStep(this.step());
            this.syncReturnPath();
            this.open = true;
            this.focusFirstField();
            this.tellTraffic();
            this.showChallenge();
        },

        // The screen that says a link was sent, drawn by the server (password-link.js), takes the place of the form that
        // asked for it. Logging in goes on with the address the link went to: on the step it was on or, for another one,
        // anew.
        draw({ email, title, panel }) {
            this.$root.querySelector('[data-auth-panel="forgot-password"]').innerHTML = panel;
            this.$root.querySelector('[data-auth-title="forgot-password"]').textContent = title;

            const screen = this.screen();

            if (screen && screen.email !== email) {
                screen.change();
                screen.email = email;
            }

            this.carried = email;
        },

        // The reset-link form does not ask again for an address typed on the sign-in screen: it takes the one there, and
        // takes it again once another is typed there — a link sent to the one before is no answer for it, and the form is
        // back. One typed into the form itself since then stays.
        carryAddress() {
            const field = this.$root.querySelector('[data-auth-panel="forgot-password"] input[type="email"]');

            if (this.mode !== 'forgot-password' || ! field) {
                return;
            }

            const typed = this.screen()?.email ?? '';

            const another = typed !== '' && typed !== this.carried;

            if (field.value === '' || another) {
                field.value = typed;
            }

            // The screen that says where a link went shows the form it holds (reset-link-sent.blade.php).
            const screen = window.Alpine.$data(field);

            if (another && 'changing' in screen) {
                screen.changing = true;
            }

            this.carried = typed;
        },

        // Asked for from the sign-in screen's email step while it had no address (email-first.js): the reset-link form,
        // empty, to type one into — and not the screen that says where a link sent before went, nor an address typed
        // into the form before.
        blankForm() {
            const field = this.$root.querySelector('[data-auth-panel="forgot-password"] input[type="email"]');

            if (this.mode !== 'forgot-password' || ! field) {
                return;
            }

            field.value = '';

            // The screen that says where a link went holds the form, and shows it (reset-link-sent.blade.php).
            const screen = window.Alpine.$data(field);

            if ('changing' in screen) {
                screen.changing = true;
            }

            this.carried = '';
        },

        // The sign-in screen moved on from the email: the dialog is named for what it now asks — the password of an
        // account, or the rest of a new one — and the sign-up form, now really shown, is counted.
        stepped(step) {
            this.visit++;

            if (! this.open || this.mode === 'forgot-password') {
                return;
            }

            this.nameForStep(step);

            if (step === 'register') {
                this.tellTraffic(step);
                this.showChallenge(step);
            }
        },

        // The sign-in screen's title follows the step it is on: Log in for a password, Create account for a new one,
        // and for the email the state the dialog was opened in. The reset-link request keeps its own.
        nameForStep(step) {
            if (this.mode === 'forgot-password') {
                return;
            }

            this.mode = step === 'password' ? 'login' : (step === 'register' ? 'register' : this.opened);
        },

        // The sign-in screen's own state, where Alpine has it.
        screen() {
            const element = this.$root.querySelector('[data-auth-panel="sign-in"] [data-email-first-step]');

            return element ? window.Alpine?.$data(element) : null;
        },

        // The sign-in screen's step: the email, or the one a failed submission came back on — read from the screen
        // itself, which its attribute follows only a moment later.
        step() {
            return this.screen()?.step ?? this.$root.querySelector('[data-auth-panel="sign-in"] [data-email-first-step]')?.dataset.emailFirstStep ?? 'email';
        },

        // Only a sign-up has one, drawn once its form is on screen. The step is the one just entered, when there is
        // one: the screen's own attribute follows it a moment later.
        showChallenge(step = this.step()) {
            if (this.mode === 'register' && step === 'register') {
                this.$nextTick(() => window.rgMountTurnstile?.(this.$root.querySelector('[data-auth-panel="sign-in"]')));
            }
        },

        // A sign-in or sign-up form shown: the traffic tracker counts the
        // visit as having seen one (resources/js/traffic.js). On a post's
        // page it names that post, so a game that sent the visitor there is
        // credited only for a dialog opened on it. Read when the dialog opens:
        // the page may have moved since the dialog was drawn.
        tellTraffic(step = this.step()) {
            if (this.mode === 'forgot-password' || typeof window.rgTrafficSignal !== 'function') {
                return;
            }

            const post = document.querySelector('[data-rg-post]')?.dataset.rgPost;
            // The registration form counts as shown only once its step is: Sign up opens the email first, like Log in.
            const mode = step === 'register' ? 'register' : 'login';

            // The state shown and what opened the dialog, for the registration funnel's steps.
            window.rgTrafficSignal('signup_form', { ...(post ? { post } : {}), mode, trigger: this.trigger });
        },

        // The page the person is on right now. Livewire may have changed the
        // address since the server rendered the dialog, so every form and
        // provider link is pointed at the current one. The server still
        // vets the value before following it.
        syncReturnPath() {
            const path = window.location.pathname + window.location.search;

            this.$root.querySelectorAll('[data-auth-return-input]').forEach((input) => {
                input.value = path;
            });

            this.$root.querySelectorAll('a[data-auth-return-link]').forEach((link) => {
                const url = new URL(link.getAttribute('href'), window.location.origin);

                url.searchParams.set('_auth_return_to', path);
                link.setAttribute('href', url.toString());
            });
        },

        // After the focus trap has claimed the dialog, so the first field of
        // the visible form — not the close button — is where typing starts.
        // How long the trap and the panel take depends on the machine, so the
        // field is asked again until it really has the focus, for up to a
        // second, instead of once after a guessed delay.
        //
        // It only ever moves the focus INTO the form, never around inside it:
        // once the person is in any field of the visible form — they clicked
        // one, or a password manager filled one — the focus is theirs. Taking
        // it back would send what they type next into the first field.
        focusFirstField() {
            const mode = this.mode;

            const focus = (attemptsLeft) => {
                // The person moved on: closed the dialog or switched its state.
                if (! this.open || this.mode !== mode) {
                    return;
                }

                const panel = this.$root.querySelector(`[data-auth-panel="${panelOf(mode)}"]`);

                if (! panel || panel.contains(document.activeElement)) {
                    return;
                }

                // The first field of the step on screen: the sign-in screen draws every step's form at once. None is
                // on screen yet while Alpine shows the panel on the next animation frame, which a busy machine
                // draws late — so it is looked for again, as a field that would not take the focus is.
                const field = [...panel.querySelectorAll('[data-auth-initial-focus]')].find((candidate) => candidate.getClientRects().length > 0);

                field?.focus();

                if ((! field || document.activeElement !== field) && attemptsLeft > 0) {
                    window.setTimeout(() => focus(attemptsLeft - 1), 50);
                }
            };

            this.$nextTick(() => window.setTimeout(() => focus(20), 50));
        },
    };
};

// Opens the authentication dialog from anywhere: a header link, the guest
// upload button, any later guest action. Callers only name the mode.
//
// A modified click (new tab, new window) is left to the browser, and a page
// without a dialog falls back to the standalone page — the link's own href,
// or the URL a button passes in.
window.rgOpenAuthModal = function (event, mode, fallbackUrl = null) {
    if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)) {
        return;
    }

    if (! document.querySelector('[data-auth-modal]')) {
        if (fallbackUrl) {
            window.location.assign(fallbackUrl);
        }

        return;
    }

    event?.preventDefault();
    // What opened it names itself (data-auth-trigger), for the registration funnel.
    window.dispatchEvent(new CustomEvent('open-auth-modal', { detail: { mode, trigger: event?.currentTarget?.dataset?.authTrigger ?? 'other' } }));
};
