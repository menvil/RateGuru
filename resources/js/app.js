// Livewire, and the Alpine it brings with it, come in this bundle: the layouts
// name its settings (@livewireScriptConfig) and styles instead of loading
// Livewire's own script, which leaves Livewire nothing to inject into them
// (config/livewire.php). Alpine's plugins the pages use — intersect, focus
// (x-trap), collapse, anchor, sort, resize, mask — are Livewire's, registered
// as it starts. Never import alpinejs as well: a second Alpine would run
// beside this one.
//
// Livewire's browser build, not its ESM one (livewire.esm.js): the ESM build
// carries Alpine's CommonJS build, with the development build of Vue's
// reactivity inside it, and comes out 38 KB larger once minified (12 KB
// gzipped) for the same Livewire. Imported for what it does: it sets
// window.Livewire and window.Alpine, and leaves starting to this file on a page
// that names Livewire's settings.
import '../../vendor/livewire/livewire/dist/livewire.js';
import './livewire-parsed-answers.js';
import './failed-requests.js';
import './share.js';
import './card-voting.js';
import './post-card.js';
import './save-post-connection.js';
import './endless-feed.js';
import './comment-threads.js';
import './auth-modal.js';
import './submit-once.js';
import './password-link.js';
import './keyboard-focus.js';
import './email-first.js';
import './modal.js';
import './feed-links.js';
import './post-video.js';
import './traffic.js';
import './timezone.js';
import './switchers.js';
// Registration's challenge: in the bundle, not fetched when a form shows one. A chunk fetched later can be gone by then
// — a release rolled back, or another one out since the page loaded — and a sign-up form without its challenge cannot
// be sent where Turnstile is enforced.
import { mountTurnstile } from './turnstile.js';
import { forgetAcknowledgements } from './push-acknowledgements.js';

// Started once the whole page is parsed and every script in its head has run,
// as Livewire's own script started it: a page's own scripts (layouts.app's
// page-scripts — a game's rounds, push.js) register their Alpine components
// before Alpine draws the page.
document.addEventListener('DOMContentLoaded', () => window.Livewire.start(), { once: true });

// What only some pages need comes when a page needs it, checked now — the page
// is parsed by the time this runs — and again as each page wire:navigate brings
// in is in (Livewire fires livewire:navigated on the first page too).
function whenPageIs(check) {
    check();
    document.addEventListener('livewire:navigated', check);
}

// Cloudflare Turnstile on the sign-up forms (turnstile.js), mounted with the
// first form on screen that has one: the sign-in dialog is on every guest page,
// and most visitors never open it. A form shown later — a dialog opened, a step
// reached — asks for it then.
window.rgMountTurnstile = function (root = document) {
    const shown = [...(root?.querySelectorAll('[data-rg-turnstile]') ?? [])].some((element) => element.getClientRects().length > 0);

    if (shown) {
        mountTurnstile(root);
    }
};

// A turn of the measurement switch (cookie-settings) on any page: the push and app reports taken before it are
// forgotten here, where push.js may never load (push-acknowledgements.js).
window.addEventListener('rg:measurement-changed', forgetAcknowledgements);

whenPageIs(() => window.rgMountTurnstile());

// Google's own sign-in button (google-sign-in.js), only on a page that hands
// Google its settings: a guest's, while it is switched on.
whenPageIs(() => {
    if (document.querySelector('meta[name="rg-google-sign-in"]')) {
        import('./google-sign-in.js');
    }
});

// Web push and the installed app (push.js). The pages that offer either, and
// the Notifications page, have it in their head; any other page needs it only
// in a browser with notifications on or running as the installed app, which
// say on every page that they were seen and opened. Safari on an iPhone has
// notifications only in the Home Screen app, and none before 16.4.
const pushTold = () => {
    if ('Notification' in window && Notification.permission === 'granted') {
        return true;
    }

    return window.matchMedia('(display-mode: standalone)').matches
        || window.navigator.standalone === true;
};

document.addEventListener('livewire:navigated', () => {
    if (pushTold()) {
        import('./push.js').then(({ pageIn }) => pageIn());
    }
});

// Live updates (live-updates.js), only on a page that names its settings: a signed-in member's, while they are switched
// on. Once the page has nothing better to do: it is told of what happens next, not of what it shows. One that comes
// after without them — signed out — lets the connection go.
let liveUpdates = null;

whenPageIs(() => {
    if (liveUpdates === null && ! document.querySelector('meta[name="rg-live-updates"]')) {
        return;
    }

    const load = () => {
        liveUpdates ??= import('./live-updates.js');
        // A chunk that could not be fetched: the bell is as it was before there were live updates, until the next page.
        liveUpdates.then(({ pageIn }) => pageIn(), () => { liveUpdates = null; });
    };

    // Safari 15 has no idle callback: a second's wait stands in for it.
    if (typeof window.requestIdleCallback === 'function') {
        window.requestIdleCallback(load, { timeout: 3000 });
    } else {
        setTimeout(load, 1000);
    }
});

// Installed from the browser's own menu as much as from the offer: kept on any page.
window.addEventListener('appinstalled', () => import('./push.js').then(({ appInstalled }) => appInstalled()));

// Shows a theme preference on the page, and remembers nothing. Every theme button on the page names the theme in use:
// told of it here, they all follow — on a page wire:navigate brought in too, where they started before this ran.
function rgApplyTheme(pref) {
    var applied = pref === 'system'
        ? (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
        : pref;
    document.documentElement.dataset.theme = applied;
    document.documentElement.dataset.themePreference = pref;
    window.dispatchEvent(new CustomEvent('rg-theme-applied'));
}

// A theme the visitor chose: shown, and kept in this browser.
window.rgSetTheme = function (pref) {
    rgApplyTheme(pref);
    try { localStorage.setItem('rateguru.theme.preference', pref); } catch { /* No storage, as in private browsing: shown, and not kept. */ }
};

// Re-apply theme after wire:navigate swaps the page, because the server always
// renders data-theme="dark" for system-preference users. Applied only, never
// stored: this also runs on the first load, and storing then would keep the
// first theme a browser ever saw — the project default, say — for good.
document.addEventListener('livewire:navigated', function () {
    var STORAGE_KEY = 'rateguru.theme.preference';
    var stored = null;
    try { stored = localStorage.getItem(STORAGE_KEY); } catch { /* No storage: the page's own preference stands. */ }
    var root = document.documentElement;
    var pref = root.dataset.themeSource === 'user'
        ? (root.dataset.themePreference || 'system')
        : (stored || root.dataset.themePreference || 'system');
    rgApplyTheme(pref);
});
