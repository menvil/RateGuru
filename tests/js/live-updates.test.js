import { beforeEach, describe, expect, it, vi } from 'vitest';
import { formOf, html, jsonResponse, load, meta, setVisibility, settle, stubFetch } from './support.js';

// Laravel Echo as the page uses it: each connection made, with what it was given, its status and its channel.
const { connections } = vi.hoisted(() => ({ connections: [] }));

vi.mock('pusher-js', () => ({ default: class {} }));
vi.mock('laravel-echo', () => ({
    default: class {
        constructor(options) {
            this.options = options;
            this.disconnect = vi.fn();
            this.socket = `socket-${connections.length + 1}`;
            this.connector = { onConnectionChange: (callback) => (this.status = callback) };
            connections.push(this);
        }

        socketId() {
            return this.socket;
        }

        private(channel) {
            this.channel = channel;
            const chain = {
                listen: (event, callback) => {
                    this.heard = { event, callback };

                    return chain;
                },
                subscribed: (callback) => {
                    this.subscribed = callback;

                    return chain;
                },
            };

            return chain;
        }

        // Asks the site whether this connection may listen on the channel, as Pusher asks.
        authorize() {
            return new Promise((resolve) => this.options.channelAuthorization.customHandler(
                { channelName: `private-${this.channel}`, socketId: this.socket },
                (error, answer) => resolve({ error, answer }),
            ));
        }
    },
}));

const SETTINGS = {
    channel: 'App.Models.User.1',
    key: 'reverb-key',
    address: null,
    path: '/live',
    authorize: '/broadcasting/auth',
    unread: '/notices/unread',
    spread: 2,
    look_every: 300,
    check_every: 60,
    late_after: 10,
    again_after: 30,
    leave_after: 120,
    answer_within: 10,
};

const settingsFor = (overrides = {}) => meta('rg-live-updates', JSON.stringify({ ...SETTINGS, ...overrides }));

const unreadAsked = (fetch) => fetch.mock.calls.filter(([url]) => url === SETTINGS.unread);

