// Web push on the site's pages (docs/architecture/push.md, "Subscriptions").
//
// window.rgPush is what a page asks about this browser: whether it can get
// notifications at all, whether it must first be added to the Home Screen
// (an iPhone or iPad in Safari), its subscription, subscribing — the browser's
// own permission question asked from the click that calls it — and turning
// notifications off. A subscribed browser says once a day that it was seen,
// and again when it is shown in another language, so pushes come in the
// language it now reads the site in and "come back" pushes know it came back.
//
// It runs only where it is needed: the pages that offer notifications or the
// app, and the Notifications page, name it in their head (layouts.app);
// elsewhere app.js brings it in for a browser with notifications on or running
// as the installed app, which are told on every page (pageIn), and for the
// app being installed (appInstalled). A page wire:navigate brings in runs it
// after Alpine has started: its components are registered at once then.

// Registered at once when Alpine is there already, as it is on a page wire:navigate brought in, and before Alpine
// starts on a page loaded whole.
const whenAlpine = (register) => (window.Alpine ? register() : document.addEventListener('alpine:init', register, { once: true }))

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''

const post = (url, body, method = 'POST') => fetch(url, {
    method,
    credentials: 'same-origin',
    keepalive: true,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
    body: JSON.stringify(body),
})

const keyBytes = (base64url) => {
    const base64 = base64url.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(base64url.length / 4) * 4, '=')

    return Uint8Array.from(atob(base64), (character) => character.charCodeAt(0))
}

const sameKey = (buffer, key) => {
    if (! buffer) {
        return false
    }

    const bytes = new Uint8Array(buffer)

    return bytes.length === key.length && bytes.every((byte, index) => byte === key[index])
}

const standalone = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true

const appleTouch = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)

const identity = (subscription) => {
    const json = subscription.toJSON()

    return { endpoint: json.endpoint, auth: json.keys?.auth ?? '' }
}

const registration = async () => (await navigator.serviceWorker.getRegistration('/')) ?? null

window.rgPush = {
    supported: () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window,
    // Safari on an iPhone or iPad gives push only to the site opened from the Home Screen.
    needsHomeScreen: () => appleTouch() && ! standalone(),
    standalone,
    timezone: () => Intl.DateTimeFormat().resolvedOptions().timeZone ?? null,

    async current() {
        const existing = await registration()

        return existing === null ? null : await existing.pushManager.getSubscription()
    },

    // Asks the browser — call it straight from a click — subscribes with the site's key and tells the site; null when the
    // person said no or closed the question, or the browser has no notifications to ask about (see supported()).
    async subscribe(publicKey) {
        if (! ('Notification' in window) || (await Notification.requestPermission()) !== 'granted') {
            return null
        }

        const worker = await navigator.serviceWorker.register('/sw.js', { scope: '/' })
        await navigator.serviceWorker.ready

        const key = keyBytes(publicKey)
        let subscription = await worker.pushManager.getSubscription()

        // One made with keys since replaced can't be sent to: dropped, and made again with these.
        if (subscription !== null && ! sameKey(subscription.options?.applicationServerKey, key)) {
            await subscription.unsubscribe()
            subscription = null
        }

        subscription ??= await worker.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })

        const response = await post('/push/subscriptions', { subscription: subscription.toJSON(), timezone: this.timezone(), standalone: standalone(), key: publicKey })

        if (! response.ok) {
            throw new Error('The site did not keep the subscription.')
        }

        remember()

        return subscription
    },

    async unsubscribe() {
        const subscription = await this.current()

        if (subscription === null) {
            return
        }

        await post('/push/subscriptions', identity(subscription), 'DELETE').catch(() => undefined)
        await subscription.unsubscribe()
    },
}

// What was last said, so the site is told once a day, when the language changes, and in every new session of the
// site's — which a new CSRF token stands for, kept only as a short fingerprint — so a session always knows this
// browser's subscription, and a sign-out on a shared computer unties it.
import { OPENED_KEY, SEEN_KEY } from './push-acknowledgements.js'


