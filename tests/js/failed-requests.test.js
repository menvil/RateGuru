import { beforeEach, describe, expect, it, vi } from 'vitest';
import { load, meta, recordNavigations, settle } from './support.js';

const texts = { expired: 'This page has expired. Reload it?', limited: 'Too many requests.', unavailable: 'Back soon.', failed: 'Something went wrong.' };

// Livewire's interceptRequest as the script uses it: a failed request handed to the error callback it registers.
const stubLivewire = () => {
    let interceptor = null;
    window.Livewire = { interceptRequest: (callback) => (interceptor = callback) };

    return (response) => {
        const preventDefault = vi.fn();

        interceptor({ onError: (callback) => callback({ response, preventDefault }) });

        return preventDefault;
    };
};

describe('failed-requests', () => {
    let fail;
    let module;
    let toasts;

    beforeEach(async () => {
        fail = stubLivewire();
        module = await load('failed-requests');
        toasts = [];
        window.addEventListener('toast', (event) => toasts.push(event.detail.message));
    });

    it.each([
        [429, texts.limited],
        [503, texts.unavailable],
        [500, texts.failed],
        [404, texts.failed],
    ])('says a %s in a toast, in the visitor’s language, and keeps Livewire’s own dialog away', async (status, text) => {
        meta('rg-failed-request', JSON.stringify(texts));

        const preventDefault = fail({ status });
        await settle();

        expect(preventDefault).toHaveBeenCalled();
        expect(toasts).toEqual([text]);
    });

    it('asks once to reload a page left open past its session, however many requests fail, and stays when told no', async () => {
        meta('rg-failed-request', JSON.stringify(texts));
        const navigations = recordNavigations();
        const confirm = vi.fn(() => false);
        vi.stubGlobal('confirm', confirm);

        fail({ status: 419 });
        fail({ status: 419 });
        await settle();

        expect(confirm).toHaveBeenCalledTimes(1);
        expect(confirm).toHaveBeenCalledWith(texts.expired);
        expect(toasts).toEqual([]);
        expect(navigations).toEqual([]);
    });

    it('reloads the page when the visitor agrees, and only then', async () => {
        meta('rg-failed-request', JSON.stringify(texts));
        const navigations = recordNavigations();
        vi.stubGlobal('confirm', vi.fn(() => true));

        fail({ status: 419 });
        await settle();

        expect(navigations).toHaveLength(1);
    });

    it('stays out of the way of a request that was called off', async () => {
        meta('rg-failed-request', JSON.stringify(texts));

        const preventDefault = fail({ status: 500, aborted: true });
        await settle();

        expect(preventDefault).not.toHaveBeenCalled();
        expect(toasts).toEqual([]);
    });

    it('leaves the failure to Livewire where the page names no text for it, as while debugging', async () => {
        meta('rg-failed-request', JSON.stringify({ ...texts, failed: undefined }));

        const preventDefault = fail({ status: 500 });
        await settle();

        expect(preventDefault).not.toHaveBeenCalled();
        expect(toasts).toEqual([]);
    });

    it('leaves the failure to Livewire on a page that names no texts, or names them wrongly', async () => {
        meta('rg-failed-request', '{not json');

        const preventDefault = fail({ status: 429 });

        expect(preventDefault).not.toHaveBeenCalled();
    });

    it('says nothing of a failure whoever asked for it leaves untold', async () => {
        meta('rg-failed-request', JSON.stringify(texts));
        const response = { status: 503 };

        const preventDefault = fail(response);
        module.leaveUntold(response);
        await settle();

        expect(preventDefault).toHaveBeenCalled();
        expect(toasts).toEqual([]);
    });
});
