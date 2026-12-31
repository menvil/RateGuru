import { beforeEach, describe, expect, it, vi } from 'vitest';
import { component, html, load, stubAlpine } from './support.js';

// Cards as the feed's component writes them (livewire.feed.partials.cards), one per post.
const cards = (...ids) => ids.map((id) => `<div data-testid="post-card" data-post-id="${id}"></div>`).join('');

describe('endless-feed', () => {
    let alpine;

    // The feed as livewire.feed.partials.endless draws it: `drawn` on the page, the component's posts shown, and the
    // next posts on their way as `answer` gives them. Its end is watched, as init() would have it.
    const feed = (drawn, shown, answer) => {
        const posts = html(`<div>${drawn}</div>`);
        const made = component(alpine.factories.rgEndlessFeed(), {
            $refs: { posts, end: html('<div></div>') },
            $wire: { shown, hasMore: true },
        });
        made.$wire.more = vi.fn(() => answer(made));
        made.watcher = { observe: vi.fn(), unobserve: vi.fn() };

        return made;
    };

    const onThePage = (made) => [...made.$refs.posts.children].map((item) => Number(item.dataset.postId ?? item.dataset.feedKept));

    beforeEach(async () => {
        alpine = stubAlpine();
        // What failed-requests.js, imported with the feed, hooks on as it loads.
        window.Livewire = { interceptRequest: vi.fn() };
        await load('endless-feed');
        document.dispatchEvent(new Event('alpine:init'));
    });

    it('puts the next posts after the last card', async () => {
        const made = feed(cards(1, 2, 3), [1, 2, 3, 4, 5, 6], async () => cards(4, 5, 6));

        await made.more();

        expect(onThePage(made)).toEqual([1, 2, 3, 4, 5, 6]);
        expect(made.watcher.observe).toHaveBeenCalledWith(made.$refs.end);
    });

    // A post deleted and one uploaded as the next posts were asked for, in one request: the next posts were read
    // before the feed went back to its beginning, and post 4 has moved up into the first page drawn again since.
    it('puts none of the next posts read before the feed went back to its beginning in the same answer', async () => {
        const made = feed(cards(1, 2, 3), [1, 2, 3], async (self) => {
            self.$refs.posts.innerHTML = cards(10, 3, 4);
            self.$wire.shown = [10, 3, 4];

            return cards(4, 5, 6);
        });

        await made.more();

        expect(onThePage(made)).toEqual([10, 3, 4]);
    });

    it('puts no card of a post whose card waits in a box far from the screen', async () => {
        const made = feed(`${cards(1)}<div data-feed-kept="2"></div>`, [1, 2, 3], async () => cards(2, 3));

        await made.more();

        expect(onThePage(made)).toEqual([1, 2, 3]);
    });
});