// Turns of the measurement switch (resources/views/components/cookie-settings.blade.php): each changes whether the site
// keeps the browser with its subscription, so it is said again, and an answer to a report sent before is not trusted.
let seenSwitches = 0

const fingerprint = (text) => {
    let hash = 0x811c9dc5

    for (let index = 0; index < text.length; index++) {
        hash = Math.imul(hash ^ text.charCodeAt(index), 0x01000193)
    }

    return (hash >>> 0).toString(16)
}

const today = () => `${new Date().toISOString().slice(0, 10)}|${document.documentElement.lang}|${fingerprint(csrf())}`

const remember = () => {
    try {
        localStorage.setItem(SEEN_KEY, today())
    } catch {
        // Private browsing: it is said again on the next page.
    }
}

const seen = async () => {
    if (! window.rgPush.supported() || Notification.permission !== 'granted') {
        return
    }

    try {
        if (localStorage.getItem(SEEN_KEY) === today()) {
            return
        }
    } catch {
        // No storage to remember it in: said on every page instead, one at a time.
    }

    // A renewal the worker couldn't tell the site is told again now.
    navigator.serviceWorker.controller?.postMessage('rg-retry-renewal')

    const subscription = await window.rgPush.current().catch(() => null)

    if (subscription === null) {
        return
    }

    const since = seenSwitches
    const response = await post('/push/subscriptions/seen', { ...identity(subscription), standalone: standalone(), timezone: window.rgPush.timezone() }).catch(() => null)

    // Not found — a renewal the worker is still telling — is said again on the next page.
    if (response?.ok && since === seenSwitches && (await response.json().catch(() => ({}))).found === true) {
        remember()
    }
}

// Told once a page is in — app.js calls pageIn as Livewire fires livewire:navigated, on the first page too — and one
// report at a time: a switch turned while one is on its way has it made again once it is back.
let reporting = null
let reportAgain = false

const report = () => {
    reporting ??= seen().finally(() => {
        reporting = null

        if (reportAgain) {
            reportAgain = false
            report()
        }
    })
}

window.addEventListener('rg:measurement-changed', () => {
    seenSwitches += 1

    try {
        localStorage.removeItem(SEEN_KEY)
    } catch {
        // Private browsing: nothing was remembered.
    }

    if (reporting) {
        reportAgain = true
    } else {
        report()
    }
})

// The Notifications page (resources/views/livewire/push/notification-settings-page.blade.php).
whenAlpine(() => {
    window.Alpine.data('rgPushSettings', ({ publicKey, known, texts }) => ({
        state: 'checking',
        busy: false,
        message: '',

        async init() {
            const push = window.rgPush

            if (! push.supported()) {
                this.state = push.needsHomeScreen() ? 'home-screen' : 'unsupported'

                return
            }

            if (Notification.permission === 'denied') {
                this.state = 'blocked'

                return
            }

            const subscription = await push.current().catch(() => null)

            if (subscription === null) {
                this.state = 'off'

                return
            }

            if (! known) {
                await this.$wire.identify(subscription.toJSON(), push.standalone(), push.timezone())
            }

            this.state = this.$wire.subscriptionId === null ? 'off' : 'on'
        },

        async turnOn() {
            this.busy = true
            this.message = ''

            try {
                const subscription = await window.rgPush.subscribe(publicKey)

                if (subscription === null) {
                    this.state = Notification.permission === 'denied' ? 'blocked' : 'off'

                    return
                }

                await this.$wire.identify(subscription.toJSON(), window.rgPush.standalone(), window.rgPush.timezone())
                this.state = this.$wire.subscriptionId === null ? 'off' : 'on'
            } catch {
                this.message = texts.failed
            } finally {
                this.busy = false
            }
        },

        async turnOff() {
            this.busy = true

            try {
                await window.rgPush.unsubscribe()
                await this.$wire.turnOff()
                this.message = texts.turnedOff
            } finally {
                this.busy = false
            }
        },

        saved() {
            this.message = texts.saved
            setTimeout(() => (this.message = ''), 2500)
        },
    }))
})

