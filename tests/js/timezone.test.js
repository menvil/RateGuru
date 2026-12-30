import { beforeEach, describe, expect, it, vi } from 'vitest';
import { formOf, load, meta, settle, stubFetch } from './support.js';

const zoneIs = (zone) => vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone: zone });

const pageIn = () => document.dispatchEvent(new Event('livewire:navigated'));

describe('timezone', () => {
    beforeEach(async () => {
        await load('timezone');
        meta('csrf-token', 'token-1');
    });

    it("tells the site the browser's zone where it differs from the one kept for the member", () => {
        meta('rg-timezone', 'Europe/London');
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch({});

        pageIn();

        expect(fetch).toHaveBeenCalledTimes(1);
        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe('/account/timezone');
        expect(init.method).toBe('POST');
        expect(init.headers['X-CSRF-TOKEN']).toBe('token-1');
        expect(formOf(init)).toEqual({ timezone: 'Asia/Kolkata' });
    });

    it('says nothing when the zone kept is the browser’s', () => {
        meta('rg-timezone', 'Asia/Kolkata');
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch({});

        pageIn();

        expect(fetch).not.toHaveBeenCalled();
    });

    it('says nothing to a guest, whose page keeps no zone', () => {
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch({});

        pageIn();

        expect(fetch).not.toHaveBeenCalled();
    });

    it('sends a zone once while it is on its way, however many pages come meanwhile', () => {
        meta('rg-timezone', 'Europe/London');
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch(() => new Promise(() => {}));

        pageIn();
        pageIn();
        pageIn();

        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('sends it again from a later page that still differs once the first request is done', async () => {
        meta('rg-timezone', 'Europe/London');
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch({});

        pageIn();
        await settle();
        pageIn();

        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('sends it again after a request that failed', async () => {
        meta('rg-timezone', 'Europe/London');
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch(new TypeError('offline'));

        pageIn();
        await settle();
        pageIn();

        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('sends the new zone at once when the browser moved to another while one was on its way', () => {
        meta('rg-timezone', 'Europe/London');
        const zone = zoneIs('Asia/Kolkata');
        const fetch = stubFetch(() => new Promise(() => {}));

        pageIn();
        zone.mockReturnValue({ timeZone: 'Asia/Dubai' });
        pageIn();

        expect(fetch.mock.calls.map(([, init]) => formOf(init).timezone)).toEqual(['Asia/Kolkata', 'Asia/Dubai']);
    });

    it('stays out of the way of a browser that cannot name its zone', () => {
        meta('rg-timezone', 'Europe/London');
        vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockImplementation(() => {
            throw new RangeError('no zone');
        });
        const fetch = stubFetch({});

        expect(() => pageIn()).not.toThrow();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('stays out of the way where fetch itself throws, and tries again on the next page', () => {
        meta('rg-timezone', 'Europe/London');
        zoneIs('Asia/Kolkata');
        const fetch = vi.fn(() => {
            throw new TypeError('blocked');
        });
        vi.stubGlobal('fetch', fetch);

        expect(() => pageIn()).not.toThrow();
        pageIn();

        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('tells it as the first page is parsed', () => {
        meta('rg-timezone', 'Europe/London');
        zoneIs('Asia/Kolkata');
        const fetch = stubFetch({});

        document.dispatchEvent(new Event('DOMContentLoaded'));

        expect(fetch).toHaveBeenCalledTimes(1);
    });
});
