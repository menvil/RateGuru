import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fire, formOf, html, load, meta, override, setVisibility, settle, stubFetch } from './support.js';

// BotD's verdict on the browser, as the test sets it.
const { botd } = vi.hoisted(() => ({ botd: { result: { bot: false } } }));

vi.mock('@fingerprintjs/botd', () => ({ load: async () => ({ detect: () => botd.result }) }));

// What the browser measured of the page — its navigation, when it was hidden, its paints and files — as each test
// names it; and the observers the script asks for paints and interactions, fed by the test.
let entries;
let observers;

class FakePerformanceObserver {
    static supportedEntryTypes = ['largest-contentful-paint', 'event'];

    constructor(callback) {
        this.callback = callback;
        this.waiting = [];
        observers.push(this);
    }

    observe(options) {
        this.options = options;
    }

    takeRecords() {
        return this.waiting.splice(0);
    }
}

const observed = (type, list) => observers.find((observer) => observer.options.type === type).callback({ getEntries: () => list });

const waiting = (type, list) => observers.find((observer) => observer.options.type === type).waiting.push(...list);

// The page shown or hidden, as the browser tells it: at this moment on the page's clock.
const turn = (state) => {
    setVisibility(state, { tell: false });
    fire(document, 'visibilitychange', { timeStamp: performance.now() });
};

// A touch, click, key or wheel the browser itself made, or a script.
const input = (type, { trusted = true, pointerType = 'mouse' } = {}) => fire(window, type, { isTrusted: trusted, pointerType });

const navigation = (overrides = {}) => ({
    activationStart: 0,
    domainLookupStart: 10,
    domainLookupEnd: 30,
    connectStart: 30,
    secureConnectionStart: 45,
    connectEnd: 80,
    requestStart: 85,
    responseStart: 285,
    loadEventEnd: 0,
    transferSize: 5_000,
    decodedBodySize: 20_000,
    serverTiming: [{ name: 'app', duration: 120.4 }],
    nextHopProtocol: 'h2',
    ...overrides,
});

const interaction = (overrides = {}) => ({
    interactionId: 7,
    name: 'pointerup',
    startTime: 1_000,
    duration: 120,
    processingStart: 1_030,
    processingEnd: 1_090,
    target: null,
    ...overrides,
});