// The window that asks a person to turn notifications on (resources/views/layouts/partials/push-ask.blade.php), at a good
// moment only (docs/architecture/push.md, "Asking"): a game's result or a duel won appearing on the page — not one already
// there when the page came — the 5th vote, a visit on another day away from a game. Never on a page's load, never twice on
// one page, never in the quiet days after "Not now" or the day after it was shown and left, and never to a browser that has
// answered the browser's own question either way.
const QUIET_KEY = 'rg.push.quiet-until'
const FIRST_DAY_KEY = 'rg.push.first-day'
const VOTES_KEY = 'rg.push.votes'
const DAY = 86400000

const stored = (key, storage = 'localStorage') => {
    try {
        return window[storage].getItem(key)
    } catch {
        return null
    }
}

const store = (key, value, storage = 'localStorage') => {
    try {
        window[storage].setItem(key, value)
    } catch {
        // Private browsing: the window may ask again on another page, which is all it costs.
    }
}

const forget = (key, storage = 'localStorage') => {
    try {
        window[storage].removeItem(key)
    } catch {
        // Private browsing: nothing was kept.
    }
}

const quietFor = (milliseconds) => store(QUIET_KEY, String(Date.now() + milliseconds))

// A result a person may see — not the card locked behind sign-up, where the sign-up is what is asked — and a duel won.
const RESULT = '[data-testid="game-step-full_result"]:not([data-result-locked])'
const DUEL_WON = '[data-duel-phase="won"], [data-duel-phase="champion"]'

// A visit's votes, counted once whichever offers watch them: each watcher is told the count. Counted only where the
// site may ask or offer to install — where neither window is drawn, nothing is kept.
const voteWatchers = new Set()

window.addEventListener('post-voted', () => {
    if (document.querySelector('[data-testid="push-ask"], [data-testid="app-install"]') === null) {
        return
    }

    const votes = Number(stored(VOTES_KEY, 'sessionStorage') ?? 0) + 1

    store(VOTES_KEY, String(votes), 'sessionStorage')
    voteWatchers.forEach((watcher) => watcher(votes))
})

// The good moments both offers wait for — to turn notifications on, and to install the site — calling back with each
// as it comes. Returns what stops watching: a page swapped by wire:navigate takes its offers with it.
const watchMoments = (moments, onMoment) => {
    const present = (selector) => document.querySelector(selector) !== null
    let observer = null
    let timer = null
    let onVote = null

    if (moments.includes('result') || moments.includes('duel')) {
        // What the page came with is no moment: only what appears after.
        let result = present(RESULT)
        let won = present(DUEL_WON)

        observer = new MutationObserver(() => {
            const nowResult = present(RESULT)
            const nowWon = present(DUEL_WON)

            if (moments.includes('duel') && nowWon && ! won) {
                onMoment('duel')
            } else if (moments.includes('result') && nowResult && ! result) {
                onMoment('result')
            }

            result = nowResult
            won = nowWon
        })
        observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-duel-phase', 'data-testid'] })
    }

    if (moments.includes('votes')) {
        onVote = (votes) => {
            // The 3rd vote of a guest already opens the window about their waiting votes: this asks later.
            if (votes === 5) {
                onMoment('votes')
            }
        }
        voteWatchers.add(onVote)
    }

    // A visit on another day, asked away from a game: a game's screens are the game's.
    if (moments.includes('visit')) {
        const today = new Date().toISOString().slice(0, 10)
        const first = stored(FIRST_DAY_KEY)

        if (first === null) {
            store(FIRST_DAY_KEY, today)
        } else if (first < today && ! present('[data-testid="game-page"]')) {
            timer = setTimeout(() => onMoment('visit'), 8000)
        }
    }

    return () => {
        observer?.disconnect()
        clearTimeout(timer)

        if (onVote) {
            voteWatchers.delete(onVote)
        }
    }
}

// One offer a page, whichever moment comes first: the asking window, drawn first, before the install offer.
let offered = false

const claimOffer = () => {
    if (offered) {
        return false
    }

    offered = true

    return true
}

document.addEventListener('livewire:navigated', () => {
    offered = false
})

