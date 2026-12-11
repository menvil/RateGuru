/*
 * The site's service worker (docs/architecture/push.md, "Service worker").
 *
 * It shows pushes and opens them, nothing else: no fetch handler and no
 * cache, so every page, Livewire request and asset goes to the network
 * exactly as it would without it.
 *
 * A push always shows something — Safari takes the permission back from a
 * site whose pushes show nothing — then tells the site it was shown, at the
 * signed address the push carries, which reads no cookie and starts no
 * session: a push arriving is not its person coming back. Opening it goes
 * through its signed open address, which counts the open and leads on to
 * the page it is about.
 */

self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()))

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

    event.waitUntil(receipt)
})

self.addEventListener('notificationclick', (event) => {
    event.notification.close()

    event.waitUntil(self.clients.openWindow(onSite(event.notification.data?.open)))
})
