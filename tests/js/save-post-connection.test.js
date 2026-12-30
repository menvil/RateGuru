import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, load } from './support.js';

// Livewire's interceptAction as the script uses it: each action it is told of, with the callbacks it registers.
const stubLivewire = () => {
    const interceptors = [];
    window.Livewire = { interceptAction: (interceptor) => interceptors.push(interceptor) };

    return (component, name) => {
        const hooks = {};

        for (const interceptor of interceptors) {
            interceptor({
                action: { component, name },
                onSend: (callback) => (hooks.send = callback),
                onSuccess: (callback) => (hooks.success = callback),
                onFailure: (callback) => (hooks.failure = callback),
            });
        }

        return hooks;
    };
};

describe('save-post-connection', () => {
    let act;
    let button;
    let told;

    beforeEach(async () => {
        act = stubLivewire();
        await load('save-post-connection');
        button = html('<div data-testid="save-post"></div>');
        told = vi.fn();
        button.addEventListener('rg-save-post-connection', (event) => told(event.detail.unanswered));
    });

    const saveButton = () => ({ name: 'posts.save-post-button', el: button });

    it('says a press got no answer when the request never came back', () => {
        const hooks = act(saveButton(), 'toggle');

        hooks.send();
        hooks.failure();

        expect(told.mock.calls).toEqual([[false], [true]]);
    });

    it('takes the word back as the press is sent again', () => {
        const hooks = act(saveButton(), 'toggle');

        hooks.send();

        expect(told).toHaveBeenLastCalledWith(false);
    });

    it('takes the word back when the button hears from the site otherwise', () => {
        const hooks = act(saveButton(), '$refresh');

        hooks.success();

        expect(told).toHaveBeenCalledWith(false);
        expect(hooks.send).toBeUndefined();
        expect(hooks.failure).toBeUndefined();
    });

    it('watches no other component', () => {
        const hooks = act({ name: 'posts.vote-button', el: button }, 'toggle');

        expect(hooks).toEqual({});
    });
});