whenAlpine(() => {
    window.Alpine.data('rgPushAsk', ({ publicKey, moments, againDays, texts }) => ({
        open: false,
        done: false,
        how: false,
        busy: false,
        variant: 'any',
        moment: null,
        asked: false,
        texts,
        stopWatching: null,
        destroyed: false,

        init() {
            if (this.eligible()) {
                this.stopWatching = watchMoments(moments, (moment) => this.ask(moment))
            }
        },

        // Whether this browser may be asked now: it can get notifications — or could, from the Home Screen — it hasn't
        // answered the browser's own question, and its quiet days are over. Read again as the window is about to open:
        // another tab may have been answered, or told Not now, meanwhile.
        eligible() {
            const push = window.rgPush

            if (! push.supported() && ! push.needsHomeScreen()) {
                return false
            }

            if (push.supported() && Notification.permission !== 'default') {
                return false
            }

            return Number(stored(QUIET_KEY) ?? 0) <= Date.now()
        },

        // A page swapped by wire:navigate takes the window with it: nothing it set up outlives it, nor does an ask
        // still waiting on the browser.
        destroy() {
            this.destroyed = true
            this.stopWatching?.()
        },

        async ask(moment) {
            if (this.asked) {
                return
            }

            this.asked = true

            // Already subscribed in this browser: nothing to ask.
            if (window.rgPush.supported() && (await window.rgPush.current().catch(() => null)) !== null) {
                return
            }

            if (this.destroyed || ! this.eligible() || ! claimOffer()) {
                return
            }

            this.moment = moment
            this.variant = window.rgPush.needsHomeScreen() ? 'ios' : ({ result: 'game', duel: 'game', votes: 'feed' })[moment] ?? 'any'
            this.lift()
            this.open = true
            // Shown and left alone, it doesn't come back on every page: a day of quiet, longer after "Not now".
            quietFor(DAY)
            this.record('shown')
        },

        // Above the cookie notice while it shows at the bottom of the screen.
        lift() {
            const notice = document.querySelector('[data-testid="cookie-notice"]')
            const rect = notice?.getBoundingClientRect()

            if (rect && rect.height > 0 && rect.bottom > window.innerHeight - 200) {
                this.$el.style.bottom = `${Math.ceil(window.innerHeight - rect.top + 8)}px`
            }
        },

        notNow() {
            if (! this.done && ! this.how) {
                this.record('dismissed')
            }

            quietFor(againDays * DAY)
            this.open = false
        },

        async showHow() {
            this.how = true
            // The Home Screen app this is about to add starts with this browser's place. The code first: a request
            // beside it would save the session it is kept in without it.
            await window.rgApp.handover()
            this.record('how_to')
        },

        async notify() {
            this.busy = true
            this.record('accepted')

            let subscription = null

            try {
                subscription = await window.rgPush.subscribe(publicKey)
            } catch {
                subscription = null
            }

            // What the browser's own question was answered, whether or not the site then kept the subscription. A browser
            // with no notifications is offered no such button, and would have no answer to give.
            let answer = 'default'

            if ('Notification' in window) {
                answer = Notification.permission
            }

            this.record(answer === 'granted' ? 'allowed' : (answer === 'denied' ? 'blocked' : 'no_answer'))
            this.busy = false

            if (subscription === null) {
                // Not now in the browser's question, Chrome's quiet mode, or a save that failed: asked again after the quiet days.
                quietFor(againDays * DAY)
                this.open = false

                return
            }

            this.done = true
            setTimeout(() => (this.open = false), 4000)
        },

        record(step) {
            post('/push/asks', { moment: this.moment, step }).catch(() => undefined)
        },
    }))
})

// Installing the site as an app (docs/architecture/push.md, "Installing the app").
//
// window.rgApp is what a page asks about it: whether it runs installed, the browser's own Install — Chrome's and Edge's,
// kept from beforeinstallprompt for a good moment — and the hand-over code an iPhone's Home Screen app starts with, put in
// the manifest's start address while Safari shows how to add the site. The installed app says once a day that it opened.
const INSTALLED_KEY = 'rg.app.installed'
const INSTALL_QUIET_KEY = 'rg.install.quiet-until'