describe('traffic', () => {
    let fetch;
    let beacon;

    const signals = (signal) => fetch.mock.calls.map(([, init]) => formOf(init)).filter((form) => form.signal === signal);
    const beacons = () => beacon.mock.calls.map(([, body]) => Object.fromEntries(body));
    const presence = () => signals('presence');

    const arrive = (token = 'arrival-1') => meta('rg-arrival', token);
    const measured = () => html('<meta name="rg-presence" data-media="https://media.example" data-static="https://static.example">', document.head);

    beforeEach(() => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'Date', 'performance'] });
        entries = { navigation: [], 'visibility-state': [], names: {} };
        observers = [];
        vi.spyOn(performance, 'getEntriesByType').mockImplementation((type) => entries[type] ?? []);
        vi.spyOn(performance, 'getEntriesByName').mockImplementation((name) => entries.names[name] ?? []);
        vi.stubGlobal('PerformanceObserver', FakePerformanceObserver);
        botd.result = { bot: false };
        meta('csrf-token', 'csrf-1');
        fetch = stubFetch({});
        beacon = vi.fn(() => true);
        override(navigator, 'sendBeacon', beacon);
        setVisibility('visible', { tell: false });
    });

    describe('the arrival token', () => {
        it('goes back once the page is in, with the page’s token', async () => {
            arrive();

            await load('traffic');

            const [url, init] = fetch.mock.calls[0];
            expect(url).toBe('/visit/signal');
            expect(init.method).toBe('POST');
            expect(init.keepalive).toBe(true);
            expect(init.headers['X-CSRF-TOKEN']).toBe('csrf-1');
            expect(formOf(init)).toEqual({ signal: 'opened', arrival: 'arrival-1' });
        });

        it('sends nothing for a page without one', async () => {
            await load('traffic');

            expect(fetch).not.toHaveBeenCalled();
        });

        it('goes back once however often the page is shown, and again for the next page’s own', async () => {
            arrive();
            await load('traffic');

            document.dispatchEvent(new Event('livewire:navigated'));
            document.querySelector('meta[name="rg-arrival"]').remove();
            arrive('arrival-1');
            document.dispatchEvent(new Event('livewire:navigated'));
            expect(signals('opened')).toHaveLength(1);

            document.querySelector('meta[name="rg-arrival"]').remove();
            arrive('arrival-2');
            document.dispatchEvent(new Event('livewire:navigated'));

            expect(signals('opened').map(({ arrival }) => arrival)).toEqual(['arrival-1', 'arrival-2']);
        });

        it('waits until a prerendered page is actually shown', async () => {
            arrive();
            override(document, 'prerendering', true);
            await load('traffic');
            expect(fetch).not.toHaveBeenCalled();

            override(document, 'prerendering', false);
            document.dispatchEvent(new Event('prerenderingchange'));

            expect(signals('opened')).toHaveLength(1);
        });
    });

    describe('signals', () => {
        it('wait until the page’s own token is back', async () => {
            arrive();
            let answer;
            fetch = stubFetch(() => new Promise((resolve) => (answer = resolve)), {});
            await load('traffic');

            window.rgTrafficSignal('signup_form', { post: 42, mode: 'login' });
            await settle();
            expect(signals('signup_form')).toEqual([]);

            answer(new Response('{}'));
            await settle();
            expect(signals('signup_form')).toEqual([{ signal: 'signup_form', post: '42', mode: 'login' }]);
        });

        it('go one after another, each once the one before has its answer', async () => {
            const answers = [];
            fetch = stubFetch(() => new Promise((resolve) => answers.push(resolve)));
            await load('traffic');

            window.rgTrafficSignal('signup_form', { trigger: 'header' });
            window.rgTrafficSignal('post_shared', { post: 1 });
            await settle();
            expect(fetch).toHaveBeenCalledTimes(1);

            answers[0](new Response('{}'));
            await settle();
            expect(fetch.mock.calls.map(([, init]) => formOf(init).signal)).toEqual(['signup_form', 'post_shared']);
        });

        it('go on after one that failed, or that the browser would not send', async () => {
            let call = 0;
            fetch = vi.fn(() => {
                call++;
                if (call === 1) {
                    return Promise.reject(new TypeError('offline'));
                }
                if (call === 2) {
                    throw new TypeError('blocked');
                }

                return Promise.resolve(new Response('{}'));
            });
            vi.stubGlobal('fetch', fetch);
            await load('traffic');

            window.rgTrafficSignal('one');
            window.rgTrafficSignal('two');
            window.rgTrafficSignal('three');
            await settle(40);

            expect(fetch).toHaveBeenCalledTimes(3);
        });

        it('wait until a prerendered page is shown', async () => {
            override(document, 'prerendering', true);
            await load('traffic');

            window.rgTrafficSignal('signup_form');
            await settle();
            expect(fetch).not.toHaveBeenCalled();

            override(document, 'prerendering', false);
            document.dispatchEvent(new Event('prerenderingchange'));
            await settle();
            expect(signals('signup_form')).toHaveLength(1);
        });

        it('are sent once for a form the page names, with what the page says showed it', async () => {
            html('<form data-rg-traffic-signal="signup_form" data-rg-traffic-mode="register" data-rg-traffic-trigger="page"></form>');
            html('<div data-rg-traffic-signal="signin_page"></div>');
            await load('traffic');

            document.dispatchEvent(new Event('livewire:navigated'));
            await settle();

            expect(signals('signup_form')).toEqual([{ signal: 'signup_form', mode: 'register', trigger: 'page' }]);
            expect(signals('signin_page')).toEqual([{ signal: 'signin_page' }]);
        });
    });

    describe('presence', () => {
        it('measures nothing on a page Traffic sources does not record', async () => {
            arrive();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(20_000);
            turn('hidden');

            expect(presence()).toEqual([]);
            expect(beacon).not.toHaveBeenCalled();
        });

        it('reports three seconds after a page is on screen, with the browser’s facts', async () => {
            arrive();
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(3_000);

            const [report] = presence();
            expect(report).toMatchObject({
                arrival: 'arrival-1',
                vis0: '1',
                tvis: '0',
                visms: '3000',
                ins: '0',
                unt: '0',
                hin: '0',
                wd: '0',
                auto: '0',
                frm: '0',
                gl: 'none',
                sw: String(screen.width),
                tzo: String(new Date().getTimezoneOffset()),
            });
            expect(report.tz).toBe(Intl.DateTimeFormat().resolvedOptions().timeZone);
            expect(report).not.toHaveProperty('tin');
        });

        it('says how long a page loaded behind the window waited to be seen — a popunder', async () => {
            measured();
            setVisibility('hidden', { tell: false });
            await load('traffic');

            await vi.advanceTimersByTimeAsync(5_000);
            expect(presence()).toEqual([]);

            turn('visible');
            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0]).toMatchObject({ vis0: '0', tvis: '5000', visms: '3000' });
        });

        it('reports after fifteen seconds whatever happened, a hidden page too', async () => {
            measured();
            setVisibility('hidden', { tell: false });
            await load('traffic');

            await vi.advanceTimersByTimeAsync(15_000);

            expect(presence()).toHaveLength(1);
            expect(presence()[0]).toMatchObject({ vis0: '0', visms: '0' });
        });

        it('reports by beacon when the page is hidden, with the session’s token', async () => {
            arrive();
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(1_000);
            turn('hidden');

            expect(beacon.mock.calls[0][0]).toBe('/visit/signal');
            expect(beacons()[0]).toMatchObject({ signal: 'presence', _token: 'csrf-1', arrival: 'arrival-1', visms: '1000' });
        });

        it('reports the ordinary way when the browser will not queue the beacon', async () => {
            measured();
            beacon.mockReturnValue(false);
            await load('traffic');

            turn('hidden');
            await settle();

            expect(presence()).toHaveLength(1);
        });

        it('reports by beacon when the page is left', async () => {
            measured();
            await load('traffic');

            window.dispatchEvent(new Event('pagehide'));

            expect(beacons()).toHaveLength(1);
        });

        it('reports nothing that did not change', async () => {
            measured();
            await load('traffic');

            turn('hidden');
            turn('visible');
            turn('hidden');

            expect(beacons()).toHaveLength(1);
        });

        it('names the first input the browser made, and how long after the page was seen', async () => {
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(1_000);
            input('pointerdown', { pointerType: 'touch' });
            input('touchstart');
            await vi.advanceTimersByTimeAsync(500);

            expect(presence().at(-1)).toMatchObject({ inkind: 'touch', tin: '1000', ins: '2' });
        });

        it.each([
            ['pointerdown', 'mouse', 'pointer'],
            ['keydown', undefined, 'key'],
            ['wheel', undefined, 'wheel'],
        ])('names a first %s as %s', async (type, pointerType, kind) => {
            measured();
            await load('traffic');

            input(type, { pointerType });
            await vi.advanceTimersByTimeAsync(500);

            expect(presence().at(-1).inkind).toBe(kind);
        });

        it('counts inputs a script made apart, but for keys a password manager types', async () => {
            measured();
            await load('traffic');

            input('pointerdown', { trusted: false });
            input('wheel', { trusted: false });
            input('keydown', { trusted: false });
            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0]).toMatchObject({ unt: '2', ins: '0' });
            expect(presence()[0]).not.toHaveProperty('inkind');
        });

        it('marks input made while the page was hidden', async () => {
            measured();
            await load('traffic');

            setVisibility('hidden', { tell: false });
            input('keydown');
            turn('hidden');

            expect(beacons()[0]).toMatchObject({ hin: '1', ins: '1' });
        });

        it('makes four reports, and more only for something seen first, eight at most', async () => {
            measured();
            await load('traffic');
            const reportNow = () => {
                input('wheel');
                turn('hidden');
                turn('visible');
            };

            for (let index = 0; index < 6; index++) {
                reportNow();
            }
            expect(beacons()).toHaveLength(4);

            // A slower response to input than any sent is news, up to the eighth report.
            for (let slower = 1; slower <= 6; slower++) {
                observed('event', [interaction({ interactionId: 100 + slower * 7, duration: 100 * slower, startTime: 100 * slower })]);
                reportNow();
            }
            expect(beacons()).toHaveLength(8);
        });

        it('sends the first page’s load time once it has it, even past the eighth report', async () => {
            measured();
            entries.navigation = [navigation({ loadEventEnd: 0 })];
            await load('traffic');
            const reportNow = () => {
                input('wheel');
                turn('hidden');
                turn('visible');
            };

            for (let slower = 1; slower <= 8; slower++) {
                observed('event', [interaction({ interactionId: slower * 7, duration: 100 * slower, startTime: 100 * slower })]);
                reportNow();
            }
            expect(beacons()).toHaveLength(8);

            entries.navigation = [navigation({ loadEventEnd: 4_000 })];
            reportNow();
            reportNow();

            expect(beacons()).toHaveLength(9);
            expect(beacons()[8].tload).toBe('4000');
        });

        it('takes BotD’s verdict along with the next report', async () => {
            botd.result = { bot: true, botKind: 'headless_chrome' };
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(0);
            await settle(40);
            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0].botd).toBe('headless_chrome');
        });

        it('says none for a browser BotD takes for a person', async () => {
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(0);
            await settle(40);
            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0].botd).toBe('none');
        });

        it.each([
            ['Cypress', () => (window.Cypress = {}), 8],
            ['a webdriver mark on the page', () => document.documentElement.setAttribute('webdriver', ''), 32],
            ['Playwright', () => (window.__playwright__binding__ = {}), 16],
        ])('marks %s driving the browser', async (_, arrange, mark) => {
            arrange();
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(3_000);
            delete window.Cypress;
            delete window.__playwright__binding__;

            expect(Number(presence()[0].auto) & mark).toBe(mark);
        });

        it('says how many cores and how much memory the device has, where the browser tells', async () => {
            override(navigator, 'hardwareConcurrency', 8);
            override(navigator, 'deviceMemory', 4);
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0]).toMatchObject({ hc: '8', dm: '4' });
        });

        it('leaves out the cores and the memory of a browser that has neither, as Safari 15', async () => {
            // Gone from the browser altogether, not merely empty; put back after the test.
            override(Navigator.prototype, 'hardwareConcurrency', undefined);
            delete Navigator.prototype.hardwareConcurrency;
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(3_000);

            expect('hardwareConcurrency' in navigator).toBe(false);
            expect(presence()[0]).not.toHaveProperty('hc');
            expect(presence()[0]).not.toHaveProperty('dm');
        });

        it('says when WebDriver drives it', async () => {
            override(navigator, 'webdriver', true);
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0].wd).toBe('1');
        });

        it.each([
            ['Google SwiftShader', 'software'],
            ['ANGLE (Apple, Apple M2, OpenGL 4.1)', 'hw'],
        ])('names graphics drawn by %s as %s, never the renderer itself', async (renderer, kind) => {
            const loseContext = vi.fn();
            vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({
                RENDERER: 1,
                getExtension: (name) => (name === 'WEBGL_lose_context' ? { loseContext } : { UNMASKED_RENDERER_WEBGL: 2 }),
                getParameter: () => renderer,
            });
            measured();
            await load('traffic');

            await vi.advanceTimersByTimeAsync(3_000);

            expect(presence()[0].gl).toBe(kind);
            expect(loseContext).toHaveBeenCalled();
        });

        describe('a page a wire:navigate move brings in', () => {
            it('has the page before report what it had, and is measured on its own', async () => {
                arrive('arrival-1');
                measured();
                entries.navigation = [navigation({ loadEventEnd: 900 })];
                await load('traffic');
                await vi.advanceTimersByTimeAsync(1_000);

                document.querySelector('meta[name="rg-arrival"]').remove();
                arrive('arrival-2');
                document.dispatchEvent(new Event('livewire:navigated'));
                await settle();
                expect(presence().map(({ arrival }) => arrival)).toEqual(['arrival-1']);

                await vi.advanceTimersByTimeAsync(3_000);
                const next = presence().at(-1);
                expect(next.arrival).toBe('arrival-2');
                // It loaded no document of its own.
                expect(next).not.toHaveProperty('tload');
                expect(next).not.toHaveProperty('ttfb');
                expect(next.visms).toBe('3000');
            });

            it('leaves the timers of the page before reporting nothing', async () => {
                arrive('arrival-1');
                measured();
                await load('traffic');

                document.querySelector('meta[name="rg-arrival"]').remove();
                arrive('arrival-2');
                document.dispatchEvent(new Event('livewire:navigated'));
                await vi.advanceTimersByTimeAsync(20_000);

                expect(presence().filter(({ arrival }) => arrival === 'arrival-1')).toHaveLength(1);
            });

            it('measures the first page once, though Livewire tells of it beside the page itself', async () => {
                arrive();
                measured();
                await load('traffic');

                document.dispatchEvent(new Event('livewire:navigated'));
                await vi.advanceTimersByTimeAsync(3_000);

                expect(presence()).toHaveLength(1);
            });

            it('measures a game page, whose player took the token, by its address', async () => {
                measured();
                await load('traffic');

                await vi.advanceTimersByTimeAsync(3_000);

                expect(presence()[0]).not.toHaveProperty('arrival');
            });
        });
    });

    describe('how fast the page came', () => {
        const report = async () => {
            await vi.advanceTimersByTimeAsync(3_000);

            return presence().at(-1);
        };

        it('says the first byte and what it was made of', async () => {
            measured();
            entries.navigation = [navigation()];
            await load('traffic');

            expect(await report()).toMatchObject({ ttfb: '285', ndns: '20', ncon: '50', ntls: '35', nwait: '200', nsrv: '120', nproto: 'h2' });
        });

        it.each([
            ['h3-29', 'h3'],
            ['h3', 'h3'],
            ['http/1.0', 'h1'],
            ['http/1.1', 'h1'],
        ])('names the protocol %s as %s', async (name, protocol) => {
            measured();
            entries.navigation = [navigation({ nextHopProtocol: name })];
            await load('traffic');

            expect((await report()).nproto).toBe(protocol);
        });

        it('leaves out what the browser does not tell: an unknown protocol, encryption over plain HTTP', async () => {
            measured();
            entries.navigation = [navigation({ nextHopProtocol: '', secureConnectionStart: 0, serverTiming: [] })];
            await load('traffic');

            const fields = await report();

            expect(fields).not.toHaveProperty('nproto');
            expect(fields).not.toHaveProperty('ntls');
            expect(fields).not.toHaveProperty('nsrv');
            expect(fields.ncon).toBe('50');
        });

        it('tells no parts of a page the browser loaded ahead, counting from when it was shown', async () => {
            measured();
            entries.navigation = [navigation({ activationStart: 200 })];
            await load('traffic');

            const fields = await report();

            expect(fields.ttfb).toBe('85');
            expect(fields).not.toHaveProperty('ndns');
            expect(fields).not.toHaveProperty('nwait');
        });

        it('tells no parts of a page the browser took from its own cache', async () => {
            measured();
            entries.navigation = [navigation({ transferSize: 0 })];
            await load('traffic');

            expect(await report()).not.toHaveProperty('nwait');
        });

        it('says how long the window’s first page took to load, once it has', async () => {
            measured();
            entries.navigation = [navigation({ loadEventEnd: 0 })];
            await load('traffic');
            expect(await report()).not.toHaveProperty('tload');

            entries.navigation = [navigation({ loadEventEnd: 1_234.6 })];
            turn('hidden');

            expect(beacons()[0].tload).toBe('1235');
        });

        it('says the first paint, unless it came after the page was first hidden', async () => {
            measured();
            entries.names['first-contentful-paint'] = [{ startTime: 400 }];
            await load('traffic');

            expect((await report()).fcp).toBe('400');
        });

        it('leaves out a paint after the page was first hidden: it says how long until the visitor came back to it', async () => {
            measured();
            await load('traffic');
            turn('hidden');
            await vi.advanceTimersByTimeAsync(2_000);
            turn('visible');

            entries.names['first-contentful-paint'] = [{ startTime: 1_500 }];
            observed('largest-contentful-paint', [{ startTime: 1_600, element: html('<img>'), url: '' }]);
            await vi.advanceTimersByTimeAsync(3_000);

            const fields = presence().at(-1);
            expect(fields).not.toHaveProperty('fcp');
            expect(fields).not.toHaveProperty('lcp');
        });

        it('knows from the browser’s history a page hidden before the script ran', async () => {
            measured();
            entries['visibility-state'] = [{ name: 'visible', startTime: 0 }, { name: 'hidden', startTime: 300 }, { name: 'visible', startTime: 2_000 }];
            entries.names['first-contentful-paint'] = [{ startTime: 1_000 }];
            await load('traffic');

            expect(await report()).not.toHaveProperty('fcp');
        });

        it('takes every paint of a page hidden from the start, when no history says otherwise, for one after it', async () => {
            measured();
            setVisibility('hidden', { tell: false });
            entries.names['first-contentful-paint'] = [{ startTime: 10 }];
            await load('traffic');

            await vi.advanceTimersByTimeAsync(15_000);

            expect(presence()[0]).not.toHaveProperty('fcp');
        });

        it.each([
            ['a picture from the media host', '<img>', 'https://media.example/p/1.jpg', 'image', 'media'],
            ['a video from the static host', '<video></video>', 'https://static.example/v.mp4', 'video', 'static'],
            ['a background from the site', '<div></div>', 'http://localhost:3000/bg.png', 'background', 'site'],
            ['a background from elsewhere', '<div></div>', 'https://cdn.elsewhere.example/bg.png', 'background', 'other'],
        ])('names the largest paint: %s', async (_, markup, url, kind, from) => {
            measured();
            await load('traffic');

            observed('largest-contentful-paint', [{ startTime: 900, element: html(markup), url }]);

            expect(await report()).toMatchObject({ lcp: '900', lcpel: kind, lcpfrom: from });
        });

        it('names text for a largest paint with no file', async () => {
            measured();
            await load('traffic');

            observed('largest-contentful-paint', [{ startTime: 700, element: html('<h1>Hi</h1>'), url: '' }]);

            const fields = await report();
            expect(fields.lcpel).toBe('text');
            expect(fields).not.toHaveProperty('lcpfrom');
        });

        it('says when the largest paint’s file began and finished, and its host’s part where it lets the browser say', async () => {
            measured();
            const url = 'https://media.example/p/1.jpg';
            entries.names[url] = [{ startTime: 300, responseEnd: 800, responseStart: 600, requestStart: 450, connectEnd: 420, domainLookupStart: 320, transferSize: 0, decodedBodySize: 9_000 }];
            await load('traffic');

            observed('largest-contentful-paint', [{ startTime: 900, element: html('<img>'), url }]);

            expect(await report()).toMatchObject({ lcps: '300', lcpe: '800', lcpconn: '100', lcpwait: '150', lcpcache: 'browser' });
        });

        it('says only when the file began and finished where its host does not let the browser say more', async () => {
            measured();
            const url = 'https://cdn.elsewhere.example/p.jpg';
            entries.names[url] = [{ startTime: 300, responseEnd: 800, responseStart: 0 }];
            await load('traffic');

            observed('largest-contentful-paint', [{ startTime: 900, element: html('<img>'), url }]);

            const fields = await report();
            expect(fields).toMatchObject({ lcps: '300', lcpe: '800' });
            expect(fields).not.toHaveProperty('lcpcache');
        });

        it('takes the latest largest paint', async () => {
            measured();
            await load('traffic');

            observed('largest-contentful-paint', [{ startTime: 900, element: html('<img>'), url: '' }, { startTime: 400, element: html('<p></p>'), url: '' }]);

            expect((await report()).lcp).toBe('900');
        });
    });

    describe('how fast the page answered input', () => {
        const report = async () => {
            await vi.advanceTimersByTimeAsync(3_000);

            return presence().at(-1);
        };

        it('says its slowest response and its three parts, on which element', async () => {
            measured();
            await load('traffic');
            const button = html('<div data-testid="vote-panel"><button>Hot</button></div>').querySelector('button');

            observed('event', [interaction({ interactionId: 7, duration: 80 }), interaction({ interactionId: 14, duration: 240, startTime: 2_000, processingStart: 2_050, processingEnd: 2_200, target: button })]);

            expect(await report()).toMatchObject({ inp: '240', inpwait: '50', inprun: '150', inpdraw: '40', inpel: 'button vote-panel', inpkind: 'pointer' });
        });

        it('names a key’s response as a key’s', async () => {
            measured();
            await load('traffic');

            observed('event', [interaction({ name: 'keydown', target: html('<input>') })]);

            expect(await report()).toMatchObject({ inpkind: 'key', inpel: 'input' });
        });

        it('leaves out one in fifty, as Chrome does: a page used a hundred times leaves its two longest out', async () => {
            override(performance, 'interactionCount', 0);
            measured();
            await load('traffic');

            observed('event', [300, 250, 200, 150].map((duration, index) => interaction({ interactionId: (index + 1) * 7, duration, startTime: index * 500 })));
            override(performance, 'interactionCount', 100);

            expect((await report()).inp).toBe('200');
        });

        it('counts the uses from the interactions’ ids where the browser gives no count', async () => {
            measured();
            await load('traffic');

            // Ids seven apart, from 7 to 357: fifty uses.
            observed('event', [interaction({ interactionId: 7, duration: 300 }), interaction({ interactionId: 357, duration: 200, startTime: 5_000 })]);

            expect((await report()).inp).toBe('200');
        });

        it('takes the events of one press drawn in the same frame together', async () => {
            measured();
            await load('traffic');

            observed('event', [
                interaction({ name: 'pointerup', duration: 100, startTime: 1_000, processingStart: 1_020, processingEnd: 1_040 }),
                // Drawn 4 ms after the pointerup's frame: the same one.
                interaction({ name: 'click', duration: 98, startTime: 1_006, processingStart: 1_040, processingEnd: 1_080 }),
            ]);

            expect(await report()).toMatchObject({ inp: '100', inpwait: '20', inprun: '60', inpdraw: '20' });
        });

        it('counts the click that made a move for neither page', async () => {
            arrive('arrival-1');
            measured();
            await load('traffic');
            await vi.advanceTimersByTimeAsync(1_000);
            document.querySelector('meta[name="rg-arrival"]').remove();
            arrive('arrival-2');
            document.dispatchEvent(new Event('livewire:navigated'));

            observed('event', [interaction({ startTime: 900, duration: 400 })]);

            expect(await report()).not.toHaveProperty('inp');
        });

        it('takes what the browser has not handed over yet as it reports', async () => {
            measured();
            await load('traffic');

            waiting('event', [interaction({ duration: 180 })]);
            turn('hidden');

            expect(beacons()[0].inp).toBe('180');
        });

        it('asks the browser for responses of 16 ms and up, and what came before the script', async () => {
            measured();
            await load('traffic');

            expect(observers.map((observer) => observer.options)).toEqual([
                { type: 'largest-contentful-paint', buffered: true },
                { type: 'event', buffered: true, durationThreshold: 16 },
            ]);
        });

        it('measures nothing where the browser cannot observe it', async () => {
            vi.stubGlobal('PerformanceObserver', undefined);
            measured();
            await load('traffic');

            expect(await report()).not.toHaveProperty('inp');
        });
    });
});
