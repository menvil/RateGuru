import { describe, expect, it, vi } from 'vitest';
import { keyBytes, pushDevice, sameKey } from '../../../resources/js/admin/push-device.js';
import { component, keyBuffer, override, pushBrowser, subscriptionWith } from '../support.js';

// The site's public key as Growth → Notifications passes it (base64url): the bytes 1, 2, 3.
const PUBLIC_KEY = 'AQID';

const device = () => {
    const $wire = { subscribeBrowser: vi.fn(async () => undefined) };

    return { data: component(pushDevice(PUBLIC_KEY), { $wire }), $wire };
};

describe('subscribing this browser from Growth → Notifications', () => {
    describe('the site’s key', () => {
        it('is read from base64url, padded as base64 wants it', () => {
            expect([...keyBytes('AQID')]).toEqual([1, 2, 3]);
            expect([...keyBytes('-_8')]).toEqual([251, 255]);
        });

        it('is the subscription’s own only byte for byte', () => {
            const key = keyBytes('AQID');

            expect(sameKey(keyBuffer([1, 2, 3]), key)).toBe(true);
            expect(sameKey(keyBuffer([1, 2, 4]), key)).toBe(false);
            expect(sameKey(keyBuffer([1, 2]), key)).toBe(false);
            expect(sameKey(null, key)).toBe(false);
        });
    });

    it('tells a browser that cannot get notifications what to do instead', async () => {
        const { data, $wire } = device();

        await data.subscribe();

        expect(data.message).toBe('This browser can’t receive notifications. On iPhone, add the site to the Home Screen and open it from there.');
        expect($wire.subscribeBrowser).not.toHaveBeenCalled();
    });

    it('tells one without push the same', async () => {
        pushBrowser();
        vi.stubGlobal('PushManager', undefined);
        delete window.PushManager;
        const { data } = device();

        await data.subscribe();

        expect(data.message).toMatch(/^This browser can’t receive notifications/);
    });

    it.each([
        ['blocked', 'denied', 'Notifications are blocked for this site. Allow them in the browser’s site settings, then try again.'],
        ['not answered', 'default', 'The browser asked nothing or you closed it. Try again.'],
    ])('says what to do when the browser’s question is %s', async (_, answer, message) => {
        const { serviceWorker } = pushBrowser({ permission: 'default', answer });
        const { data } = device();

        await data.subscribe();

        expect([data.message, data.busy]).toEqual([message, false]);
        expect(serviceWorker.register).not.toHaveBeenCalled();
    });

    it('subscribes with the site’s key and hands the subscription to the page, waiting meanwhile', async () => {
        const { serviceWorker, pushManager, notification } = pushBrowser({ permission: 'default' });
        const { data, $wire } = device();

        const subscribing = data.subscribe();
        expect(data.busy).toBe(true);
        await subscribing;

        expect(notification.requestPermission).toHaveBeenCalled();
        expect(serviceWorker.register).toHaveBeenCalledWith('/sw.js', { scope: '/' });
        expect(pushManager.subscribe).toHaveBeenCalledWith({ userVisibleOnly: true, applicationServerKey: keyBytes(PUBLIC_KEY) });
        expect($wire.subscribeBrowser).toHaveBeenCalledWith(subscriptionWith().toJSON(), Intl.DateTimeFormat().resolvedOptions().timeZone, false, PUBLIC_KEY);
        expect([data.busy, data.message]).toEqual([false, '']);
    });

    it('keeps a subscription made with this key', async () => {
        const existing = subscriptionWith([1, 2, 3]);
        const { pushManager } = pushBrowser({ subscription: existing });
        const { data, $wire } = device();

        await data.subscribe();

        expect(existing.unsubscribe).not.toHaveBeenCalled();
        expect(pushManager.subscribe).not.toHaveBeenCalled();
        expect($wire.subscribeBrowser).toHaveBeenCalledWith(existing.toJSON(), expect.anything(), false, PUBLIC_KEY);
    });

    it('drops a subscription made with a key since replaced and makes it again', async () => {
        const old = subscriptionWith([9, 9, 9]);
        const { pushManager } = pushBrowser({ subscription: old });
        const { data } = device();

        await data.subscribe();

        expect(old.unsubscribe).toHaveBeenCalled();
        expect(pushManager.subscribe).toHaveBeenCalled();
    });

    it('says it is an installed app when opened as one, on iPhone too', async () => {
        pushBrowser({ standalone: true });
        const first = device();
        await first.data.subscribe();
        expect(first.$wire.subscribeBrowser.mock.calls[0][2]).toBe(true);

        pushBrowser();
        override(navigator, 'standalone', true);
        const second = device();
        await second.data.subscribe();
        expect(second.$wire.subscribeBrowser.mock.calls[0][2]).toBe(true);
    });

    it('says what went wrong when the browser cannot subscribe', async () => {
        const { serviceWorker } = pushBrowser();
        serviceWorker.register.mockRejectedValueOnce(new Error('no service worker here'));
        const { data } = device();

        await data.subscribe();

        expect([data.message, data.busy]).toEqual(['The browser couldn’t subscribe: no service worker here', false]);
    });

    it('says the error is unknown when it names nothing', async () => {
        pushBrowser();
        const { data, $wire } = device();
        $wire.subscribeBrowser.mockRejectedValueOnce(null);

        await data.subscribe();

        expect(data.message).toBe('The browser couldn’t subscribe: unknown error');
    });
});