let installPrompt = null

const platform = () => (/Android/.test(navigator.userAgent) ? 'android' : (appleTouch() ? 'ios' : 'desktop'))

// Whether this page offers to install the site on this device now: drawn here, for this kind of device, outside the
// app, not installed on this device, not in the quiet days.
const offeringInstall = () => {
    const offer = document.querySelector('[data-testid="app-install"]')

    return offer !== null && (offer.dataset.platforms ?? '').split(',').includes(platform()) && ! standalone()
        && stored(INSTALLED_KEY) === null && Number(stored(INSTALL_QUIET_KEY) ?? 0) <= Date.now()
}

window.addEventListener('beforeinstallprompt', (event) => {
    // Kept for a good moment only where the site offers it; elsewhere the browser shows its own as it likes.
    if (offeringInstall()) {
        event.preventDefault()
        installPrompt = event
    }
})

// The site installed, from the browser's own menu or the offer: app.js tells this on any page.
export const appInstalled = () => {
    installPrompt = null
    store(INSTALLED_KEY, '1')
}

const macSafari = () => {
    const agent = navigator.userAgent
    const version = Number(agent.match(/Version\/(\d+)/)?.[1] ?? 0)

    // Add to Dock needs macOS Sonoma, which the address of Safari 17 or 18 can't tell apart from older ones: Safari 26
    // runs on Sonoma or later only.
    return /Macintosh/.test(agent) && ! appleTouch() && /Safari\//.test(agent) && ! /Chrome|Chromium|Edg|OPR|Firefox/.test(agent) && version >= 26
}

