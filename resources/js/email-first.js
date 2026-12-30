// The sign-in screen asks for the email first (resources/views/components/auth/email-first.blade.php, and a game's
// sign-up, resources/views/livewire/games/steps/signup.blade.php), then asks the server what comes after it
// (App\Http\Controllers\Auth\EmailSignInController): the account's password, the rest of a new account, or the
// provider the account signs in with.

// Asks about an email, with the CSRF token of the form it was typed in. Resolves to { step, providers }; rejects with
// the message to show under the email: the server's word on an address it refuses, or the screen's own for a client
// asking too often or an answer that never came.
window.rgAskEmailStep = async function (form, email, messages) {
    let response;

    try {
        response = await fetch(form.dataset.emailStepUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': form.querySelector('input[name="_token"]')?.value ?? '',
            },
            body: JSON.stringify({ email }),
        });
    } catch {
        throw new Error(messages.failed);
    }

    if (response.status === 422) {
        const body = await response.json().catch(() => ({}));

        throw new Error(body.errors?.email?.[0] ?? messages.failed);
    }

    if (response.status === 429) {
        throw new Error(messages.tooMany);
    }

    // The page outlived its session: a fresh one carries a token that works, as a reload of the page would.
    if (response.status === 419) {
        window.location.reload();

        throw new Error(messages.failed);
    }

    const body = response.ok ? await response.json().catch(() => null) : null;

    if (! body || ! ['password', 'register', 'provider'].includes(body.step)) {
        throw new Error(messages.failed);
    }

    return { step: body.step, providers: Array.isArray(body.providers) ? body.providers : [] };
};

// How often, and how long, a field that is not on screen yet is looked for again: a step shown by x-show takes a frame
// or two, and a busy phone many more — about a second in all.
const FOCUS_RETRY_MS = 30;
const FOCUS_ATTEMPTS = 33;

// Whether the focus is in a field someone types in — not a button, a box or a link — inside this container, and on
// screen: the field of the step just left, hidden now, may hold the focus a moment longer.
export const typingIn = (container) => {
    const active = document.activeElement;

    return !! active && container.contains(active) && active.getClientRects().length > 0
        && active.matches('textarea, select, [contenteditable="true"], input:not([type="button"]):not([type="submit"]):not([type="reset"]):not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]):not([type="image"])');
};

// Focuses a field once it is on screen, unless the person is already typing in one — of the form, which they tapped
// while the step was still showing or a password manager filled, or anywhere else on the page, a search box say.
// The focus is theirs then: taking it back would send what they type next into this field.
window.rgFocusWhenShown = function (field, attemptsLeft = FOCUS_ATTEMPTS) {
    if (! field || field === document.activeElement || typingIn(document.body)) {
        return;
    }

    if (field.getClientRects().length > 0) {
        field.focus();
    } else if (attemptsLeft > 0) {
        window.setTimeout(() => window.rgFocusWhenShown(field, attemptsLeft - 1), FOCUS_RETRY_MS);
    }
};

