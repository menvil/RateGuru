/*
 * Google's own sign-in button in place of the site's "Continue with Google"
 * (GoogleSignInButton): a person signs in on the page they are on, in
 * Google's window over it, never sent to Google and back.
 *
 * The page says it is on with a <meta name="rg-google-sign-in"> naming the
 * client, Google's script, this session's nonce and where the token goes;
 * only then does app.js bring this file in. Each place a Google
 * button stands is a wrapper, [data-google-sign-in], holding the site's own
 * link and what it was pressed on (the modal, a form set into a page, a
 * page). Once a wrapper is on screen, Google's script is loaded — once, and
 * only then — and Google's button drawn into the wrapper; the link is hidden
 * only once that button is there, so a script that never loads, or a button
 * that never draws, leaves the link working.
 * [data-google-sign-in-card] asks Google to offer its sign-in card by itself.
 *
 * Google hands back an ID token, posted on as a form with the surface it
 * was pressed on; the server sends the page where a round trip's callback
 * would — signed in, parked for linking or refused, what it says flashed
 * there.
 */
const WRAPPER = '[data-google-sign-in]';
const CARD = '[data-google-sign-in-card]';

let loading = null;
let initialized = false;
// The Google button last pressed, the card last offered, and each press's count while it runs.
let pressed = null;
let offered = null;
const counts = new WeakMap();

function config() {
    const meta = document.querySelector('meta[name="rg-google-sign-in"]');

    if (!meta) {
        return null;
    }

    try {
        return JSON.parse(meta.getAttribute('content'));
    } catch {
        return null;
    }
}

function loadGoogle(settings) {
    if (window.google?.accounts?.id) {
        return Promise.resolve(window.google.accounts.id);
    }

    loading ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');

        script.src = settings.script;
        script.async = true;
        script.onload = () => (window.google?.accounts?.id ? resolve(window.google.accounts.id) : reject(new Error('Google sign-in did not load')));
        script.onerror = () => {
            loading = null;
            reject(new Error('Google sign-in did not load'));
        };
        document.head.appendChild(script);
    });

    return loading;
}

function surfaceOf(element) {
    let fields = {};

    try {
        fields = JSON.parse(element.dataset.googleSignIn || element.dataset.googleSignInCard || '{}') ?? {};
    } catch {
        fields = {};
    }

    // The modal stands on whatever page Livewire has moved to since it was drawn: its way back is the page now.
    if (fields._auth_surface === 'modal') {
        fields._auth_return_to = window.location.pathname + window.location.search;
    }

    return fields;
}

/*
 * The token goes on as a form, the page navigating with it, never as a
 * fetch: a request the page still has in flight — the press counted, say —
 * would otherwise come back after the sign-in with the guest's session
 * cookie and undo it. The server answers with where to go, as a round trip's
 * callback does, a refusal flashed there.
 */
/*
 * A press in a game counts as its own Continue with Google does: the game's
 * component is told (signUpStarted, with what [data-google-sign-in-count]
 * names) before the sign-in goes on — that request carries the guest's
 * session, and coming back after the sign-in would undo it. It answers in a
 * moment (it draws nothing); after three seconds the sign-in goes on anyway.
 */
function count(element) {
    let args = null;

    try {
        args = JSON.parse(element?.dataset.googleSignInCount ?? 'null');
    } catch {
        args = null;
    }

    const id = element?.closest('[wire\\:id]')?.getAttribute('wire:id');
    const component = id ? window.Livewire?.find(id) : null;

    if (!Array.isArray(args) || !component) {
        return Promise.resolve();
    }

    return Promise.race([Promise.resolve(component.call('signUpStarted', ...args)).catch(() => {}), new Promise((resolve) => setTimeout(resolve, 3000))]);
}

/*
 * Google names what the token came from: a button (select_by "btn…") or its
 * card. The sign-in goes on with that one's surface, once that one's count is
 * done — a press counted already, or the card's tap counted now.
 */
async function signIn(settings, response) {
    const live = (element) => (element?.isConnected ? element : null);
    const fromButton = String(response.select_by ?? '').startsWith('btn');
    const origin = fromButton ? live(pressed) ?? live(offered) : live(offered) ?? live(pressed);
    const surface = origin ? surfaceOf(origin) : {};

    await (origin && counts.has(origin) ? counts.get(origin) : count(origin));

    if (origin) {
        counts.delete(origin);
    }

    const form = document.createElement('form');
    const fields = { _token: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '', credential: response.credential, ...surface };

    form.method = 'POST';
    form.action = settings.endpoint;
    form.hidden = true;

    Object.entries(fields).forEach(([name, value]) => {
        if (value === null || value === undefined) {
            return;
        }

        const input = document.createElement('input');

        input.type = 'hidden';
        input.name = name;
        input.value = String(value);
        form.appendChild(input);
    });

    document.body.appendChild(form);
    form.submit();
}

function initialize(id, settings) {
    if (initialized) {
        return;
    }

    initialized = true;
    id.initialize({
        client_id: settings.client,
        nonce: settings.nonce,
        callback: (response) => signIn(settings, response),
        auto_select: false,
        cancel_on_tap_outside: true,
        context: 'signin',
        ux_mode: 'popup',
        itp_support: true,
        use_fedcm_for_prompt: true,
    });
}

