// Live updates (docs/architecture/live-updates.md): a signed-in member's page keeps one connection to the site and is
// told of a new notice the moment there is one. The page names its settings in the rg-live-updates meta; without it —
// a guest, or the switch off — app.js never loads this.
//
// The connection is a help and never a need. While there is none, the page asks the site by itself, seldom and only
// while somebody looks at it; a page nobody has looked at for a while lets its connection go, as the service holds a
// limited number of them.
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let settings = null;
let echo = null;

// The count the page shows, and when the site counted it.
let unread = null;
let shown = 0;

let settled = false;
let late = null;
let checks = null;
let again = null;
let leaving = null;
let unsure = false;

/** The page that is in now, the first one or one wire:navigate brought: the same member's keeps the connection. */
export function pageIn() {
    const named = document.querySelector('meta[name="rg-live-updates"]')?.content;
    const next = named ? JSON.parse(named) : null;
    const same = next?.channel === settings?.channel;

    if (! same) {
        unread = null;
        shown = 0;
    }

    drawn();

    if (echo !== null && same) {
        return;
    }

    leave();
    settings = next;

    if (settings !== null && ! document.hidden) {
        connect();
    }
}

/**
 * The bell of the page that is in now says when its number was counted. A later one may be known by then: the page was
 * on its way while the site told of a notice, or was brought back as it had been left.
 */
function drawn() {
    const bell = document.querySelector('[data-counted-at]')?.dataset;
    const at = Number(bell?.countedAt ?? 0);

    if (at > shown) {
        unread = Number(bell.unread);
        shown = at;
    } else if (unread !== null) {
        setTimeout(() => show({ older: true }));
    }
}

function connect() {
    leave();
    settled = false;

    const address = settings.address === null ? new URL(settings.path, location.href) : new URL(settings.address);
    const secure = address.protocol === 'https:';
    const port = Number(address.port) || (secure ? 443 : 80);

    const mine = new Echo({
        broadcaster: 'reverb',
        Pusher,
        key: settings.key,
        wsHost: address.hostname,
        wsPort: port,
        wssPort: port,
        wsPath: address.pathname.replace(/\/$/, ''),
        forceTLS: secure,
        enabledTransports: ['ws', 'wss'],
        withoutInterceptors: true,
        channelAuthorization: {
            customHandler: ({ channelName, socketId }, answered) => setTimeout(async () => {
                // Each connection asks for itself: of one dropped meanwhile, the answer is no use to the next.
                const current = () => echo === mine && mine.socketId() === socketId;

                if (! current()) {
                    return;
                }

                const answer = await ask(settings.authorize, { channel_name: channelName, socket_id: socketId });

                if (! current()) {
                    return;
                }

                if (answer === null) {
                    refused();

                    return;
                }

                settled = true;
                answered(null, { auth: answer.auth });
            }, settled ? Math.random() * settings.spread * 1000 : 0),
        },
    });

    echo = mine;
    mine.connector.onConnectionChange((status) => echo === mine && changed(status));
    changed('connecting');
    mine.private(settings.channel)
        .listen('.unread-notices', (event) => tell(event))
        .subscribed(() => echo === mine && listening());
}

/** The page is told from here on. What happened until now it asks for, and makes sure now and then. */
function listening() {
    stopChecking();
    checks = setInterval(check, settings.look_every * 1000);
    check();
}

function changed(status) {
    // Not told of anything yet: the channel comes after the connection (listening).
    if (status === 'connected') {
        return;
    }

    if (late === null) {
        stopChecking();
        // A service that stops leaves every open page at the same moment: each asks at a time of its own.
        late = setTimeout(() => {
            check();
            checks = setInterval(check, settings.check_every * 1000);
        }, (settings.late_after + Math.random() * settings.spread) * 1000);
    }

    // The service closed the door, and the client does not knock again by itself.
    if (status === 'disconnected') {
        refused();
    }
}

/** The connection is not to be had for now: the page goes on by its own checks, and tries once more later. */
function refused() {
    const mine = echo;

    echo = null;
    mine?.disconnect();

    if (settings === null) {
        return;
    }

    changed('refused');
    clearTimeout(again);
    again = setTimeout(connect, settings.again_after * 1000 * (1 + Math.random()));
}

function stopChecking() {
    clearTimeout(late);
    clearInterval(checks);
    late = checks = null;
}

/** Lets everything go: the connection, the checks, and what was to be tried later. */
function leave() {
    const mine = echo;

    echo = null;
    mine?.disconnect();
    stopChecking();
    clearTimeout(again);
    again = null;
}

async function check() {
    // Asked once somebody looks at it again.
    unsure = document.hidden;

    if (unsure) {
        return;
    }

    const answer = await ask(settings.unread);

    if (answer === null) {
        return;
    }

    // Somebody else has signed in on this browser, or the member's channel is another one by now.
    if (answer.channel !== settings.channel) {
        stop();

        return;
    }

    tell(answer);
}

/** This page asks for nothing more. */
function stop() {
    settings = null;
    leave();
}

/**
 * What the site answers, or null when it did not. Signed out meanwhile, or live updates switched off: this page asks
 * for nothing more. An answer to a page that is gone by then says nothing of the one there now.
 */
async function ask(path, form = null) {
    const asked = settings;

    try {
        const response = await fetch(path, {
            method: form === null ? 'GET' : 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: form === null ? null : new URLSearchParams(form),
            signal: AbortSignal.timeout?.(settings.answer_within * 1000),
        });

        const answer = response.ok ? await response.json() : null;

        if (settings !== asked) {
            return null;
        }

        if ([401, 403, 404].includes(response.status)) {
            stop();
        }

        return answer;
    } catch {
        return null;
    }
}

/** A count of the site's, unless a later one is shown already. */
function tell(count) {
    if (count.at < shown) {
        return;
    }

    unread = count.unread;
    shown = count.at;
    show({ newest: count.newest });
}

/**
 * With when it was counted: a list drawn later has it. The same number may stand for other notices than the page
 * lists: the site names the newest where it was asked, and a page older than the count cannot tell.
 */
function show({ newest, older = false }) {
    window.dispatchEvent(new CustomEvent('rg-unread-notices', { detail: { unread, at: shown, newest, older } }));
}

document.addEventListener('visibilitychange', () => {
    clearTimeout(leaving);

    if (settings === null) {
        return;
    }

    if (document.hidden) {
        leaving = setTimeout(leave, settings.leave_after * 1000);
    } else if (echo === null && again === null) {
        connect();
    } else if (unsure) {
        check();
    }
});

// An open connection keeps a page out of the browser's memory for Back and Forward: let go on the way out, taken up
// again if the page comes back.
window.addEventListener('pagehide', leave);
window.addEventListener('pageshow', (event) => {
    if (event.persisted && settings !== null) {
        connect();
    }
});
