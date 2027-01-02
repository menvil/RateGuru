import { beforeEach, describe, expect, it, vi } from 'vitest';
import { html, later, load, onScreen, settle, stubAlpine } from './support.js';

const at = (hash) => window.history.replaceState(null, '', `/posts/1${hash}`);

const coarsePointer = (coarse) => vi.stubGlobal('matchMedia', (query) => ({ matches: query === '(pointer: coarse)' && coarse }));

// A post's comments as the section draws them: a thread with its first replies and its "Show more replies" button.
const sectionMarkup = `
    <section data-testid="comments-section">
        <article id="comment-1" tabindex="-1">
            <p>First comment</p>
            <button data-testid="reply">Reply</button>
            <div id="comment-replies-1">
                <article id="comment-2" tabindex="-1">Second</article>
                <article id="comment-4" tabindex="-1">Fourth</article>
                <button data-testid="more-replies">Show more replies</button>
            </div>
        </article>
    </section>
`;

describe('comment-threads', () => {
    let alpine;
    let root;

    const section = (wire = {}) => alpine.make('rgCommentsSection', undefined, { $root: root, $wire: wire });

    beforeEach(async () => {
        alpine = stubAlpine();
        await load('comment-threads');
        document.dispatchEvent(new Event('alpine:init'));
        root = html(sectionMarkup);
        Element.prototype.scrollIntoView = vi.fn();
        coarsePointer(false);
    });

    describe('the comment button under a post', () => {
        it('puts the cursor in the member’s comment field', () => {
            const field = html('<div><textarea data-comment-field></textarea></div>').querySelector('textarea');

            window.rgWriteComment(field.parentElement);

            expect(document.activeElement).toBe(field);
        });

        it('leaves the cursor with whoever is typing elsewhere by then', () => {
            const search = onScreen(html('<input type="search">'));
            search.focus();
            const field = html('<div><textarea data-comment-field></textarea></div>').querySelector('textarea');

            window.rgWriteComment(field.parentElement);

            expect(document.activeElement).toBe(search);
        });

        it('marks nothing for a guest, whose field takes no words', () => {
            expect(() => window.rgWriteComment(html('<div></div>'))).not.toThrow();
            expect(() => window.rgWriteComment(null)).not.toThrow();
        });
    });

    describe('a link to a comment', () => {
        it('washes a comment the page has with colour, without asking for it', () => {
            at('#comment-2');
            const wire = { revealComment: vi.fn() };

            section(wire).init();

            expect(root.querySelector('#comment-2').classList.contains('rg-comment-arrived')).toBe(true);
            expect(wire.revealComment).not.toHaveBeenCalled();
        });

        it('asks for a comment the page was drawn without, then brings it into view and washes it', async () => {
            at('#comment-9');
            const wire = {
                revealComment: vi.fn(async () => html('<article id="comment-9">Ninth</article>', root.querySelector('#comment-replies-1'))),
            };

            section(wire).init();
            await settle();

            expect(wire.revealComment).toHaveBeenCalledWith(9);
            const comment = root.querySelector('#comment-9');
            expect(comment.scrollIntoView).toHaveBeenCalledWith({ block: 'center' });
            expect(comment.classList.contains('rg-comment-arrived')).toBe(true);
        });

        it('leaves a viewer who followed another link meanwhile where they are', async () => {
            at('#comment-9');
            let answer;
            const wire = { revealComment: () => new Promise((resolve) => (answer = resolve)) };
            section(wire).init();

            at('#comment-2');
            html('<article id="comment-9">Ninth</article>', root);
            answer();
            await settle();

            expect(Element.prototype.scrollIntoView).not.toHaveBeenCalled();
            expect(root.querySelector('#comment-9').classList.contains('rg-comment-arrived')).toBe(false);
        });

        it('asks for nothing on an address that points at no comment', () => {
            at('#comments');
            const wire = { revealComment: vi.fn() };

            section(wire).init();

            expect(wire.revealComment).not.toHaveBeenCalled();
        });

        it('stays quiet when the comment cannot be had', async () => {
            at('#comment-9');
            const wire = { revealComment: vi.fn(async () => {
                throw new Error('gone');
            }) };

            section(wire).init();
            await settle();

            expect(Element.prototype.scrollIntoView).not.toHaveBeenCalled();
        });

        it('follows another comment’s link on the same page, until the section is gone', () => {
            at('');
            const comments = section({ revealComment: vi.fn() });
            comments.init();

            at('#comment-4');
            window.dispatchEvent(new HashChangeEvent('hashchange'));
            expect(root.querySelector('#comment-4').classList.contains('rg-comment-arrived')).toBe(true);

            comments.destroy();
            root.querySelector('#comment-2').classList.remove('rg-comment-arrived');
            at('#comment-2');
            window.dispatchEvent(new HashChangeEvent('hashchange'));
            expect(root.querySelector('#comment-2').classList.contains('rg-comment-arrived')).toBe(false);
        });
    });

    describe('Reply', () => {
        const replyButton = () => root.querySelector('[data-testid="reply"]');

        it('goes on with a reply already open, rather than opening it anew', async () => {
            const field = html('<textarea data-reply-field="1">Half written</textarea>', root.querySelector('#comment-1'));
            const wire = { startReply: vi.fn() };

            await section(wire).reply(1, replyButton());

            expect(document.activeElement).toBe(field);
            expect(wire.startReply).not.toHaveBeenCalled();
        });

        it('opens the reply and puts the cursor in its field', async () => {
            const button = replyButton();
            button.focus();
            const wire = { startReply: vi.fn(async () => html('<textarea data-reply-field="1"></textarea>', root.querySelector('#comment-1'))) };

            await section(wire).reply(1, button);

            expect(wire.startReply).toHaveBeenCalledWith(1);
            expect(document.activeElement).toBe(root.querySelector('[data-reply-field="1"]'));
        });

        it('leaves the focus with a viewer who went on to something else meanwhile', async () => {
            const elsewhere = html('<button>Elsewhere</button>');
            let opened;
            const wire = { startReply: () => new Promise((resolve) => (opened = resolve)) };

            const replying = section(wire).reply(1, replyButton());
            elsewhere.focus();
            html('<textarea data-reply-field="1"></textarea>', root.querySelector('#comment-1'));
            opened();
            await replying;

            expect(document.activeElement).toBe(elsewhere);
        });

        it('holds a phone’s keyboard up until the field comes, and keeps the first letters typed', async () => {
            coarsePointer(true);
            let opened;
            const wire = { startReply: () => new Promise((resolve) => (opened = resolve)) };

            const replying = section(wire).reply(1, replyButton());
            const holder = document.activeElement;
            expect(holder.tagName).toBe('INPUT');
            expect(holder.getAttribute('aria-hidden')).toBe('true');
            expect(holder.tabIndex).toBe(-1);

            holder.value = 'Gr';
            const field = html('<textarea data-reply-field="1"></textarea>', root.querySelector('#comment-1'));
            const typed = vi.fn();
            field.addEventListener('input', typed);
            opened();
            await replying;

            expect(field.value).toBe('Gr');
            expect(typed).toHaveBeenCalled();
            expect(document.activeElement).toBe(field);
            expect(holder.isConnected).toBe(false);
        });

        it('holds the keyboard in the panel that keeps the focus to itself', async () => {
            coarsePointer(true);
            const panel = html('<div role="dialog"></div>');
            panel.append(root);
            const wire = { startReply: () => new Promise(() => {}) };

            section(wire).reply(1, replyButton());

            expect(document.activeElement.parentElement).toBe(panel);
        });

        it('leaves the button to ask again when nothing opened', async () => {
            coarsePointer(true);
            const wire = { startReply: vi.fn(async () => {
                throw new Error('offline');
            }) };

            await expect(section(wire).reply(1, replyButton())).resolves.toBeUndefined();
            expect(document.querySelector('input[aria-hidden="true"]')).toBeNull();
        });
    });

    describe('a vote on a comment', () => {
        const buttons = (pressed = '', disabled = '') => `
            <div data-comment-voting="2">
                <button value="up" aria-pressed="${pressed === 'up'}" ${disabled}><svg></svg></button>
                <span>${pressed === 'up' ? 1 : 0}</span>
                <button value="down" aria-pressed="${pressed === 'down'}" ${disabled}><svg></svg></button>
            </div>
        `;
        const voting = () => root.querySelector('[data-comment-voting="2"]');
        const up = () => voting().querySelector('[value="up"]');
        const down = () => voting().querySelector('[value="down"]');
        const held = () => [up().disabled, down().disabled];
        let thread;
        let answer;
        let wire;

        const press = (target) => thread.votePressed({ target });

        beforeEach(() => {
            root.querySelector('#comment-2').insertAdjacentHTML('beforeend', buttons());
            answer = later();
            wire = { voteOnComment: vi.fn(() => answer.promise) };
            thread = section(wire);
            // The buttons drawn anew take the place of the ones there, the elements staying, as Alpine's morph keeps
            // them.
            window.Alpine.morph = vi.fn((target, markup) => {
                const drawn = html(markup, document.createElement('div'));
                target.querySelectorAll('button').forEach((button, at) => {
                    const fresh = drawn.querySelectorAll('button')[at];
                    button.disabled = fresh.disabled;
                    button.setAttribute('aria-pressed', fresh.getAttribute('aria-pressed'));
                });
            });
        });

        it('sends the comment and the way of the button pressed, wherever in the button the press fell', async () => {
            const pressed = press(up().querySelector('svg'));

            expect(wire.voteOnComment).toHaveBeenCalledWith(2, 'up');

            answer.resolve(buttons('up'));
            await pressed;

            expect(window.Alpine.morph).toHaveBeenCalledWith(voting(), buttons('up'));
            expect(up().getAttribute('aria-pressed')).toBe('true');
            expect(held()).toEqual([false, false]);
        });

        it('holds the comment’s buttons while the vote is on its way, and casts no second one meanwhile', async () => {
            const pressed = press(up());

            expect(held()).toEqual([true, true]);
            await press(down());
            // The section drawn anew meanwhile, its buttons on.
            voting().outerHTML = buttons();
            await press(up());

            expect(wire.voteOnComment).toHaveBeenCalledTimes(1);

            answer.resolve(buttons('up'));
            await pressed;
            await press(up());

            expect(wire.voteOnComment).toHaveBeenCalledTimes(2);
        });

        it('turns the buttons of a vote on its way on again when the page is brought back from its markup, and no others', async () => {
            press(up());
            root.querySelector('#comment-1').insertAdjacentHTML('beforeend', buttons('', 'disabled').replace('"2"', '"1"'));
            // As wire:navigate keeps the page: its markup, without what its script knew.
            root.innerHTML = root.innerHTML;

            section(wire).init();

            expect(held()).toEqual([false, false]);
            expect(voting().hasAttribute('data-held')).toBe(false);
            expect(root.querySelector('[data-comment-voting="1"] button').disabled).toBe(true);
        });

        it('leaves the buttons to press again when the vote was not cast', async () => {
            const pressed = press(up());

            answer.reject(new Error('offline'));
            await pressed;

            expect(window.Alpine.morph).not.toHaveBeenCalled();
            expect(held()).toEqual([false, false]);

            wire.voteOnComment.mockResolvedValue(buttons('up'));
            await press(up());

            expect(wire.voteOnComment).toHaveBeenCalledTimes(2);
        });

        it('draws nothing for a comment gone from the page before the answer', async () => {
            const pressed = press(up());

            root.querySelector('#comment-2').remove();
            answer.resolve(buttons('up'));
            await pressed;

            expect(window.Alpine.morph).not.toHaveBeenCalled();
        });

        it('leaves a press on anything else alone, and on a button that is off', async () => {
            await press(root.querySelector('[data-testid="reply"]'));
            await press(voting().querySelector('span'));
            voting().outerHTML = buttons('', 'disabled');
            await press(up());

            expect(wire.voteOnComment).not.toHaveBeenCalled();
        });

        it('gives the focus back to the button it was on, unless it went elsewhere meanwhile', async () => {
            up().focus();
            let pressed = press(up());
            document.activeElement.blur();
            answer.resolve(buttons('up'));
            await pressed;

            expect(document.activeElement).toBe(up());

            answer = later();
            pressed = press(up());
            root.querySelector('[data-testid="reply"]').focus();
            answer.resolve(buttons());
            await pressed;

            expect(document.activeElement).toBe(root.querySelector('[data-testid="reply"]'));
        });
    });

    describe('Show more replies', () => {
        const list = () => root.querySelector('#comment-replies-1');
        const ids = () => [...list().children].map((element) => element.id || element.dataset.testid);

        it('puts the rest of the thread around the replies the page shows, in the answer’s order', async () => {
            const second = root.querySelector('#comment-2');
            const fourth = root.querySelector('#comment-4');
            const wire = { showAllReplies: vi.fn(async () => '<article id="comment-2">Second</article><article id="comment-3">Third</article><article id="comment-4">Fourth</article><article id="comment-5">Fifth</article>') };

            await section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));

            expect(wire.showAllReplies).toHaveBeenCalledWith(1);
            expect(ids()).toEqual(['comment-2', 'comment-3', 'comment-4', 'comment-5']);
            // The very elements they were: their voting goes on as it was.
            expect(root.querySelector('#comment-2')).toBe(second);
            expect(root.querySelector('#comment-4')).toBe(fourth);
        });

        it('takes away a reply the answer no longer has', async () => {
            const wire = { showAllReplies: async () => '<article id="comment-4">Fourth</article><article id="comment-6">Sixth</article>' };

            await section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));

            expect(ids()).toEqual(['comment-4', 'comment-6']);
        });

        it('moves a kept reply to where the answer has it', async () => {
            const wire = { showAllReplies: async () => '<article id="comment-4">Fourth</article><article id="comment-2">Second</article>' };

            await section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));

            expect(ids()).toEqual(['comment-4', 'comment-2']);
        });

        it('takes the focus on from the button to the first reply it brought', async () => {
            const button = root.querySelector('[data-testid="more-replies"]');
            button.focus();
            const wire = { showAllReplies: async () => '<article id="comment-2">Second</article><article id="comment-3" tabindex="-1">Third</article>' };

            await section(wire).showRestOfThread(1, button);

            expect(document.activeElement).toBe(root.querySelector('#comment-3'));
        });

        it('leaves the focus with a viewer who went on meanwhile', async () => {
            const elsewhere = html('<button>Elsewhere</button>');
            let answer;
            const wire = { showAllReplies: () => new Promise((resolve) => (answer = resolve)) };

            const showing = section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));
            elsewhere.focus();
            answer('<article id="comment-3" tabindex="-1">Third</article>');
            await showing;

            expect(document.activeElement).toBe(elsewhere);
        });

        it('takes the list away when every reply of the thread went meanwhile', async () => {
            const wire = { showAllReplies: async () => '\n' };

            await section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));

            expect(list()).toBeNull();
        });

        it('leaves the button to ask again when the replies cannot be had', async () => {
            const wire = { showAllReplies: async () => {
                throw new Error('offline');
            } };

            await section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));

            expect(ids()).toEqual(['comment-2', 'comment-4', 'more-replies']);
        });

        it('changes nothing for an answer with nothing in it', async () => {
            const wire = { showAllReplies: async () => '' };

            await section(wire).showRestOfThread(1, root.querySelector('[data-testid="more-replies"]'));

            expect(ids()).toEqual(['comment-2', 'comment-4', 'more-replies']);
        });
    });
});