/** Whether Google's button appeared in its holder, within five seconds. */
function whenDrawn(holder) {
    if (holder.childElementCount > 0) {
        return Promise.resolve(true);
    }

    return new Promise((resolve) => {
        const watch = new MutationObserver(() => {
            if (holder.childElementCount > 0) {
                watch.disconnect();
                clearTimeout(timer);
                resolve(true);
            }
        });
        const timer = setTimeout(() => {
            watch.disconnect();
            resolve(holder.childElementCount > 0);
        }, 5000);

        watch.observe(holder, { childList: true });
    });
}

/*
 * Google's button takes its width in pixels, once, where the site's own
 * buttons fill their column: it is drawn at the wrapper's laid-out width —
 * not its width on screen, which an animation may be scaling — and drawn
 * again whenever that width changes, a phone turned or a dialog sized, so it
 * stays as wide as the buttons beside it (Google allows 200 to 400 pixels).
 */
function render(id, wrapper, holder) {
    const width = Math.min(400, Math.max(200, wrapper.clientWidth || 320));

    if (holder.dataset.width === String(width)) {
        return;
    }

    holder.dataset.width = String(width);
    holder.replaceChildren();
    id.renderButton(holder, {
        type: 'standard',
        theme: 'outline',
        size: 'large',
        shape: 'rectangular',
        text: wrapper.dataset.googleSignInText || 'continue_with',
        logo_alignment: 'center',
        width,
        locale: document.documentElement.lang || 'en',
        click_listener: () => {
            pressed = wrapper;
            counts.set(wrapper, count(wrapper));
        },
    });

    if (!holder.dataset.watched) {
        holder.dataset.watched = '1';
        const resized = new ResizeObserver(() => {
            if (!holder.isConnected || wrapper.clientWidth === 0 || holder.dataset.width === String(Math.min(400, Math.max(200, wrapper.clientWidth)))) {
                return;
            }

            render(id, wrapper, holder);

            // Drawn again, Google may give nothing this time: the site's link comes back, and no more is asked of Google here.
            whenDrawn(holder).then((drawn) => {
                if (!drawn) {
                    resized.disconnect();
                    holder.remove();
                    wrapper.querySelectorAll('a[hidden]').forEach((link) => (link.hidden = false));
                }
            });
        });

        resized.observe(wrapper);
    }
}

function drawButton(wrapper, settings) {
    if (wrapper.dataset.googleSignInDrawn !== undefined) {
        return;
    }

    wrapper.dataset.googleSignInDrawn = '';

    loadGoogle(settings)
        .then((id) => {
            initialize(id, settings);

            const link = wrapper.querySelector('a');
            const holder = document.createElement('div');

            holder.className = 'rg-google-sign-in__button';
            holder.dataset.testid = 'google-sign-in-button';
            wrapper.prepend(holder);
            render(id, wrapper, holder);

            // Google says nothing when its button fails to draw: the link is hidden only once the button is there, and stays if
            // nothing comes within a few seconds.
            whenDrawn(holder).then((drawn) => {
                if (drawn && link) {
                    link.hidden = true;
                } else if (!drawn) {
                    holder.remove();
                    delete wrapper.dataset.googleSignInDrawn;
                }
            });
        })
        .catch(() => {
            // Google's script is blocked or unreachable: the site's own link stays, going to Google and back.
            delete wrapper.dataset.googleSignInDrawn;
        });
}

function offerCard(card, settings) {
    if (card.dataset.googleSignInOffered !== undefined) {
        return;
    }

    card.dataset.googleSignInOffered = '';

    loadGoogle(settings)
        .then((id) => {
            // The lock may have gone while the script loaded — Not now chosen, say: nothing left to offer the card for.
            if (!card.isConnected) {
                return;
            }

            initialize(id, settings);
            offered = card;
            id.prompt();
        })
        .catch(() => {});
}

function start() {
    const settings = config();

    if (!settings || !settings.client || !settings.script) {
        return;
    }

    // A wrapper inside a closed dialog or a hidden step has no width yet: it is drawn once it is on screen.
    const seen = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                seen.unobserve(entry.target);
                drawButton(entry.target, settings);
            }
        });
    });

    const scan = () => {
        document.querySelectorAll(`${WRAPPER}:not([data-google-sign-in-watched])`).forEach((wrapper) => {
            wrapper.dataset.googleSignInWatched = '';
            seen.observe(wrapper);
        });
        document.querySelectorAll(CARD).forEach((card) => offerCard(card, settings));
    };

    // A page Livewire brings back from its history comes with the button as it was drawn, which Google's script no longer
    // answers for: each is put back to the site's link and drawn afresh, the card offered again.
    const redraw = () => {
        document.querySelectorAll(WRAPPER).forEach((wrapper) => {
            wrapper.querySelectorAll('.rg-google-sign-in__button').forEach((holder) => holder.remove());
            wrapper.querySelectorAll('a[hidden]').forEach((link) => (link.hidden = false));
            delete wrapper.dataset.googleSignInWatched;
            delete wrapper.dataset.googleSignInDrawn;
        });
        document.querySelectorAll(CARD).forEach((card) => delete card.dataset.googleSignInOffered);
        scan();
    };

    scan();
    // The whole document, not its body: moving to another page in place (wire:navigate) puts a new body in.
    new MutationObserver(scan).observe(document.documentElement, { childList: true, subtree: true });
    // Livewire says it navigated on the first load too: only a page it put in place — a new body — is drawn afresh.
    let body = document.body;
    document.addEventListener('livewire:navigated', () => {
        if (document.body !== body) {
            body = document.body;
            redraw();
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
} else {
    start();
}
