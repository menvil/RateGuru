import { beforeEach, describe, expect, it } from 'vitest';
import { html, load } from './support.js';

// Livewire's morph hooks as the script uses them.
const stubLivewire = () => {
    const hooks = {};
    window.Livewire = { hook: (name, callback) => (hooks[name] = callback) };

    return hooks;
};

describe('livewire-parsed-answers', () => {
    let hooks;

    beforeEach(async () => {
        hooks = stubLivewire();
        await load('livewire-parsed-answers');
    });

    // An answer from the server, parsed into an element of its own that never joins the page.
    const parsedAnswer = () => {
        const holder = document.createElement('div');
        holder.innerHTML = '<article><img srcset="a.jpg 1x, b.jpg 2x"></article>';

        return holder.firstElementChild;
    };

    it('empties the element an answer was parsed into once the morph is done', () => {
        const el = html('<article></article>');
        const toEl = parsedAnswer();
        const holder = toEl.parentNode;

        hooks.morph({ el, toEl });
        hooks.morphed({ el });

        expect(holder.childNodes).toHaveLength(0);
    });

    it('leaves alone an answer that is in the page', () => {
        const el = html('<article></article>');
        const toEl = html('<section><img></section>');

        hooks.morph({ el, toEl });
        hooks.morphed({ el });

        expect(toEl.isConnected).toBe(true);
        expect(document.body.contains(toEl)).toBe(true);
    });

    it('leaves alone a morph it did not see begin', () => {
        const el = html('<article><p>Kept</p></article>');

        expect(() => hooks.morphed({ el })).not.toThrow();
        expect(el.textContent).toBe('Kept');
    });

    it('empties it once: a morph of the same element after it is another answer’s', () => {
        const el = html('<article></article>');
        const first = parsedAnswer();
        hooks.morph({ el, toEl: first });
        hooks.morphed({ el });
        // The answer emptied before, put in a holder again: no morph that began since names it.
        const holder = document.createElement('div');
        holder.append(first);

        hooks.morphed({ el });

        expect(holder.childNodes).toHaveLength(1);
    });
});
