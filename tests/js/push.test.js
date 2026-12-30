import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, jsonResponse, load, meta, override, settle, stubAlpine, stubFetch } from './support.js';

const TODAY = '2026-12-30';
const SEEN_KEY = 'rg.push.seen';
const OPENED_KEY = 'rg.app.opened';
const INSTALLED_KEY = 'rg.app.installed';
const DAY = 86_400_000;

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
const ANDROID = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';
const MAC_SAFARI = (version) => `Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/${version}.0 Safari/605.1.15`;
const MAC_CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

// The site's key as a page names it (base64url), and the bytes the browser keeps of it.
const PUBLIC_KEY = 'AQID';
const keyBuffer = (bytes) => new Uint8Array(bytes).buffer;

const subscriptionWith = (bytes = [1, 2, 3]) => ({
    toJSON: () => ({ endpoint: 'https://push.example/1', keys: { auth: 'auth-1', p256dh: 'p-1' } }),
    options: { applicationServerKey: keyBuffer(bytes) },
    unsubscribe: vi.fn(async () => true),
});

// A browser that can get notifications, with the answer to its own question, the subscription it has and the
// service worker that keeps it.
function pushBrowser({ permission = 'granted', answer = 'granted', subscription = null, agent = ANDROID, standalone = false, touch = 0 } = {}) {
    const pushManager = { getSubscription: vi.fn(async () => subscription), subscribe: vi.fn(async () => subscriptionWith()) };
    const worker = { pushManager };
    const serviceWorker = {
        register: vi.fn(async () => worker),
        ready: Promise.resolve(worker),
        getRegistration: vi.fn(async () => worker),
        controller: { postMessage: vi.fn() },
    };
    const notification = { permission, requestPermission: vi.fn(async () => (notification.permission = answer)) };

    override(navigator, 'serviceWorker', serviceWorker);
    override(navigator, 'userAgent', agent);
    override(navigator, 'platform', agent === IPHONE ? 'iPhone' : 'Linux');
    override(navigator, 'maxTouchPoints', touch);
    vi.stubGlobal('PushManager', class {});
    vi.stubGlobal('Notification', notification);
    vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(display-mode: standalone)' && standalone }));

    return { serviceWorker, pushManager, notification };
}

const calls = (fetch, url) => fetch.mock.calls.filter(([called]) => called === url).map(([, init]) => JSON.parse(init.body));

