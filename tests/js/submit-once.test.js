import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load } from './support.js';

const submit = (form, init = {}) => {
    const event = new Event('submit', { bubbles: true, cancelable: true, ...init });
    form.dispatchEvent(event);

    return event;
};

describe('submit-once', () => {
    let module;
    let form;

    beforeEach(async () => {
        vi.useFakeTimers();
        module = await load('submit-once');
        form = html('<form data-submit-once id="link"><button type="submit">Email me a link</button></form>');
    });

    it('marks the form busy as its first press goes', () => {
        const event = submit(form);

        expect(event.defaultPrevented).toBe(false);
        expect(form.getAttribute('aria-busy')).toBe('true');
    });

    it('takes no second press while the first is on its way', () => {
        submit(form);

        expect(submit(form).defaultPrevented).toBe(true);
    });

    it('marks a button that sends the form from elsewhere on the page, and not the ones inside it', () => {
        const outside = html('<button type="submit" form="link">Send</button>');
        const inside = form.querySelector('button');

        submit(form);

        expect(outside.getAttribute('aria-busy')).toBe('true');
        expect(inside.hasAttribute('aria-busy')).toBe(false);
    });

    it('works again by itself after ten seconds', () => {
        submit(form);
        vi.advanceTimersByTime(9_999);
        expect(form.getAttribute('aria-busy')).toBe('true');

        vi.advanceTimersByTime(1);

        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(submit(form).defaultPrevented).toBe(false);
    });

    it('leaves alone a form without the mark', () => {
        const plain = html('<form><button>Go</button></form>');

        submit(plain);

        expect(submit(plain).defaultPrevented).toBe(false);
        expect(plain.hasAttribute('aria-busy')).toBe(false);
    });

    it('leaves alone a form a script of the page answers itself', () => {
        form.addEventListener('submit', (event) => event.preventDefault(), { capture: true });

        submit(form);

        expect(form.hasAttribute('aria-busy')).toBe(false);
    });

    it('is let go of by the script that answered, with its buttons', () => {
        const outside = html('<button type="submit" form="link">Send</button>');
        submit(form);

        module.letGo(form);

        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(outside.hasAttribute('aria-busy')).toBe(false);
    });

    it('does not let an earlier press end a later one once it was let go of', () => {
        submit(form);
        vi.advanceTimersByTime(6_000);
        module.letGo(form);
        submit(form);

        vi.advanceTimersByTime(6_000);

        expect(form.getAttribute('aria-busy')).toBe('true');
    });

    it('works again on a page the browser brings back as it was left', () => {
        submit(form);

        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));

        expect(form.hasAttribute('aria-busy')).toBe(false);
    });

    it('stays busy on a page shown for the first time', () => {
        submit(form);

        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: false }));

        expect(form.getAttribute('aria-busy')).toBe('true');
    });

    it('works again on a page wire:navigate brings back', () => {
        submit(form);

        document.dispatchEvent(new Event('livewire:navigated'));

        expect(form.hasAttribute('aria-busy')).toBe(false);
    });
});
