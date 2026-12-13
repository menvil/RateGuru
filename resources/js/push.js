// Web push on the site's pages (docs/architecture/push.md, "Subscriptions").
//
// window.rgPush is what a page asks about this browser: whether it can get
// notifications at all, whether it must first be added to the Home Screen
// (an iPhone or iPad in Safari), its subscription, subscribing — the browser's
// own permission question asked from the click that calls it — and turning
// notifications off. A subscribed browser says once a day that it was seen,
// and again when it is shown in another language, so pushes come in the
// language it now reads the site in and "come back" pushes know it came back.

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
    // person said no or closed the question.
    async subscribe(publicKey) {
        const permission = await Notification.requestPermission()

        if (permission !== 'granted') {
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
const SEEN_KEY = 'rg.push.seen'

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

    const response = await post('/push/subscriptions/seen', { ...identity(subscription), standalone: standalone(), timezone: window.rgPush.timezone() }).catch(() => null)

    // Not found — a renewal the worker is still telling — is said again on the next page.
    if (response?.ok && (await response.json().catch(() => ({}))).found === true) {
        remember()
    }
}

// Livewire fires livewire:navigated on the first page too: one listener, and one report at a time.
let reporting = null

document.addEventListener('livewire:navigated', () => {
    reporting ??= seen().finally(() => (reporting = null))
})

// The Notifications page (resources/views/livewire/push/notification-settings-page.blade.php).
document.addEventListener('alpine:init', () => {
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

const quietFor = (milliseconds) => store(QUIET_KEY, String(Date.now() + milliseconds))

// A result a person may see — not the card locked behind sign-up, where the sign-up is what is asked — and a duel won.
const RESULT = '[data-testid="game-step-full_result"]:not([data-result-locked])'
const DUEL_WON = '[data-duel-phase="won"], [data-duel-phase="champion"]'

document.addEventListener('alpine:init', () => {
    window.Alpine.data('rgPushAsk', ({ publicKey, moments, againDays, texts }) => ({
        open: false,
        done: false,
        how: false,
        busy: false,
        variant: 'any',
        moment: null,
        asked: false,
        texts,
        observer: null,
        timer: null,
        onVote: null,
        destroyed: false,

        init() {
            if (this.eligible()) {
                this.watch()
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
            this.observer?.disconnect()
            clearTimeout(this.timer)

            if (this.onVote) {
                window.removeEventListener('post-voted', this.onVote)
            }
        },

        watch() {
            const present = (selector) => document.querySelector(selector) !== null

            if (moments.includes('result') || moments.includes('duel')) {
                // What the page came with is no moment: only what appears after.
                let result = present(RESULT)
                let won = present(DUEL_WON)

                this.observer = new MutationObserver(() => {
                    const nowResult = present(RESULT)
                    const nowWon = present(DUEL_WON)

                    if (moments.includes('duel') && nowWon && ! won) {
                        this.ask('duel')
                    } else if (moments.includes('result') && nowResult && ! result) {
                        this.ask('result')
                    }

                    result = nowResult
                    won = nowWon
                })
                this.observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-duel-phase', 'data-testid'] })
            }

            if (moments.includes('votes')) {
                this.onVote = () => {
                    const votes = Number(stored(VOTES_KEY, 'sessionStorage') ?? 0) + 1

                    store(VOTES_KEY, String(votes), 'sessionStorage')

                    // The 3rd vote of a guest already opens the window about their waiting votes: this asks later.
                    if (votes === 5) {
                        this.ask('votes')
                    }
                }
                window.addEventListener('post-voted', this.onVote)
            }

            // A visit on another day, asked away from a game: a game's screens are the game's. The first day is kept
            // wherever it came, a game's screen too.
            if (moments.includes('visit')) {
                const today = new Date().toISOString().slice(0, 10)
                const first = stored(FIRST_DAY_KEY)

                if (first === null) {
                    store(FIRST_DAY_KEY, today)
                } else if (first < today && ! present('[data-testid="game-page"]')) {
                    this.timer = setTimeout(() => this.ask('visit'), 8000)
                }
            }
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

            if (this.destroyed || ! this.eligible()) {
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

        showHow() {
            this.how = true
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

            // What the browser's own question was answered, whether or not the site then kept the subscription.
            const answer = Notification.permission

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