window.rgApp = {
    standalone,
    platform,
    canPrompt: () => installPrompt !== null,
    macSafari,

    // The browser's own Install: "accepted", "dismissed", or "unavailable" when it has none to show.
    async prompt() {
        const event = installPrompt

        installPrompt = null

        if (event === null) {
            return 'unavailable'
        }

        event.prompt()

        return (await event.userChoice).outcome
    },

    // Whether this person has the app on this kind of device: an iPhone's Home Screen app, opened with this browser's
    // place, is known to the site.
    async installed() {
        try {
            const response = await fetch(`/app/installed?platform=${platform()}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })

            return response.ok && (await response.json()).installed === true
        } catch {
            return false
        }
    },

    // A hand-over code for the Home Screen app about to be added. The session keeps it for its half hour, so every page
    // drawn meanwhile names the manifest with it — a page swapped by wire:navigate too; this page's link takes it now.
    async handover() {
        try {
            const response = await post('/app/handover', {})
            const code = response.ok ? (await response.json()).code : null
            const link = document.querySelector('link[data-rg-manifest]')

            if (code && link) {
                const manifest = new URL(link.href, window.location.href)

                manifest.searchParams.set('handover', code)
                link.href = manifest.toString()
            }
        } catch {
            // Without it the app starts as a browser of its own: a sign-in brings the account along.
        }
    },
}

// The installed app opened: said once a day — the day kept once the site has it, so a report it didn't keep is made
// again on the next page, one at a time. Where measurement is off the site keeps nothing, and the page waits until it is
// turned back on (resources/views/components/cookie-settings.blade.php) to tell it again. A turn of the switch either way
// starts the day over: turned off, the site forgot the browser's opens.
let telling = false
let tellAgain = false
let unmeasured = null
let switches = 0

const opened = async () => {
    if (! standalone()) {
        return
    }

    store(INSTALLED_KEY, '1')

    const day = new Date().toISOString().slice(0, 10)

    if (telling || unmeasured === day || stored(OPENED_KEY) === day) {
        return
    }

    telling = true

    const since = switches

    try {
        const response = await post('/app/opens', { platform: platform() })
        // Sent with the cookies from before a turn of the switch, its answer no longer holds: it is told again below.
        const answer = response.ok && since === switches ? await response.json() : null

        if (answer?.recorded) {
            store(OPENED_KEY, day)
        } else if (answer?.measured === false) {
            unmeasured = day
        }
    } catch {
        // Offline, say: told again on the next page.
    } finally {
        telling = false
    }

    // The switch turned while this report was on its way, with the cookies from before it.
    if (tellAgain) {
        tellAgain = false
        opened()
    }
}

window.addEventListener('rg:measurement-changed', () => {
    switches += 1
    unmeasured = null
    forget(OPENED_KEY)

    if (telling) {
        tellAgain = true
    } else {
        opened()
    }
})

// The offer to install the site (resources/views/layouts/partials/app-install.blade.php), at the asking window's good
// moments and on the devices the administrator chose: the browser's own Install where it has one, how to add the site
// in Safari elsewhere. Never in the app itself, never to someone who has it, never in the quiet days after "Not now" or
// the day after it was shown and left — and on an iPhone, never beside the asking window, which asks the same there.
whenAlpine(() => {
    window.Alpine.data('rgAppInstall', ({ platforms, moments, againDays }) => ({
        open: false,
        how: false,
        busy: false,
        done: false,
        variant: 'prompt',
        moment: null,
        asked: false,
        stopWatching: null,
        destroyed: false,

        init() {
            if (! offeringInstall() || ! platforms.includes(platform())) {
                return
            }

            if (appleTouch() && document.querySelector('[data-testid="push-ask"]') !== null) {
                return
            }

            this.stopWatching = watchMoments(moments, (moment) => this.offer(moment))
        },

        // A page swapped by wire:navigate takes the offer with it, and an offer still waiting on the site's answer.
        destroy() {
            this.destroyed = true
            this.stopWatching?.()
        },

        variantNow() {
            if (window.rgApp.canPrompt()) {
                return 'prompt'
            }

            if (appleTouch()) {
                return 'ios'
            }

            return macSafari() ? 'mac' : null
        },

        async offer(moment) {
            const variant = this.variantNow()

            // A browser with no Install to offer yet — Chrome decides when it has one — waits for the next moment.
            if (this.asked || variant === null) {
                return
            }

            this.asked = true

            // Installed on this kind of device under this account or browser: asked again only after the quiet days.
            if (await window.rgApp.installed()) {
                store(INSTALL_QUIET_KEY, String(Date.now() + againDays * DAY))

                return
            }

            // Still offered once the site has answered: another tab may have installed it, or been told Not now.
            if (this.destroyed || ! offeringInstall() || ! claimOffer()) {
                return
            }

            this.moment = moment
            this.variant = variant
            this.lift()
            this.open = true
            store(INSTALL_QUIET_KEY, String(Date.now() + DAY))
            this.record('shown')
        },

        // Above the cookie notice while it shows at the bottom of the screen.
        lift() {
            const notice = document.querySelector('[data-testid="cookie-notice"]')
            const rect = notice?.getBoundingClientRect()

            if (rect && rect.height > 0 && rect.bottom > window.innerHeight - 200) {
                this.$el.style.bottom = `${Math.ceil(window.innerHeight - rect.top + 8)}px`
            }
        },

        async install() {
            this.busy = true
            this.record('accepted')

            const outcome = await window.rgApp.prompt()

            this.busy = false

            if (outcome === 'accepted') {
                this.record('allowed')
                store(INSTALLED_KEY, '1')
                this.done = true
                setTimeout(() => (this.open = false), 4000)

                return
            }

            if (outcome === 'dismissed') {
                this.record('blocked')
            }

            store(INSTALL_QUIET_KEY, String(Date.now() + againDays * DAY))
            this.open = false
        },

        async showHow() {
            this.how = true

            // The code first: a request beside it would save the session it is kept in without it.
            if (this.variant === 'ios') {
                await window.rgApp.handover()
            }

            this.record('how_to')
        },

        notNow() {
            if (! this.how && ! this.done) {
                this.record('dismissed')
            }

            store(INSTALL_QUIET_KEY, String(Date.now() + againDays * DAY))
            this.open = false
        },

        record(step) {
            post('/push/asks', { offer: 'install', moment: this.moment, step }).catch(() => undefined)
        },
    }))
})

// A page in, the first one included: a browser with notifications on says it was seen, the installed app that it opened.
export const pageIn = () => {
    report()
    opened()
}
