import { beforeEach, describe, expect, it, vi } from 'vitest';
import { toastFrom, toastStack } from '../../../resources/js/admin/toast-stack.js';
import { component, html } from '../support.js';

// The page's one stack, as x-admin.ui.toast-stack draws it: toasts stay five seconds unless their event says.
function stack() {
    const root = html('<div><button>Dismiss</button></div>');

    return { data: component(toastStack({ duration: 5000 }), { $root: root }), root };
}

const messages = (data) => data.toasts.map((toast) => toast.message);

describe('the toast stack', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    describe('what a toast’s event asks for', () => {
        it('is nothing without a message', () => {
            expect(toastFrom({ message: '   ' }, 5000)).toBeNull();
            expect(toastFrom(null, 5000)).toBeNull();
        });

        it('is a success with the stack’s duration unless it says otherwise', () => {
            expect(toastFrom({ message: ' Saved ' }, 5000)).toEqual({ tone: 'success', message: 'Saved', action: null, left: 5000 });
            expect(toastFrom({ message: 'Saved', tone: 'shout', duration: 0 }, 5000)).toMatchObject({ tone: 'success', left: 5000 });
        });

        it('keeps an error or an info, and its own duration', () => {
            expect(toastFrom({ message: 'Failed', tone: 'error', duration: '8000' }, 5000)).toMatchObject({ tone: 'error', left: 8000 });
            expect(toastFrom({ message: 'Note', tone: 'info' }, 5000).tone).toBe('info');
        });

        it('has an action only with both a label and an event, its params kept', () => {
            expect(toastFrom({ message: 'Deleted', action: { label: 'Undo', event: 'rg-undo', params: { id: 4 } } }, 5000).action)
                .toEqual({ label: 'Undo', event: 'rg-undo', params: { id: 4 } });
            expect(toastFrom({ message: 'Deleted', action: { label: 'Undo', event: 'rg-undo' } }, 5000).action.params).toEqual({});
            expect(toastFrom({ message: 'Deleted', action: { label: 'Undo', event: '' } }, 5000).action).toBeNull();
            expect(toastFrom({ message: 'Deleted', action: { event: 'rg-undo' } }, 5000).action).toBeNull();
        });
    });

    describe('raising toasts', () => {
        it('shows a toast and lets it go after its duration', () => {
            const { data } = stack();

            data.push({ message: 'Saved' });
            vi.advanceTimersByTime(4999);
            expect(messages(data)).toEqual(['Saved']);

            vi.advanceTimersByTime(1);
            expect(messages(data)).toEqual([]);
        });

        it('says it politely, an error aloud, the same message twice heard twice', () => {
            const { data } = stack();

            data.push({ message: 'Saved' });
            expect(data.polite).toBe('');
            vi.advanceTimersByTime(50);
            expect(data.polite).toBe('Saved');

            data.push({ message: 'Saved' });
            expect(data.polite).toBe('');
            vi.advanceTimersByTime(50);
            expect(data.polite).toBe('Saved');

            data.push({ message: 'Not saved', tone: 'error' });
            vi.advanceTimersByTime(50);
            expect(data.assertive).toBe('Not saved');
        });

        it('raises nothing for an event without a message', () => {
            const { data } = stack();

            data.push({ tone: 'error' });

            expect(data.toasts).toEqual([]);
        });

        it('keeps three at most, the oldest pushed out', () => {
            const { data } = stack();

            ['One', 'Two', 'Three', 'Four'].forEach((message) => data.push({ message }));

            expect(messages(data)).toEqual(['Two', 'Three', 'Four']);
            expect(data.toasts.map((toast) => toast.id)).toEqual([2, 3, 4]);
        });
    });

    describe('waiting while it is pointed at or focused', () => {
        it('stops the clock while the pointer is on the stack and goes on with the time left', () => {
            const { data } = stack();
            data.push({ message: 'Saved' });
            vi.advanceTimersByTime(2000);

            data.hold(true, false);
            vi.advanceTimersByTime(10_000);
            expect(messages(data)).toEqual(['Saved']);

            data.hold(false, false);
            vi.advanceTimersByTime(2999);
            expect(messages(data)).toEqual(['Saved']);

            vi.advanceTimersByTime(1);
            expect(messages(data)).toEqual([]);
        });

        it('starts no clock for a toast raised while the focus is in the stack', () => {
            const { data, root } = stack();
            root.querySelector('button').focus();
            data.hold(false, true);

            data.push({ message: 'Saved' });
            vi.advanceTimersByTime(10_000);
            expect(messages(data)).toEqual(['Saved']);

            data.hold(false, false);
            vi.advanceTimersByTime(5000);
            expect(messages(data)).toEqual([]);
        });

        it('changes nothing while it stays held', () => {
            const { data } = stack();
            data.push({ message: 'Saved' });
            data.hold(true, false);
            vi.advanceTimersByTime(1000);

            data.hold(false, true);
            vi.advanceTimersByTime(10_000);

            expect(messages(data)).toEqual(['Saved']);
        });

        it('waits once a toast that goes leaves the focus in the stack', () => {
            const { data, root } = stack();
            data.push({ message: 'One' });
            data.push({ message: 'Two' });
            root.querySelector('button').focus();

            data.remove(1);
            vi.advanceTimersByTime(10_000);

            expect(data.focused).toBe(true);
            expect(messages(data)).toEqual(['Two']);
        });
    });

    describe('a toast’s buttons', () => {
        it('runs its action and lets it go', () => {
            const { data } = stack();
            data.push({ message: 'Deleted', action: { label: 'Undo', event: 'rg-undo', params: { id: 4 } } });

            data.act(data.toasts[0]);

            expect(data.$dispatch).toHaveBeenCalledWith('rg-undo', { id: 4 });
            expect(data.toasts).toEqual([]);
        });

        it('lets one go at once when it is dismissed, the others staying', () => {
            const { data } = stack();
            data.push({ message: 'One' });
            data.push({ message: 'Two' });

            data.remove(1);
            vi.advanceTimersByTime(4999);

            expect(messages(data)).toEqual(['Two']);
        });
    });
});