// Alpine data of the site's sign-in screen. The step is the screen's own; it tells the page around it which one it
// is on (auth-email-step), so the sign-in dialog can name it and count the sign-up form once it is really shown. On a
// standalone page there is no dialog, and the screen counts that form itself.
window.rgEmailFirst = function ({ step = 'email', email = '', page = false, passwordRequestUrl = '', messages = {} } = {}) {
    return {
        step,
        email,
        providers: [],
        error: '',
        checking: false,
        // The latest lookup of an email: going back to the email (Change, or the dialog opened anew) starts over, and
        // the answer of one asked before that no longer moves the screen on.
        lookup: 0,

        // Drawn with the page: a standalone page's failed submission comes back on its step, which takes the focus;
        // a dialog that is still shut leaves the focus to the dialog, once it opens.
        init() {
            this.entered(true);
        },

        async check(form) {
            if (this.checking) {
                return;
            }

            this.email = this.email.trim().toLowerCase();
            this.error = '';
            this.checking = true;

            const lookup = ++this.lookup;

            try {
                const answer = await window.rgAskEmailStep(form, this.email, messages);

                if (lookup !== this.lookup) {
                    return;
                }

                this.providers = answer.providers;
                this.go(answer.step);
            } catch (failure) {
                if (lookup === this.lookup) {
                    this.error = failure.message;
                }
            } finally {
                if (lookup === this.lookup) {
                    this.checking = false;
                }
            }
        },

        // "Forgot your password?" on the email step, which sends the form that emails the link to the address typed. The
        // field itself says whether there is one, not the screen's copy of it: a browser that fills the field in as the
        // page loads may not say so until the person does something. An address — one the field takes — goes along;
        // with none the person is led to the form that asks for it: in the dialog its own, empty, on a page the page.
        forgotPassword(event) {
            const field = event.currentTarget.closest('form').elements.email;

            if (field.value.trim() === '') {
                event.preventDefault();
                this.error = '';

                if (page) {
                    window.location.assign(passwordRequestUrl);
                } else {
                    this.$dispatch('open-auth-modal', { mode: 'forgot-password', blank: true });
                }

                return;
            }

            if (! field.reportValidity()) {
                event.preventDefault();

                return;
            }

            // The address the link form takes as it is sent (password-link-form) is this one.
            this.email = field.value;
            this.error = '';
        },

        // Back to the email: what the server refused for the last one no longer stands, and a lookup still on its
        // way is answered for nothing.
        change() {
            this.lookup++;
            this.checking = false;
            this.providers = [];
            this.$root.querySelectorAll('[data-server-error]').forEach((element) => element.remove());
            this.go('email');
        },

        go(step) {
            this.step = step;
            this.entered(false);
        },

        entered(drawn) {
            this.$dispatch('auth-email-step', { step: this.step });

            this.$nextTick(() => {
                if (this.step === 'register') {
                    window.rgMountTurnstile?.(this.$root);

                    if (page) {
                        window.rgTrafficSignal?.('signup_form', { mode: 'register', trigger: 'page' });
                    }
                }

                if (! drawn || this.$root.getClientRects().length > 0) {
                    this.focus(drawn ? 0 : FOCUS_ATTEMPTS);
                }
            });
        },

        // The first field of the step on screen, unless the person is already in one of its fields, or typing in a
        // field elsewhere on the page (typingIn), whose focus is theirs. The screen's own fields are not elsewhere:
        // the email of the step just left may still be on screen, fading out, with the focus in it. The step may
        // take a frame or two to show, many more on a busy phone, so it is looked for again, for about a second.
        focus(attemptsLeft = FOCUS_ATTEMPTS) {
            const step = this.$root.querySelector(`[data-email-first-panel="${this.step}"]`);
            const field = step?.querySelector('[data-auth-initial-focus]');
            const typingElsewhere = typingIn(document.body) && ! this.$root.contains(document.activeElement);

            if (! field || step.contains(document.activeElement) || typingElsewhere) {
                return;
            }

            if (field.getClientRects().length > 0) {
                field.focus();
            } else if (attemptsLeft > 0) {
                window.setTimeout(() => this.focus(attemptsLeft - 1), FOCUS_RETRY_MS);
            }
        },

        // What the screen says of a provider the account signs in with.
        providerLine(provider) {
            return (provider.available ? messages.signsInWith : messages.switchedOff)?.[provider.value] ?? '';
        },
    };
};

// What a game's sign-up (resources/views/livewire/games/steps/signup.blade.php) adds to its own state to ask about
// the email: its steps are the game's — details for a new account's name and password, password for an account's
// login, provider for an account made through Google or Facebook. A preview asks nothing and goes on to the details.
// Going on to the details counts the sign-up begun with the email, on the save block's screen when it stands on one.
window.rgGameSignIn = function ({ preview = false, screen = null, messages = {} } = {}) {
    return {
        checking: false,
        error: '',
        providers: [],

        async ask(form) {
            if (this.checking) {
                return;
            }

            this.email = this.email.trim().toLowerCase();
            this.error = '';

            if (preview) {
                this.counted();
                this.toDetails();

                return;
            }

            this.checking = true;

            try {
                const answer = await window.rgAskEmailStep(form, this.email, messages);

                this.providers = answer.providers;
                // An email sent counts as signing up begun with it, whatever it turns out to need, as it always has.
                this.counted();

                if (answer.step === 'register') {
                    this.toDetails();
                } else {
                    this.step = answer.step;
                    this.$nextTick(() => window.rgFocusWhenShown(answer.step === 'password'
                        ? this.$refs.secret
                        : this.$root.querySelector('[data-testid="game-signin-provider"] [data-signin-focus]')));
                }
            } catch (failure) {
                this.error = failure.message;
            } finally {
                this.checking = false;
            }
        },

        counted() {
            this.$wire.signUpStarted('email', ...(screen ? [screen] : []));
        },

        toDetails() {
            this.step = 'details';
            this.$nextTick(() => window.rgFocusWhenShown(this.$refs.name));
        },

        back() {
            this.step = 'email';
            this.providers = [];
            this.$root.querySelectorAll('[data-server-error]').forEach((element) => element.remove());
            this.$nextTick(() => window.rgFocusWhenShown(this.$refs.email));
        },

        offers(provider) {
            return this.providers.some((linked) => linked.value === provider && linked.available);
        },

        switchedOff(provider) {
            return messages.switchedOff?.[provider] ?? '';
        },
    };
};
