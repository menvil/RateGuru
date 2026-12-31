import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, fire, html, load, stubAlpine } from './support.js';

// The card's votes as card-voting.js keeps them (rgCardVoting), standing in so a test sees what the card hands them.
const fakeVoting = () => ({
    votePending: false,
    answerPending: {},
    init: vi.fn(),
    destroy: vi.fn(),
    answerQuestion: vi.fn(),
});

// A question's answers as x-voting.rating-options draws them on a card: a fieldset row, each button its answer's value.
const answersRow = () => html(`
    <fieldset role="none">
        <button type="button" value="7"><span>DD</span></button>
        <button type="button" value="8"><span>DDD</span></button>
    </fieldset>
`);

describe('post-card', () => {
    let alpine;
    let voting;

    // A card as the page draws it: x-data="rgPostCard(postId, selected)" on the card's element.
    const card = (postId = 12, selected = false) => {
        const element = html(`<div data-testid="post-card" data-post-id="${postId}"></div>`);
        const made = component(alpine.factories.rgPostCard(postId, selected), { $el: element, $root: element, $id: (name) => `${name}-3` });
        made.init();

        return made;
    };

    beforeEach(async () => {
        alpine = stubAlpine();
        voting = fakeVoting();
        window.rgCardVoting = vi.fn(() => voting);
        await load('post-card');
        document.dispatchEvent(new Event('alpine:init'));
    });

    describe('its votes', () => {
        it('keeps them through rgCardVoting for its own post, started and stopped with the card', () => {
            const made = card(12);

            expect(window.rgCardVoting).toHaveBeenCalledWith(12);
            expect(voting.init).toHaveBeenCalledOnce();
            expect(voting.init.mock.contexts[0]).toBe(made);

            made.destroy();

            expect(voting.destroy).toHaveBeenCalledOnce();
            expect(voting.destroy.mock.contexts[0]).toBe(made);
        });

        it('has none on a preview of a post not saved yet, and starts and stops all the same', () => {
            const made = card(null);

            expect(window.rgCardVoting).not.toHaveBeenCalled();
            expect(made.votePending).toBeUndefined();
            expect(() => made.destroy()).not.toThrow();
        });

        // The feed reads a card's state by these names (Alpine.$data) to know it is busy: each its own property of the
        // card's data, kept as the real voting changes it, not a getter left behind by the spread.
        it('carries the names a list reads to know the card is busy, as properties of its own', async () => {
            await load('card-voting');
            const listVoting = { vote: vi.fn(() => new Promise(() => {})), $el: html('<div></div>') };
            window.Livewire = { getByName: () => [listVoting] };
            const made = card(12, true);
            made.postMenuOpen = true;

            for (const name of ['votePending', 'answerPending', 'postMenuOpen', 'deleteOpen', 'selected']) {
                expect(Object.getOwnPropertyDescriptor(made, name)).toHaveProperty('value');
            }

            made.castVote('up');

            expect(made.votePending).toBe(true);
            expect(made).toMatchObject({ answerPending: {}, postMenuOpen: true, deleteOpen: false, selected: true });
        });
    });

    describe('the post open in the drawer', () => {
        it('starts as the page drew it', () => {
            expect(card(12, true).selected).toBe(true);
            expect(card(13, false).selected).toBe(false);
        });

        it('marks the card of the post selected, and no other', () => {
            const made = card(12);

            fire(window, 'post-selected', { detail: { postId: 12 } });
            expect(made.selected).toBe(true);

            fire(window, 'post-selected', { detail: { postId: 99 } });
            expect(made.selected).toBe(false);
        });

        it('unmarks it as the drawer closes', () => {
            const made = card(12, true);

            fire(window, 'clear-selected-post');

            expect(made.selected).toBe(false);
        });
    });

    describe('the message a refused vote leaves', () => {
        it('shows it for the card\'s own post only', () => {
            const made = card(12);

            fire(window, 'post-vote-error', { detail: { postId: 99, message: 'Not yours' } });
            expect(made.postVoteError).toBe('');

            fire(window, 'post-vote-error', { detail: { postId: 12, message: 'Too fast' } });
            expect(made.postVoteError).toBe('Too fast');
        });

        it('clears it once a vote on its own post goes through, not another post\'s', () => {
            const made = card(12);
            fire(window, 'post-vote-error', { detail: { postId: 12, message: 'Too fast' } });

            fire(window, 'post-voted', { detail: { postId: 99 } });
            expect(made.postVoteError).toBe('Too fast');

            fire(window, 'post-voted', { detail: { postId: 12 } });
            expect(made.postVoteError).toBe('');
        });
    });

    describe('its actions menu', () => {
        it('closes on Escape, and on no other key', () => {
            const made = card(12);
            made.postMenuOpen = true;

            fire(window, 'keydown', { key: 'Enter' });
            expect(made.postMenuOpen).toBe(true);

            fire(window, 'keydown', { key: 'Escape' });
            expect(made.postMenuOpen).toBe(false);
        });

        it('closes as another menu on the page opens, and stays open for its own', () => {
            const made = card(12);
            made.postMenuOpen = true;

            expect(made.menuId).toBe('post-actions-menu-3');

            fire(window, 'dropdown-opened', { detail: 'post-actions-menu-3' });
            expect(made.postMenuOpen).toBe(true);

            fire(window, 'dropdown-opened', { detail: 'comment-actions-menu-5' });
            expect(made.postMenuOpen).toBe(false);
        });
    });

    it('hears none of the page\'s events once the card is gone', () => {
        const made = card(12);
        made.postMenuOpen = true;
        made.destroy();

        fire(window, 'post-selected', { detail: { postId: 12 } });
        fire(window, 'post-vote-error', { detail: { postId: 12, message: 'Too fast' } });
        fire(window, 'keydown', { key: 'Escape' });
        fire(window, 'dropdown-opened', { detail: 'comment-actions-menu-5' });

        expect(made).toMatchObject({ selected: false, postVoteError: '', postMenuOpen: true });

        made.selected = true;
        made.postVoteError = 'Kept';
        fire(window, 'clear-selected-post');
        fire(window, 'post-voted', { detail: { postId: 12 } });

        expect(made).toMatchObject({ selected: true, postVoteError: 'Kept' });
    });

    describe('a question\'s answers, heard on their row', () => {
        const press = (made, row, target) => made.answerPressed({ target, currentTarget: row }, 'size');

        it('answers with the pressed button\'s value, as a number, from a press on its words too', () => {
            const made = card(12);
            const row = answersRow();

            press(made, row, row.querySelector('button[value="8"] span'));

            expect(voting.answerQuestion).toHaveBeenCalledExactlyOnceWith('size', 8);
        });

        it('answers nothing for a disabled answer, whether the button or its row is disabled', () => {
            const made = card(12);
            const row = answersRow();
            const [first, second] = row.querySelectorAll('button');

            first.disabled = true;
            press(made, row, first);

            first.disabled = false;
            row.disabled = true;
            press(made, row, second);

            expect(voting.answerQuestion).not.toHaveBeenCalled();
        });

        it('answers nothing for a press between the answers, or on a button outside the row', () => {
            const made = card(12);
            const row = answersRow();
            const elsewhere = html('<button type="button" value="9">Elsewhere</button>');

            press(made, row, row);
            press(made, row, elsewhere);

            expect(voting.answerQuestion).not.toHaveBeenCalled();
        });

        it('answers nothing on a preview, which has no votes', () => {
            const made = card(null);
            const row = answersRow();

            expect(() => press(made, row, row.querySelector('button'))).not.toThrow();
        });
    });
});
