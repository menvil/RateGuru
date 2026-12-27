// What the page says of a Livewire request that failed, in the visitor's language: Livewire's own dialogs are in
// English, and for a failure of the site's own it lays the whole error page over the one the visitor is on.
//
// A page left open past its session is asked to be reloaded, as Livewire asks. Anything else is said in a toast, and the
// page stays as it was: too many requests, the site down for maintenance, a failure of its own. The layout names the texts
// (layouts.app); while the site is being debugged it leaves the last one out, and Livewire shows the developer the page
// that failed.
const quiet = new WeakSet();

// Leaves a failure untold, for whoever asked by itself and not for the visitor (endless-feed.js): called as the
// failure is handed out, before anything is said of it.
export function leaveUntold(response) {
    quiet.add(response);
}

function texts() {
    try {
        return JSON.parse(document.querySelector('meta[name="rg-failed-request"]')?.content ?? '{}');
    } catch {
        return {};
    }
}

let asked = false;

function askToReload(text) {
    // Several requests of one page fail together: one question for all of them.
    if (asked) {
        return;
    }

    asked = true;

    if (window.confirm(text)) {
        window.location.reload();
    }
}

window.Livewire.interceptRequest(({ onError }) => onError(({ response, preventDefault }) => {
    if (response.aborted) {
        return;
    }

    const { expired, limited, unavailable, failed } = texts();
    const text = { 419: expired, 429: limited, 503: unavailable }[response.status] ?? failed;

    if (! text) {
        return;
    }

    preventDefault();

    // This hears of the failure before the component that asked does: what that one leaves untold is known only then.
    queueMicrotask(() => {
        if (quiet.has(response)) {
            return;
        }

        if (response.status === 419) {
            askToReload(text);
        } else {
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: text } }));
        }
    });
}));
