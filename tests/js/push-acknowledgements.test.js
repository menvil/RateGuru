import { describe, expect, it, vi } from 'vitest';
import { load } from './support.js';

describe('push-acknowledgements', () => {
    it('forgets the reports of the subscription and of the app being opened', async () => {
        const { forgetAcknowledgements, OPENED_KEY, SEEN_KEY } = await load('push-acknowledgements');
        localStorage.setItem(SEEN_KEY, '2026-12-30|en|abc');
        localStorage.setItem(OPENED_KEY, '2026-12-30');
        localStorage.setItem('rg.push.quiet-until', '123');

        forgetAcknowledgements();

        expect(localStorage.getItem(SEEN_KEY)).toBeNull();
        expect(localStorage.getItem(OPENED_KEY)).toBeNull();
        // Only those two: the quiet days of the asking window are the person's own choice.
        expect(localStorage.getItem('rg.push.quiet-until')).toBe('123');
    });

    it('names the keys push.js keeps them under', async () => {
        const { OPENED_KEY, SEEN_KEY } = await load('push-acknowledgements');

        expect(SEEN_KEY).toBe('rg.push.seen');
        expect(OPENED_KEY).toBe('rg.app.opened');
    });

    it('goes on where the browser keeps no storage', async () => {
        const { forgetAcknowledgements } = await load('push-acknowledgements');
        vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
            throw new DOMException('Private browsing', 'SecurityError');
        });

        expect(() => forgetAcknowledgements()).not.toThrow();
    });
});
