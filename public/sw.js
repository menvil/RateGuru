/*
 * The site's service worker (docs/architecture/push.md, "Service worker").
 *
 * It shows pushes and opens them, and tells the site when the browser
 * renewed its subscription: no fetch handler, and no cached page — its one
 * cache entry is a renewal report waiting to be told — so every page,
 * Livewire request and asset goes to the network exactly as it would
 * without it.
 *
 * A push always shows something — Safari takes the permission back from a
 * site whose pushes show nothing — then tells the site it was shown, at the
 * signed address the push carries, which reads no cookie and starts no
 * session: a push arriving is not its person coming back. Opening it goes
 * through its signed open address, which counts the open and leads on to
 * the page it is about.
 */

self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(Promise.all([self.clients.claim(), retryRenewal()])))

const read = (event) => {
    try {
        const data = event.data ? event.data.json() : null

        return data && typeof data === 'object' ? data : {}
    } catch {
        return {}
    }
}

// Only an address of this site, as the push's own signed paths are.
const onSite = (path) => (typeof path === 'string' && /^\/(?![/\\])/.test(path) ? path : '/')

self.addEventListener('push', (event) => {
    const data = read(event)
    const title = typeof data.title === 'string' && data.title !== '' ? data.title : 'New notification'
    const shown = self.registration.showNotification(title, {
        body: typeof data.body === 'string' ? data.body : '',
        lang: typeof data.lang === 'string' ? data.lang : '',
        dir: data.dir === 'rtl' ? 'rtl' : 'ltr',
        tag: typeof data.tag === 'string' && data.tag !== '' ? data.tag : undefined,
        icon: '/android-chrome-192x192.png',
        badge: '/favicon-32x32.png',
        data: { open: onSite(data.open) },
    })

    // Said once the notification is up. Same-origin credentials only so a site behind Basic Auth (staging) lets it in.
    const receipt = shown.then(() => (typeof data.shown === 'string' && data.shown.startsWith('/push/receipts/')
        ? fetch(data.shown, { method: 'POST', credentials: 'same-origin', keepalive: true }).catch(() => undefined)
        : undefined))

    // A renewal the site never heard of is told again while the worker is awake anyway.
    event.waitUntil(Promise.all([receipt, retryRenewal()]))
})

// The browser replaced the subscription on its own — its push service renewed it: the site is told, so pushes keep
// coming to the new one with everything the old one carried. The old one's auth secret proves it is this browser's.
//
// Until the site answers, each renewal is kept in the worker's own cache, in order, and told again: on the next push,
// when a new version of the worker takes over, and when a page of the site asks it to. Told in order, a renewal the site
// already took changes nothing and the next one goes on from it, so the site ends at the browser's newest address
// whether or not an earlier answer was lost. A network error, a refusal for too many requests or a server error is
// tried again; any other answer settles that renewal.
const PENDING = new Request('/push/subscriptions/renew/pending')

const tell = async (report) => {
    const response = await fetch('/push/subscriptions/renew', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(report),
    }).catch(() => null)

    return response !== null && response.status !== 429 && response.status < 500
}

const kept = async (cache) => {
    const reports = await (await cache.match(PENDING))?.json().catch(() => null)

    return Array.isArray(reports) ? reports : []
}

// One run at a time, however many tabs and events ask, and the renewals that come meanwhile join the queue behind it.
let telling = Promise.resolve()

const queue = (work) => {
    telling = telling.then(work, work).catch(() => undefined)

    return telling
}

const tellKept = async () => {
    const cache = await caches.open('rg-push')
    const reports = await kept(cache)
    let told = 0

    while (told < reports.length && await tell(reports[told])) {
        told++
    }

    await (told === reports.length
        ? cache.delete(PENDING)
        : cache.put(PENDING, new Response(JSON.stringify(reports.slice(told)), { headers: { 'Content-Type': 'application/json' } })))
}

const retryRenewal = () => queue(() => tellKept().catch(() => undefined))

self.addEventListener('pushsubscriptionchange', (event) => {
    event.waitUntil((async () => {
        const old = event.oldSubscription
        const key = old?.options?.applicationServerKey

        if (! old || ! key) {
            return
        }

        const fresh = event.newSubscription ?? await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })
        const previous = old.toJSON()
        const report = { old: { endpoint: previous.endpoint, auth: previous.keys?.auth ?? '' }, subscription: fresh.toJSON() }

        await queue(async () => {
            try {
                const cache = await caches.open('rg-push')

                await cache.put(PENDING, new Response(JSON.stringify([...await kept(cache), report]), { headers: { 'Content-Type': 'application/json' } }))
                await tellKept()
            } catch {
                // No cache to keep it in: told once, as it is.
                await tell(report)
            }
        })
    })())
})

self.addEventListener('message', (event) => {
    if (event.data === 'rg-retry-renewal') {
        event.waitUntil(retryRenewal())
    }
})

self.addEventListener('notificationclick', (event) => {
    event.notification.close()

    event.waitUntil(self.clients.openWindow(onSite(event.notification.data?.open)))
})
