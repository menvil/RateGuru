/*
 * Google's own sign-in button in place of the site's "Continue with Google"
 * (GoogleSignInButton): a person signs in on the page they are on, in
 * Google's window over it, never sent to Google and back.
 *
 * The page says it is on with a <meta name="rg-google-sign-in"> naming the
 * client, Google's script, this session's nonce and where the token goes. Each place a Google
 * button stands is a wrapper, [data-google-sign-in], holding the site's own
 * link and what it was pressed on (the modal, a form set into a page, a
 * page). Once a wrapper is on screen, Google's script is loaded — once, and
 * only then — and Google's button drawn into the wrapper; the link is hidden
 * only after that, so a script that never loads leaves the link working.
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
let surface = {};
// Where the last sign-in was offered from — a button pressed, or the card — and its press being counted, if it is.
let source = null;
let counting = null;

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
 * names) before the sign-in goes on, never alongside it — that request carries
 * the guest's session, and coming back after the sign-in would undo it. Never
 * longer than a moment and a half: the sign-in goes on whatever the count.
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

    return Promise.race([Promise.resolve(component.call('signUpStarted', ...args)).catch(() => {}), new Promise((resolve) => setTimeout(resolve, 1500))]);
}

async function signIn(settings, credential) {
    // The card was tapped, nothing pressed: its count goes first.
    counting ??= count(source);
    await counting;
    counting = null;

    const form = document.createElement('form');
    const fields = { _token: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '', credential, ...surface };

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
        callback: (response) => signIn(settings, response.credential),
        auto_select: false,
        cancel_on_tap_outside: true,
        context: 'signin',
        ux_mode: 'popup',
        itp_support: true,
        use_fedcm_for_prompt: true,
    });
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
            const width = Math.round(wrapper.getBoundingClientRect().width) || 320;

            holder.className = 'rg-google-sign-in__button';
            holder.dataset.testid = 'google-sign-in-button';
            wrapper.prepend(holder);
            id.renderButton(holder, {
                type: 'standard',
                theme: 'outline',
                size: 'large',
                shape: 'rectangular',
                text: wrapper.dataset.googleSignInText || 'continue_with',
                logo_alignment: 'center',
                width: Math.min(400, Math.max(200, width)),
                locale: document.documentElement.lang || 'en',
                click_listener: () => {
                    surface = surfaceOf(wrapper);
                    source = wrapper;
                    counting = count(wrapper);
                },
            });

            if (link) {
                link.hidden = true;
            }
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
            initialize(id, settings);
            surface = surfaceOf(card);
            source = card;
            counting = null;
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

    scan();
    // The whole document, not its body: moving to another page in place (wire:navigate) puts a new body in.
    new MutationObserver(scan).observe(document.documentElement, { childList: true, subtree: true });
    document.addEventListener('livewire:navigated', scan);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
} else {
    start();
}
