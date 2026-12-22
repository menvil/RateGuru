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
let unread = null;

// What the page asks and is told, numbered as it happens, and the number of what it shows.
let clock = 0;
let shown = 0;

let settled = false;
let late = null;
let checks = null;
let again = null;
let leaving = null;
let broughtBack = false;

/** The page that is in now, the first one or one wire:navigate brought: the same member's keeps the connection. */
export function pageIn() {
    const named = document.querySelector('meta[name="rg-live-updates"]')?.content;
    const next = named ? JSON.parse(named) : null;

    if (echo !== null && next?.channel === settings?.channel) {
        // A page brought back as it was left shows the count of then; a new one has the site's own.
        if (broughtBack && unread !== null) {
            setTimeout(() => tell(unread, shown));
        }

        return;
    }

    leave();
    settings = next;
    unread = null;

    if (settings !== null && ! document.hidden) {
        connect();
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
                if (echo !== mine) {
                    return;
                }

                const answer = await ask(settings.authorize, { channel_name: channelName, socket_id: socketId });

                if (echo !== mine) {
                    return;
                }

                if (answer === null) {
                    refused();

                    return;
                }

                settled = true;
                tell(answer.unread);
                answered(null, { auth: answer.auth });
            }, settled ? Math.random() * settings.spread * 1000 : 0),
        },
    });

    echo = mine;
    mine.connector.onConnectionChange((status) => echo === mine && changed(status));
    changed('connecting');
    mine.private(settings.channel).listen('.unread-notices', (event) => tell(event.unread));
}

function changed(status) {
    if (status === 'connected') {
        stopChecking();

        return;
    }

    late ??= setTimeout(() => {
        check();
        checks = setInterval(check, settings.check_every * 1000);
    }, settings.late_after * 1000);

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
    if (document.hidden) {
        return;
    }

    const at = ++clock;
    const answer = await ask(settings.unread);

    if (answer !== null) {
        tell(answer.unread, at);
    }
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
        });

        const answer = response.ok ? await response.json() : null;

        if (settings !== asked) {
            return null;
        }

        if ([401, 403, 404].includes(response.status)) {
            settings = null;
            leave();
        }

        return answer;
    } catch {
        return null;
    }
}

/** Shows the count, unless it is older than the one shown: an answer slower than what came after it was asked for. */
function tell(count, at = ++clock) {
    if (at < shown) {
        return;
    }

    unread = count;
    shown = at;
    window.dispatchEvent(new CustomEvent('rg-unread-notices', { detail: count }));
}

document.addEventListener('livewire:navigate', (event) => {
    broughtBack = event.detail?.cached === true;
});

document.addEventListener('visibilitychange', () => {
    clearTimeout(leaving);

    if (settings === null) {
        return;
    }

    if (document.hidden) {
        leaving = setTimeout(leave, settings.leave_after * 1000);
    } else if (echo === null && again === null) {
        connect();
    } else if (echo === null) {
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