describe('live-updates', () => {
    let module;
    let told;

    beforeEach(async () => {
        vi.useFakeTimers();
        vi.spyOn(Math, 'random').mockReturnValue(0);
        connections.length = 0;
        module = await load('live-updates');
        told = [];
        window.addEventListener('rg-unread-notices', (event) => told.push(event.detail));
    });

    describe('connecting', () => {
        it('connects a signed-in member’s page to the site’s own address by default', () => {
            settingsFor();

            module.pageIn();

            expect(connections).toHaveLength(1);
            expect(connections[0].options).toMatchObject({
                broadcaster: 'reverb',
                key: 'reverb-key',
                wsHost: 'localhost',
                wsPort: 3000,
                wssPort: 3000,
                wsPath: '/live',
                forceTLS: false,
                enabledTransports: ['ws', 'wss'],
            });
            expect(connections[0].channel).toBe('App.Models.User.1');
        });

        it('connects to an address of its own, securely', () => {
            settingsFor({ address: 'https://live.example/reverb/' });

            module.pageIn();

            expect(connections[0].options).toMatchObject({ wsHost: 'live.example', wsPort: 443, wsPath: '/reverb', forceTLS: true });
        });

        it('connects nowhere on a page that names no settings', () => {
            module.pageIn();

            expect(connections).toEqual([]);
        });

        it('waits until somebody looks at the page', () => {
            settingsFor();
            setVisibility('hidden', { tell: false });

            module.pageIn();
            expect(connections).toEqual([]);

            setVisibility('visible');
            expect(connections).toHaveLength(1);
        });

        it('keeps the connection for the same member’s next page', () => {
            settingsFor();
            module.pageIn();

            module.pageIn();

            expect(connections).toHaveLength(1);
        });

        it('lets it go, and connects again, for another member’s page', () => {
            settingsFor();
            module.pageIn();
            document.querySelector('meta[name="rg-live-updates"]').remove();
            settingsFor({ channel: 'App.Models.User.2' });

            module.pageIn();

            expect(connections[0].disconnect).toHaveBeenCalled();
            expect(connections).toHaveLength(2);
            expect(connections[1].channel).toBe('App.Models.User.2');
        });

        it('lets it go on a page signed out', () => {
            settingsFor();
            module.pageIn();
            document.querySelector('meta[name="rg-live-updates"]').remove();

            module.pageIn();

            expect(connections[0].disconnect).toHaveBeenCalled();
            expect(connections).toHaveLength(1);
        });
    });

    describe('listening', () => {
        it('asks once subscribed what happened until now, and makes sure now and then', async () => {
            settingsFor();
            const fetch = stubFetch({ channel: SETTINGS.channel, unread: 3, at: 100, newest: 9 });
            module.pageIn();

            connections[0].subscribed();
            await settle();

            expect(unreadAsked(fetch)).toHaveLength(1);
            expect(told).toEqual([{ unread: 3, at: 100, newest: 9, older: false }]);

            await vi.advanceTimersByTimeAsync(300_000);
            expect(unreadAsked(fetch)).toHaveLength(2);
        });

        it('tells the bell of a new notice the moment the site does', () => {
            settingsFor();
            module.pageIn();

            connections[0].heard.callback({ unread: 4, at: 200, newest: 12 });

            expect(connections[0].heard.event).toBe('.unread-notices');
            expect(told).toEqual([{ unread: 4, at: 200, newest: 12, older: false }]);
        });

        it('keeps a later count than one counted before it', () => {
            settingsFor();
            module.pageIn();

            connections[0].heard.callback({ unread: 4, at: 200, newest: 12 });
            connections[0].heard.callback({ unread: 2, at: 150, newest: 10 });

            expect(told).toHaveLength(1);
        });

        it('asks for nothing more once another member has signed in on this browser', async () => {
            settingsFor();
            const fetch = stubFetch({ channel: 'App.Models.User.9', unread: 1, at: 1 });
            module.pageIn();

            connections[0].subscribed();
            await settle();
            await vi.advanceTimersByTimeAsync(600_000);

            expect(told).toEqual([]);
            expect(connections[0].disconnect).toHaveBeenCalled();
            expect(unreadAsked(fetch)).toHaveLength(1);
        });

        it.each([401, 403, 404])('asks for nothing more after a %s', async (status) => {
            settingsFor();
            const fetch = stubFetch(jsonResponse({}, { status }));
            module.pageIn();

            connections[0].subscribed();
            await settle();
            await vi.advanceTimersByTimeAsync(600_000);

            expect(unreadAsked(fetch)).toHaveLength(1);
            expect(connections[0].disconnect).toHaveBeenCalled();
        });

        it('goes on after an answer that never came', async () => {
            settingsFor();
            const fetch = stubFetch(new TypeError('offline'));
            module.pageIn();

            connections[0].subscribed();
            await settle();
            await vi.advanceTimersByTimeAsync(300_000);

            expect(unreadAsked(fetch)).toHaveLength(2);
            expect(told).toEqual([]);
        });

        it('asks the moment somebody looks again at a page that was hidden when it was to ask', async () => {
            settingsFor();
            const fetch = stubFetch({ channel: SETTINGS.channel, unread: 1, at: 5 });
            module.pageIn();
            setVisibility('hidden');

            connections[0].subscribed();
            await settle();
            expect(unreadAsked(fetch)).toHaveLength(0);

            setVisibility('visible');
            await settle();
            expect(unreadAsked(fetch)).toHaveLength(1);
        });
    });

    describe('without a connection', () => {
        it('asks by itself, each page at a time of its own, while the connection is not there', async () => {
            settingsFor();
            const fetch = stubFetch({ channel: SETTINGS.channel, unread: 0, at: 1 });
            module.pageIn();

            connections[0].status('unavailable');
            await vi.advanceTimersByTimeAsync(9_999);
            expect(unreadAsked(fetch)).toHaveLength(0);

            await vi.advanceTimersByTimeAsync(1);
            expect(unreadAsked(fetch)).toHaveLength(1);

            await vi.advanceTimersByTimeAsync(60_000);
            expect(unreadAsked(fetch)).toHaveLength(2);
        });

        it('keeps asking by itself until the channel is there, not just the connection', async () => {
            settingsFor();
            const fetch = stubFetch({ channel: SETTINGS.channel, unread: 0, at: 1 });
            module.pageIn();

            connections[0].status('connected');
            await vi.advanceTimersByTimeAsync(10_000);
            expect(unreadAsked(fetch)).toHaveLength(1);

            // Told from here on: it makes sure now and then, no longer every minute.
            connections[0].subscribed();
            await settle();
            await vi.advanceTimersByTimeAsync(120_000);
            expect(unreadAsked(fetch)).toHaveLength(2);
        });

        it('tries once more later when the service closes the door', async () => {
            settingsFor();
            stubFetch({ channel: SETTINGS.channel, unread: 0, at: 1 });
            module.pageIn();

            connections[0].status('disconnected');
            expect(connections[0].disconnect).toHaveBeenCalled();

            await vi.advanceTimersByTimeAsync(30_000);
            expect(connections).toHaveLength(2);
        });

        it('takes no notice of a connection it has let go', async () => {
            settingsFor();
            const fetch = stubFetch({ channel: SETTINGS.channel, unread: 0, at: 1 });
            module.pageIn();
            const first = connections[0];
            first.status('disconnected');

            // Its channel answering late starts no checks of its own.
            first.subscribed();
            await settle();
            await vi.advanceTimersByTimeAsync(9_999);

            expect(unreadAsked(fetch)).toHaveLength(0);
            expect(connections).toHaveLength(1);

            // The page's own checks, from when the door closed.
            await vi.advanceTimersByTimeAsync(1);
            expect(unreadAsked(fetch)).toHaveLength(1);

            // Nor does it put off the next try by closing again.
            await vi.advanceTimersByTimeAsync(10_000);
            first.status('disconnected');
            await vi.advanceTimersByTimeAsync(10_000);
            expect(connections).toHaveLength(2);
        });
    });

    describe('asking to listen', () => {
        it('asks the site for the channel on behalf of the connection', async () => {
            settingsFor();
            const fetch = stubFetch({ auth: 'signed' });
            module.pageIn();

            const asked = connections[0].authorize();
            await vi.advanceTimersByTimeAsync(0);

            await expect(asked).resolves.toEqual({ error: null, answer: { auth: 'signed' } });
            const [url, init] = fetch.mock.calls[0];
            expect(url).toBe('/broadcasting/auth');
            expect(init.method).toBe('POST');
            expect(formOf(init)).toEqual({ channel_name: 'private-App.Models.User.1', socket_id: 'socket-1' });
        });

        it('goes on by its own checks when the site refuses, and tries again later', async () => {
            settingsFor();
            stubFetch(jsonResponse({}, { status: 500 }));
            module.pageIn();

            connections[0].authorize();
            await vi.advanceTimersByTimeAsync(0);
            await settle();

            expect(connections[0].disconnect).toHaveBeenCalled();
            await vi.advanceTimersByTimeAsync(30_000);
            expect(connections).toHaveLength(2);
        });

        it('asks nothing for a connection dropped meanwhile', async () => {
            settingsFor();
            const fetch = stubFetch({ auth: 'signed' });
            module.pageIn();
            const first = connections[0];
            first.status('disconnected');

            first.authorize();
            await vi.advanceTimersByTimeAsync(0);

            expect(fetch).not.toHaveBeenCalled();
        });
    });

    describe('a page nobody looks at', () => {
        it('lets its connection go after a while, and connects again when looked at', async () => {
            settingsFor();
            module.pageIn();

            setVisibility('hidden');
            await vi.advanceTimersByTimeAsync(119_999);
            expect(connections[0].disconnect).not.toHaveBeenCalled();
            await vi.advanceTimersByTimeAsync(1);
            expect(connections[0].disconnect).toHaveBeenCalled();

            setVisibility('visible');
            expect(connections).toHaveLength(2);
        });

        it('keeps it when looked at again in time', async () => {
            settingsFor();
            module.pageIn();

            setVisibility('hidden');
            await vi.advanceTimersByTimeAsync(60_000);
            setVisibility('visible');
            await vi.advanceTimersByTimeAsync(120_000);

            expect(connections[0].disconnect).not.toHaveBeenCalled();
        });

        it('lets it go on the way out, for the browser to keep the page, and takes it up again if it comes back', () => {
            settingsFor();
            module.pageIn();

            window.dispatchEvent(new PageTransitionEvent('pagehide'));
            expect(connections[0].disconnect).toHaveBeenCalled();

            window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
            expect(connections).toHaveLength(2);
        });

        it('connects nothing more for a page shown for the first time', () => {
            settingsFor();
            module.pageIn();

            window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: false }));

            expect(connections).toHaveLength(1);
        });
    });

    describe('the bell drawn with the page', () => {
        it('takes the count a page drew later than the one known', () => {
            settingsFor();
            html('<button data-counted-at="300" data-unread="7"></button>');
            module.pageIn();

            connections[0].heard.callback({ unread: 2, at: 250, newest: 1 });

            expect(told).toEqual([]);
        });

        it('draws the count known again on a page drawn before it was counted', async () => {
            settingsFor();
            module.pageIn();
            connections[0].heard.callback({ unread: 5, at: 400, newest: 3 });
            html('<button data-counted-at="350" data-unread="1"></button>');

            module.pageIn();
            await vi.advanceTimersByTimeAsync(0);

            expect(told.at(-1)).toEqual({ unread: 5, at: 400, newest: undefined, older: true });
        });

        it('starts the count over for another member', async () => {
            settingsFor();
            module.pageIn();
            connections[0].heard.callback({ unread: 5, at: 400, newest: 3 });
            document.querySelector('meta[name="rg-live-updates"]').remove();
            settingsFor({ channel: 'App.Models.User.2' });

            module.pageIn();
            await vi.advanceTimersByTimeAsync(0);

            expect(told).toHaveLength(1);
        });
    });
});