describe('push', () => {
    let alpine;
    let module;

    beforeEach(async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
        vi.setSystemTime(new Date(`${TODAY}T10:00:00Z`));
        meta('csrf-token', 'csrf-1');
        document.documentElement.lang = 'en';
        alpine = stubAlpine();
    });

    const loadPush = async () => {
        module = await load('push');

        return module;
    };

    describe('what a page asks about this browser', () => {
        it('can get notifications with a service worker, push and notifications', async () => {
            pushBrowser();
            await loadPush();

            expect(window.rgPush.supported()).toBe(true);
        });

        it('cannot without push', async () => {
            pushBrowser();
            vi.stubGlobal('PushManager', undefined);
            delete window.PushManager;
            await loadPush();

            expect(window.rgPush.supported()).toBe(false);
        });

        it.each([
            ['an iPhone in Safari', { agent: IPHONE }, true],
            ['an iPad that says it is a Mac', { agent: MAC_SAFARI(18), touch: 5 }, true],
            ['an iPhone opened from the Home Screen', { agent: IPHONE, standalone: true }, false],
            ['an Android phone', { agent: ANDROID }, false],
        ])('says %s must first be added to the Home Screen: %s', async (_, browser, needs) => {
            pushBrowser(browser);
            override(navigator, 'platform', browser.touch ? 'MacIntel' : navigator.platform);
            await loadPush();

            expect(window.rgPush.needsHomeScreen()).toBe(needs);
        });
    });

    describe('subscribing', () => {
        it('gives nothing when the person says no to the browser’s question', async () => {
            const { serviceWorker } = pushBrowser({ permission: 'default', answer: 'denied' });
            await loadPush();

            await expect(window.rgPush.subscribe(PUBLIC_KEY)).resolves.toBeNull();
            expect(serviceWorker.register).not.toHaveBeenCalled();
        });

        it('gives nothing, and asks nothing, in a browser with no notifications', async () => {
            const { serviceWorker } = pushBrowser({ permission: 'default' });
            vi.stubGlobal('Notification', undefined);
            delete window.Notification;
            await loadPush();

            await expect(window.rgPush.subscribe(PUBLIC_KEY)).resolves.toBeNull();
            expect(serviceWorker.register).not.toHaveBeenCalled();
        });

        it('subscribes with the site’s key and tells the site, which then knows the browser for today', async () => {
            const { serviceWorker, pushManager } = pushBrowser({ permission: 'default' });
            const fetch = stubFetch({});
            await loadPush();

            const subscription = await window.rgPush.subscribe(PUBLIC_KEY);

            expect(serviceWorker.register).toHaveBeenCalledWith('/sw.js', { scope: '/' });
            expect(pushManager.subscribe).toHaveBeenCalledWith({ userVisibleOnly: true, applicationServerKey: new Uint8Array([1, 2, 3]) });
            const [sent] = calls(fetch, '/push/subscriptions');
            expect(sent).toMatchObject({ subscription: subscription.toJSON(), standalone: false, key: PUBLIC_KEY });
            expect(sent.timezone).toEqual(expect.any(String));
            expect(fetch.mock.calls[0][1].headers['X-CSRF-TOKEN']).toBe('csrf-1');
            expect(localStorage.getItem(SEEN_KEY)).toMatch(new RegExp(`^${TODAY}\\|en\\|[0-9a-f]+$`));
        });

        it('keeps a subscription made with the same key', async () => {
            const existing = subscriptionWith([1, 2, 3]);
            const { pushManager } = pushBrowser({ subscription: existing });
            stubFetch({});
            await loadPush();

            await expect(window.rgPush.subscribe(PUBLIC_KEY)).resolves.toBe(existing);
            expect(pushManager.subscribe).not.toHaveBeenCalled();
        });

        it('makes again one made with a key since replaced', async () => {
            const old = subscriptionWith([9, 9, 9]);
            const { pushManager } = pushBrowser({ subscription: old });
            stubFetch({});
            await loadPush();

            await window.rgPush.subscribe(PUBLIC_KEY);

            expect(old.unsubscribe).toHaveBeenCalled();
            expect(pushManager.subscribe).toHaveBeenCalled();
        });

        it('fails when the site does not keep the subscription', async () => {
            pushBrowser();
            stubFetch(jsonResponse({}, { status: 500 }));
            await loadPush();

            await expect(window.rgPush.subscribe(PUBLIC_KEY)).rejects.toThrow('The site did not keep the subscription.');
            expect(localStorage.getItem(SEEN_KEY)).toBeNull();
        });

        it('turns notifications off: the site forgets the subscription, then the browser', async () => {
            const subscription = subscriptionWith();
            pushBrowser({ subscription });
            const fetch = stubFetch({});
            await loadPush();

            await window.rgPush.unsubscribe();

            expect(fetch.mock.calls[0][1].method).toBe('DELETE');
            expect(calls(fetch, '/push/subscriptions')).toEqual([{ endpoint: 'https://push.example/1', auth: 'auth-1' }]);
            expect(subscription.unsubscribe).toHaveBeenCalled();
        });

        it('turns them off in the browser even when the site cannot be told', async () => {
            const subscription = subscriptionWith();
            pushBrowser({ subscription });
            stubFetch(new TypeError('offline'));
            await loadPush();

            await window.rgPush.unsubscribe();

            expect(subscription.unsubscribe).toHaveBeenCalled();
        });
    });

    describe('saying the browser was seen', () => {
        it('tells the site once a page is in, and remembers it for the day once the site found it', async () => {
            const { serviceWorker } = pushBrowser({ subscription: subscriptionWith() });
            const fetch = stubFetch({ found: true });
            await loadPush();

            module.pageIn();
            await settle();
            module.pageIn();
            await settle();

            expect(calls(fetch, '/push/subscriptions/seen')).toEqual([{ endpoint: 'https://push.example/1', auth: 'auth-1', standalone: false, timezone: expect.any(String) }]);
            expect(serviceWorker.controller.postMessage).toHaveBeenCalledWith('rg-retry-renewal');
        });

        it('says it again on the next page when the site did not find it', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            const fetch = stubFetch({ found: false });
            await loadPush();

            module.pageIn();
            await settle();
            module.pageIn();
            await settle();

            expect(calls(fetch, '/push/subscriptions/seen')).toHaveLength(2);
        });

        it('says it again when the page is in another language', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            const fetch = stubFetch({ found: true });
            await loadPush();

            module.pageIn();
            await settle();
            document.documentElement.lang = 'hi';
            module.pageIn();
            await settle();

            expect(calls(fetch, '/push/subscriptions/seen')).toHaveLength(2);
        });

        it('says it again in a new session of the site', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            const fetch = stubFetch({ found: true });
            await loadPush();

            module.pageIn();
            await settle();
            document.querySelector('meta[name="csrf-token"]').content = 'csrf-2';
            module.pageIn();
            await settle();

            expect(calls(fetch, '/push/subscriptions/seen')).toHaveLength(2);
        });

        it('says nothing without notifications on, or without a subscription', async () => {
            pushBrowser({ permission: 'default', subscription: subscriptionWith() });
            const fetch = stubFetch({ found: true });
            await loadPush();
            module.pageIn();
            await settle();

            pushBrowser({ subscription: null });
            module.pageIn();
            await settle();

            expect(calls(fetch, '/push/subscriptions/seen')).toEqual([]);
        });

        it('says it again at a turn of the measurement switch, not trusting an answer to the report before it', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            let answer;
            const fetch = stubFetch(() => new Promise((resolve) => (answer = resolve)));
            await loadPush();

            module.pageIn();
            await settle();
            window.dispatchEvent(new Event('rg:measurement-changed'));
            answer(jsonResponse({ found: true }));
            await settle(40);

            expect(calls(fetch, '/push/subscriptions/seen')).toHaveLength(2);
            answer(jsonResponse({ found: true }));
            await settle(40);
            expect(localStorage.getItem(SEEN_KEY)).toMatch(new RegExp(`^${TODAY}\\|en\\|`));
        });

        it('forgets the day kept at a turn of the switch', async () => {
            pushBrowser({ permission: 'default' });
            localStorage.setItem(SEEN_KEY, `${TODAY}|en|abc`);
            await loadPush();

            window.dispatchEvent(new Event('rg:measurement-changed'));

            expect(localStorage.getItem(SEEN_KEY)).toBeNull();
        });
    });

    describe('saying the installed app opened', () => {
        it('tells the site once a day, and knows the app is installed', async () => {
            pushBrowser({ permission: 'default', standalone: true });
            const fetch = stubFetch({ recorded: true });
            await loadPush();

            module.pageIn();
            await settle();
            module.pageIn();
            await settle();

            expect(calls(fetch, '/app/opens')).toEqual([{ platform: 'android' }]);
            expect(localStorage.getItem(OPENED_KEY)).toBe(TODAY);
            expect(localStorage.getItem(INSTALLED_KEY)).toBe('1');
        });

        it('says nothing in a browser tab', async () => {
            pushBrowser({ permission: 'default' });
            const fetch = stubFetch({ recorded: true });
            await loadPush();

            module.pageIn();
            await settle();

            expect(calls(fetch, '/app/opens')).toEqual([]);
        });

        it('waits, where measurement is off, until it is turned back on', async () => {
            pushBrowser({ permission: 'default', standalone: true });
            const fetch = stubFetch({ recorded: false, measured: false }, { recorded: true });
            await loadPush();

            module.pageIn();
            await settle();
            module.pageIn();
            await settle();
            expect(calls(fetch, '/app/opens')).toHaveLength(1);

            window.dispatchEvent(new Event('rg:measurement-changed'));
            await settle();
            expect(calls(fetch, '/app/opens')).toHaveLength(2);
            expect(localStorage.getItem(OPENED_KEY)).toBe(TODAY);
        });

        it('says it again on the next page when the site did not keep it', async () => {
            pushBrowser({ permission: 'default', standalone: true });
            const fetch = stubFetch(new TypeError('offline'), { recorded: true });
            await loadPush();

            module.pageIn();
            await settle();
            module.pageIn();
            await settle();

            expect(calls(fetch, '/app/opens')).toHaveLength(2);
        });
    });

    describe('the window that asks to turn notifications on', () => {
        const options = { publicKey: PUBLIC_KEY, moments: ['result', 'duel', 'votes', 'visit'], againDays: 7, texts: {} };

        const asking = (overrides = {}) => {
            const element = html('<div data-testid="push-ask"></div>');
            const made = alpine.make('rgPushAsk', { ...options, ...overrides }, { $el: element });
            made.init();

            return made;
        };

        const asks = (fetch) => calls(fetch, '/push/asks');

        it('opens when a game’s result appears on the page, for a day of quiet', async () => {
            pushBrowser({ permission: 'default' });
            const fetch = stubFetch({});
            await loadPush();
            const ask = asking();

            html('<div data-testid="game-step-full_result"></div>');
            await settle();

            expect(ask.open).toBe(true);
            expect(ask.variant).toBe('game');
            expect(asks(fetch)).toEqual([{ moment: 'result', step: 'shown' }]);
            expect(Number(localStorage.getItem('rg.push.quiet-until'))).toBe(Date.now() + DAY);
        });

        it('takes a result the page came with for no moment', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            html('<div data-testid="game-step-full_result"></div>');
            await loadPush();
            const ask = asking();

            document.body.append(document.createElement('p'));
            await settle();

            expect(ask.open).toBe(false);
        });

        it('takes a result locked behind sign-up for no moment: the sign-up is what is asked there', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            await loadPush();
            const ask = asking();

            html('<div data-testid="game-step-full_result" data-result-locked></div>');
            await settle();

            expect(ask.open).toBe(false);
        });

        it('opens when a duel is won', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            await loadPush();
            const ask = asking();
            const duel = html('<div data-duel-phase="playing"></div>');

            duel.dataset.duelPhase = 'won';
            await settle();

            expect(ask.moment).toBe('duel');
        });

        it('opens at the fifth vote of a visit, asking for the feed', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            await loadPush();
            const ask = asking();

            for (let vote = 1; vote <= 4; vote++) {
                window.dispatchEvent(new Event('post-voted'));
            }
            await settle();
            expect(ask.open).toBe(false);

            window.dispatchEvent(new Event('post-voted'));
            await settle();
            expect(ask.open).toBe(true);
            expect(ask.variant).toBe('feed');
            expect(sessionStorage.getItem('rg.push.votes')).toBe('5');
        });

        it('counts no votes where neither offer is drawn', async () => {
            pushBrowser({ permission: 'default' });
            await loadPush();

            window.dispatchEvent(new Event('post-voted'));

            expect(sessionStorage.getItem('rg.push.votes')).toBeNull();
        });

        it('opens on a visit another day, away from a game, after a while', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            localStorage.setItem('rg.push.first-day', '2026-12-01');
            await loadPush();
            const ask = asking();

            vi.advanceTimersByTime(8_000);
            await settle();

            expect(ask.moment).toBe('visit');
            expect(ask.variant).toBe('any');
        });

        it.each([
            ['the same day', TODAY, ''],
            ['a game’s page', '2026-12-01', '<div data-testid="game-page"></div>'],
        ])('asks nothing for a visit on %s', async (_, first, page) => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            localStorage.setItem('rg.push.first-day', first);
            if (page) {
                html(page);
            }
            await loadPush();
            const ask = asking();

            vi.advanceTimersByTime(10_000);
            await settle();

            expect(ask.open).toBe(false);
        });

        it('remembers the first day of a first visit, and asks nothing on it', async () => {
            pushBrowser({ permission: 'default' });
            await loadPush();
            const ask = asking();

            vi.advanceTimersByTime(10_000);
            await settle();

            expect(localStorage.getItem('rg.push.first-day')).toBe(TODAY);
            expect(ask.open).toBe(false);
        });

        it.each([
            ['has answered the browser’s question', { permission: 'denied' }, false],
            ['is in its quiet days', { permission: 'default' }, true],
        ])('never asks a browser that %s', async (_, browser, quiet) => {
            pushBrowser(browser);
            if (quiet) {
                localStorage.setItem('rg.push.quiet-until', String(Date.now() + DAY));
            }
            stubFetch({});
            await loadPush();
            const ask = asking();

            html('<div data-testid="game-step-full_result"></div>');
            await settle();

            expect(ask.open).toBe(false);
        });

        it('never asks a browser already subscribed', async () => {
            pushBrowser({ permission: 'default', subscription: subscriptionWith() });
            stubFetch({});
            await loadPush();
            const ask = asking();

            await ask.ask('result');

            expect(ask.open).toBe(false);
        });

        it('asks once a page, whichever moment comes first, until wire:navigate brings another', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            await loadPush();
            const first = asking();
            const second = asking();

            await first.ask('result');
            // Not for the day of quiet the first one set: the page has had its offer.
            localStorage.removeItem('rg.push.quiet-until');
            await second.ask('votes');
            expect(first.open).toBe(true);
            expect(second.open).toBe(false);

            document.dispatchEvent(new Event('livewire:navigated'));
            localStorage.removeItem('rg.push.quiet-until');
            const third = asking();
            await third.ask('votes');
            expect(third.open).toBe(true);
        });

        it('shows an iPhone how to add the site, with the hand-over code in the manifest', async () => {
            pushBrowser({ permission: 'default', agent: IPHONE });
            vi.stubGlobal('Notification', undefined);
            delete window.Notification;
            html('<link rel="manifest" href="/manifest.webmanifest" data-rg-manifest>', document.head);
            const fetch = stubFetch((url) => (url === '/app/handover' ? jsonResponse({ code: 'H4ND' }) : jsonResponse({})));
            await loadPush();
            const ask = asking();

            await ask.ask('result');
            await ask.showHow();

            expect(ask.variant).toBe('ios');
            expect(new URL(document.querySelector('link[data-rg-manifest]').href).searchParams.get('handover')).toBe('H4ND');
            expect(asks(fetch).map(({ step }) => step)).toEqual(['shown', 'how_to']);
        });

        it('keeps quiet for the days set after Not now', async () => {
            pushBrowser({ permission: 'default' });
            const fetch = stubFetch({});
            await loadPush();
            const ask = asking();
            await ask.ask('result');

            ask.notNow();

            expect(ask.open).toBe(false);
            expect(Number(localStorage.getItem('rg.push.quiet-until'))).toBe(Date.now() + 7 * DAY);
            expect(asks(fetch).map(({ step }) => step)).toEqual(['shown', 'dismissed']);
        });

        it('turns notifications on, says so and closes a little later', async () => {
            pushBrowser({ permission: 'default', answer: 'granted' });
            const fetch = stubFetch({});
            await loadPush();
            const ask = asking();
            await ask.ask('votes');

            await ask.notify();

            expect(ask.done).toBe(true);
            expect(ask.busy).toBe(false);
            expect(asks(fetch).map(({ step }) => step)).toEqual(['shown', 'accepted', 'allowed']);
            vi.advanceTimersByTime(4_000);
            expect(ask.open).toBe(false);
        });

        it.each([
            ['denied', 'blocked'],
            ['default', 'no_answer'],
        ])('closes for the quiet days when the browser’s question was answered %s', async (answer, step) => {
            pushBrowser({ permission: 'default', answer });
            const fetch = stubFetch({});
            await loadPush();
            const ask = asking();
            await ask.ask('votes');

            await ask.notify();

            expect(ask.open).toBe(false);
            expect(ask.done).toBe(false);
            expect(asks(fetch).at(-1)).toEqual({ moment: 'votes', step });
            expect(Number(localStorage.getItem('rg.push.quiet-until'))).toBe(Date.now() + 7 * DAY);
        });

        it('sits above the cookie notice while it shows at the bottom of the screen', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            override(window, 'innerHeight', 800);
            html('<div data-testid="cookie-notice"></div>').getBoundingClientRect = () => ({ top: 700, bottom: 800, height: 100 });
            await loadPush();
            const ask = asking();

            await ask.ask('result');

            expect(ask.$el.style.bottom).toBe('108px');
        });

        it('stops watching when the page takes it away, and opens for no answer that comes after', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            await loadPush();
            const ask = asking();

            ask.destroy();
            html('<div data-testid="game-step-full_result"></div>');
            await settle();
            await ask.ask('result');

            expect(ask.open).toBe(false);
        });
    });

    describe('the Notifications page', () => {
        const settings = (wire = {}, known = true) => {
            const made = alpine.make('rgPushSettings', { publicKey: PUBLIC_KEY, known, texts: { failed: 'Could not.', turnedOff: 'Off.', saved: 'Saved.' } }, {
                $wire: { subscriptionId: 5, identify: vi.fn(async () => {}), turnOff: vi.fn(async () => {}), ...wire },
            });

            return made;
        };

        it.each([
            ['unsupported', { agent: ANDROID }],
            ['home-screen', { agent: IPHONE }],
        ])('says %s where the browser cannot get notifications', async (state, browser) => {
            pushBrowser(browser);
            vi.stubGlobal('PushManager', undefined);
            delete window.PushManager;
            await loadPush();
            const page = settings();

            await page.init();

            expect(page.state).toBe(state);
        });

        it('says they are blocked where the person said no', async () => {
            pushBrowser({ permission: 'denied' });
            await loadPush();
            const page = settings();

            await page.init();

            expect(page.state).toBe('blocked');
        });

        it('says they are off without a subscription', async () => {
            pushBrowser({ permission: 'default' });
            await loadPush();
            const page = settings();

            await page.init();

            expect(page.state).toBe('off');
        });

        it('makes the site know a subscription it does not, and says what it said', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            await loadPush();
            const page = settings({ subscriptionId: null }, false);

            await page.init();

            expect(page.$wire.identify).toHaveBeenCalledWith(subscriptionWith().toJSON(), false, expect.any(String));
            expect(page.state).toBe('off');
        });

        it('says they are on for a subscription the site knows', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            await loadPush();
            const page = settings();

            await page.init();

            expect(page.$wire.identify).not.toHaveBeenCalled();
            expect(page.state).toBe('on');
        });

        it('turns them on', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch({});
            await loadPush();
            const page = settings();

            await page.turnOn();

            expect(page.$wire.identify).toHaveBeenCalled();
            expect(page.state).toBe('on');
            expect(page.busy).toBe(false);
        });

        it('says they are blocked when the person says no as they turn them on', async () => {
            pushBrowser({ permission: 'default', answer: 'denied' });
            await loadPush();
            const page = settings();

            await page.turnOn();

            expect(page.state).toBe('blocked');
        });

        it('says it could not when the site did not keep them', async () => {
            pushBrowser({ permission: 'default' });
            stubFetch(jsonResponse({}, { status: 500 }));
            await loadPush();
            const page = settings();

            await page.turnOn();

            expect(page.message).toBe('Could not.');
            expect(page.busy).toBe(false);
        });

        it('turns them off', async () => {
            pushBrowser({ subscription: subscriptionWith() });
            stubFetch({});
            await loadPush();
            const page = settings();

            await page.turnOff();

            expect(page.$wire.turnOff).toHaveBeenCalled();
            expect(page.message).toBe('Off.');
        });

        it('says a change was saved, for a moment', async () => {
            pushBrowser();
            await loadPush();
            const page = settings();

            page.saved();
            expect(page.message).toBe('Saved.');

            vi.advanceTimersByTime(2_500);
            expect(page.message).toBe('');
        });
    });

    describe('installing the site as an app', () => {
        const offer = (platforms = 'android,ios,desktop') => html(`<div data-testid="app-install" data-platforms="${platforms}"></div>`);

        const installPrompt = (outcome = 'accepted') => {
            const event = new Event('beforeinstallprompt', { cancelable: true });
            event.prompt = vi.fn();
            event.userChoice = Promise.resolve({ outcome });

            return event;
        };

        it.each([
            [ANDROID, 'android'],
            [IPHONE, 'ios'],
            [MAC_CHROME, 'desktop'],
        ])('tells the kind of device', async (agent, platform) => {
            pushBrowser({ agent });
            await loadPush();

            expect(window.rgApp.platform()).toBe(platform);
        });

        it.each([
            [MAC_SAFARI(26), true],
            [MAC_SAFARI(18), false],
            [MAC_CHROME, false],
            [IPHONE, false],
        ])('tells Safari on a Mac that can add the site to the Dock', async (agent, can) => {
            pushBrowser({ agent });
            override(navigator, 'platform', 'MacIntel');
            await loadPush();

            expect(window.rgApp.macSafari()).toBe(can);
        });

        it('keeps the browser’s own Install for a good moment where the site offers it', async () => {
            pushBrowser();
            offer();
            await loadPush();
            const event = installPrompt('dismissed');

            window.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(true);
            expect(window.rgApp.canPrompt()).toBe(true);
            await expect(window.rgApp.prompt()).resolves.toBe('dismissed');
            expect(event.prompt).toHaveBeenCalled();
            await expect(window.rgApp.prompt()).resolves.toBe('unavailable');
        });

        it.each([
            ['the page offers nothing', () => {}],
            ['the site is installed already', () => offer() && localStorage.setItem(INSTALLED_KEY, '1')],
            ['the offer is for other devices', () => offer('ios')],
            ['it is in its quiet days', () => offer() && localStorage.setItem('rg.install.quiet-until', String(Date.now() + DAY))],
        ])('leaves the browser’s own Install to the browser where %s', async (_, arrange) => {
            pushBrowser();
            arrange();
            await loadPush();
            const event = installPrompt();

            window.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(false);
            expect(window.rgApp.canPrompt()).toBe(false);
        });

        it('knows the site is installed once it is, from the offer or the browser’s menu', async () => {
            pushBrowser();
            offer();
            await loadPush();
            window.dispatchEvent(installPrompt());

            module.appInstalled();

            expect(window.rgApp.canPrompt()).toBe(false);
            expect(localStorage.getItem(INSTALLED_KEY)).toBe('1');
        });

        it('asks the site whether this person has the app on this kind of device', async () => {
            pushBrowser({ agent: IPHONE });
            const fetch = stubFetch({ installed: true });
            await loadPush();

            await expect(window.rgApp.installed()).resolves.toBe(true);
            expect(fetch.mock.calls[0][0]).toBe('/app/installed?platform=ios');

            stubFetch(new TypeError('offline'));
            await expect(window.rgApp.installed()).resolves.toBe(false);
        });

        describe('the offer', () => {
            const installing = (overrides = {}) => {
                const made = alpine.make('rgAppInstall', { platforms: ['android', 'ios', 'desktop'], moments: ['result', 'votes'], againDays: 14, ...overrides }, { $el: document.body });
                made.init();

                return made;
            };

            const installs = (fetch) => calls(fetch, '/push/asks').filter((ask) => ask.offer === 'install');

            it('opens the browser’s own Install at a good moment', async () => {
                pushBrowser();
                offer();
                const fetch = stubFetch({ installed: false });
                await loadPush();
                window.dispatchEvent(installPrompt('accepted'));
                const app = installing();

                html('<div data-testid="game-step-full_result"></div>');
                await settle(40);

                expect(app.open).toBe(true);
                expect(app.variant).toBe('prompt');
                expect(installs(fetch)).toEqual([{ offer: 'install', moment: 'result', step: 'shown' }]);
            });

            it('installs, says so and remembers it', async () => {
                pushBrowser();
                offer();
                const fetch = stubFetch({ installed: false });
                await loadPush();
                window.dispatchEvent(installPrompt('accepted'));
                const app = installing();
                await app.offer('result');

                await app.install();

                expect(app.done).toBe(true);
                expect(localStorage.getItem(INSTALLED_KEY)).toBe('1');
                expect(installs(fetch).map(({ step }) => step)).toEqual(['shown', 'accepted', 'allowed']);
            });

            it('keeps quiet for the days set when the person says no to the browser’s Install', async () => {
                pushBrowser();
                offer();
                const fetch = stubFetch({ installed: false });
                await loadPush();
                window.dispatchEvent(installPrompt('dismissed'));
                const app = installing();
                await app.offer('result');

                await app.install();

                expect(app.open).toBe(false);
                expect(Number(localStorage.getItem('rg.install.quiet-until'))).toBe(Date.now() + 14 * DAY);
                expect(installs(fetch).map(({ step }) => step)).toEqual(['shown', 'accepted', 'blocked']);
            });

            it('waits for the next moment in a browser with no Install to offer yet', async () => {
                pushBrowser({ agent: MAC_CHROME });
                offer();
                stubFetch({ installed: false });
                await loadPush();
                const app = installing();

                await app.offer('result');

                expect(app.open).toBe(false);
                expect(app.asked).toBe(false);
            });

            it('keeps quiet for the days set for a person who has the app', async () => {
                pushBrowser();
                offer();
                stubFetch({ installed: true });
                await loadPush();
                window.dispatchEvent(installPrompt());
                const app = installing();

                await app.offer('result');

                expect(app.open).toBe(false);
                expect(Number(localStorage.getItem('rg.install.quiet-until'))).toBe(Date.now() + 14 * DAY);
            });

            it('shows an iPhone how to add the site', async () => {
                pushBrowser({ agent: IPHONE });
                offer();
                stubFetch((url) => (url === '/app/handover' ? jsonResponse({ code: 'H4ND' }) : jsonResponse({ installed: false })));
                html('<link rel="manifest" href="/manifest.webmanifest" data-rg-manifest>', document.head);
                await loadPush();
                const app = installing();
                await app.offer('votes');
                await app.showHow();

                expect(app.variant).toBe('ios');
                expect(document.querySelector('link[data-rg-manifest]').href).toContain('handover=H4ND');
            });

            it('is not offered beside the asking window on an iPhone, which asks the same there', async () => {
                pushBrowser({ agent: IPHONE });
                offer();
                await loadPush();
                expect(installing().stopWatching).toEqual(expect.any(Function));

                html('<div data-testid="push-ask"></div>');

                expect(installing().stopWatching).toBeNull();
            });

            it('is never offered in the app itself', async () => {
                pushBrowser({ standalone: true });
                offer();
                await loadPush();

                expect(installing().stopWatching).toBeNull();
            });

            it('keeps quiet for the days set after Not now', async () => {
                pushBrowser();
                offer();
                const fetch = stubFetch({ installed: false });
                await loadPush();
                window.dispatchEvent(installPrompt());
                const app = installing();
                await app.offer('result');

                app.notNow();

                expect(app.open).toBe(false);
                expect(installs(fetch).map(({ step }) => step)).toEqual(['shown', 'dismissed']);
            });
        });
    });
});
