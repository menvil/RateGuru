{{--
    Subscribes this browser from Growth → Notifications: registers the site's
    service worker (public/sw.js, scope the whole site), asks the browser for
    permission — from the click itself, as Safari requires — subscribes with
    the site's public key and hands the subscription, the browser's time
    zone and whether this is an installed app to the page.

    Registered once, before Alpine starts; a re-render keeps the registration.
--}}
<script>
    (() => {
        const keyBytes = (base64url) => {
            const base64 = base64url.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(base64url.length / 4) * 4, '=')

            return Uint8Array.from(atob(base64), (character) => character.charCodeAt(0))
        }

        const register = () => window.Alpine.data('rgAdminPushDevice', (publicKey) => ({
            busy: false,
            message: '',
            async subscribe() {
                if (! ('serviceWorker' in navigator) || ! ('PushManager' in window) || ! ('Notification' in window)) {
                    this.message = 'This browser can’t receive notifications. On iPhone, add the site to the Home Screen and open it from there.'

                    return
                }

                this.busy = true
                this.message = ''

                try {
                    const permission = await Notification.requestPermission()

                    if (permission !== 'granted') {
                        this.message = permission === 'denied'
                            ? 'Notifications are blocked for this site. Allow them in the browser’s site settings, then try again.'
                            : 'The browser asked nothing or you closed it. Try again.'

                        return
                    }

                    const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' })
                    await navigator.serviceWorker.ready

                    const existing = await registration.pushManager.getSubscription()
                    const subscription = existing ?? await registration.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: keyBytes(publicKey),
                    })

                    await this.$wire.subscribeBrowser(
                        subscription.toJSON(),
                        Intl.DateTimeFormat().resolvedOptions().timeZone ?? null,
                        window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true,
                    )
                } catch (error) {
                    this.message = 'The browser couldn’t subscribe: ' + (error?.message ?? 'unknown error')
                } finally {
                    this.busy = false
                }
            },
        }))

        window.Alpine ? register() : document.addEventListener('alpine:init', register, { once: true })
    })()
</script>
