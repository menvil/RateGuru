<?php

use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The endless feed in a browser (docs/architecture/performance.md, "The
 * endless feed"): nearing its end brings the next posts, which work as the
 * first ones do; what is on the page stays as it was; and leaving the feed
 * and coming back finds it where it was left. Only the cards near the screen
 * are drawn; one far from it waits in a box of its height, and comes back as
 * it was left.
 */

beforeEach(function () {
    config()->set('feed.default_per_page', 4);
});

/** Published posts, the newest first: `Post 1`, `Post 2`, …; a member's when one is given. */
function endlessFeedOf(int $count, ?User $author = null): void
{
    foreach (range(1, $count) as $number) {
        Post::factory()->published()->when($author !== null, fn ($factory) => $factory->for($author))->create([
            'title' => "Post {$number}",
            // Long enough that a page of them is taller than the screen and what the feed fetches ahead.
            'description' => str_repeat("Post {$number} at the pier. ", 40),
            'published_at' => now()->subMinutes($number),
            'created_at' => now()->subMinutes($number),
        ]);
    }
}

const FEED_CARDS = "document.querySelectorAll('[data-testid=\"post-card\"]').length";

/** The ids of the cards on the page, in their order; asserted free of repeats by comparing with a set of them. */
const FEED_IDS_ONCE = "(() => { const ids = [...document.querySelectorAll('[data-testid=\"post-card\"]')].map((card) => card.dataset.postId); return new Set(ids).size === ids.length; })()";

/** Whether the page says that its request failed, as the site does while a release is under way (failed-requests.js). */
const FEED_FAILURE_TOLD = "document.querySelector('[data-testid=\"toast-container\"]').textContent.includes('The site is temporarily unavailable.')";

const TO_THE_END = 'window.scrollTo(0, document.body.scrollHeight)';

/** How many posts the feed has shown: those drawn, and those kept in boxes while far from the screen. */
const FEED_SHOWN = 'Alpine.$data(document.querySelector(\'[data-testid="endless-feed"]\')).$wire.shown.length';

/** Every post shown once on the page, drawn or kept, in the order the feed showed them. */
const FEED_ALL_IN_ORDER = 'JSON.stringify([...document.querySelector(\'[data-testid="endless-feed"] [x-ref="posts"]\').children].map((item) => Number(item.dataset.postId ?? item.dataset.feedKept))) === JSON.stringify(Alpine.$data(document.querySelector(\'[data-testid="endless-feed"]\')).$wire.shown)';

/**
 * The feed's window done with what the page last did: no look of it under way or waiting for its frame. It looks
 * after a scroll or a change, and a frame at a time after that, so what it holds is read once it is.
 */
const FEED_WINDOW_SETTLED = '(() => { const state = Alpine.$data(document.querySelector(\'[data-testid="endless-feed"]\')).keeper?.describe(); return state !== undefined && ! state.running && ! state.timers.task && ! state.timers.frame; })()';

/** Draws only this many cards on each side of the screen, so that a short feed keeps some in boxes (feed-window.js). */
function narrowFeedWindow(mixed $page, int $near): void
{
    $page->script('Alpine.$data(document.querySelector(\'[data-testid="endless-feed"]\')).near = '.$near);
}

/**
 * Waits as waitForScript does; when the wait runs out, says what the feed's window holds of the post and where it
 * stands, so the failure tells why the post is, or is not, drawn.
 */
function waitForFeedWindow(mixed $page, string $expression, int $postId): void
{
    try {
        waitForScript($page, $expression);
    } catch (Throwable $failure) {
        test()->fail($failure->getMessage()."\nThe feed's window then: ".$page->script(feedWindowState($postId)));
    }
}

/** What the window holds of a post — its card or its box, what holds it drawn — and where the window stands. */
function feedWindowState(int $postId): string
{
    return <<<JS
        JSON.stringify((() => {
            const feed = document.querySelector('[data-testid="endless-feed"]');
            const items = [...feed.querySelector('[x-ref="posts"]').children];
            const item = items.find((element) => Number(element.dataset.postId ?? element.dataset.feedKept) === {$postId}) ?? null;
            const index = items.indexOf(item);
            const onScreen = items.map((element, at) => [element.getBoundingClientRect(), at]).filter(([box]) => box.bottom > 0 && box.top < innerHeight).map(([, at]) => at);
            const drawn = item !== null && ! item.hasAttribute('data-feed-kept');
            const state = drawn ? Alpine.\$data(item) : {};
            const active = document.activeElement;
            const focus = drawn && item.contains(active);

            return {
                post: item === null ? 'missing' : (drawn ? 'drawn' : 'kept'),
                index,
                cardsFromScreen: onScreen.length > 0 && index !== -1 ? Math.min(...onScreen.map((at) => Math.abs(at - index))) : null,
                onScreen,
                drawn: items.map((element, at) => (element.hasAttribute('data-feed-kept') ? null : at)).filter((at) => at !== null),
                busy: {
                    votePending: state.votePending,
                    answerPending: state.answerPending,
                    postMenuOpen: state.postMenuOpen,
                    deleteOpen: state.deleteOpen,
                    selected: state.selected,
                    focus,
                    focusVisible: focus && active.matches(':focus-visible'),
                    request: drawn && item.querySelector('[data-loading]') !== null,
                    dialog: drawn && [...item.querySelectorAll('[role="dialog"]')].some((dialog) => dialog.style.display !== 'none'),
                },
                active: active === null ? null : active.tagName + (active.dataset.testid ? '#' + active.dataset.testid : ''),
                scrollY,
                innerHeight,
                innerWidth,
                window: Alpine.\$data(feed).keeper?.describe(),
            };
        })())
        JS;
}

/** How far down the screen a post's card is, to the nearest ten pixels. */
function cardOnScreen(mixed $page, string $title): int
{
    return (int) $page->script("Math.round([...document.querySelectorAll('[data-testid=\"post-card\"]')].find((card) => card.querySelector('[data-testid=\"post-card-title\"]').textContent.trim() === '{$title}').getBoundingClientRect().top / 10)");
}

/** Goes on to the feed's end, as it grows, until it holds this many cards. */
function scrollFeedTo(mixed $page, int $cards): void
{
    waitForScript($page, '('.TO_THE_END.', '.FEED_CARDS.')', $cards, 20.0);
}

it('goes on by itself to its last post, once each, and says that it is over', function () {
    endlessFeedOf(18);

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');

    // Not the whole feed at once: only what the visitor is near.
    expect($page->script(FEED_CARDS))->toBeLessThan(18);

    scrollFeedTo($page, 18);
    waitForScript($page, "getComputedStyle(document.querySelector('[data-testid=\"endless-feed-over\"]')).display !== 'none'");

    expect($page->script(FEED_IDS_ONCE))->toBeTrue()
        ->and($page->script("getComputedStyle(document.querySelector('[data-testid=\"endless-feed-pages\"]')).display"))->toBe('none')
        ->and($page->script("getComputedStyle(document.querySelector('[data-testid=\"endless-feed-more\"]')).display"))->toBe('none')
        // The address stays the feed's: opened again, it starts at the beginning.
        ->and($page->script('location.search'))->toBe('');

    $page->assertNoJavaScriptErrors();
});

it('brings posts that open, take votes and are saved as the first ones do', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true, 'post_detail_overlay_mode' => true]]);
    actingAs(User::factory()->create());
    endlessFeedOf(8);
    $last = Post::query()->where('title', 'Post 8')->sole();
    $card = "[data-testid=\"post-card\"][data-post-id=\"{$last->id}\"]";

    $page = visit(route('feed'))->resize(1280, 900)->assertSee('Post 1');
    $page->script(TO_THE_END);
    waitForScript($page, "document.querySelector('{$card}') !== null");

    $page->click("{$card} [data-testid=\"post-upvote-button-{$last->id}\"]");
    waitForScript($page, "document.querySelector('{$card} [data-testid=\"post-upvote-button-{$last->id}\"]').getAttribute('aria-pressed')", 'true');

    $page->click("{$card} [wire\\:name=\"posts.save-post-button\"] button");
    waitForScript($page, "document.querySelector('{$card} [wire\\\\:name=\"posts.save-post-button\"] button').getAttribute('aria-pressed')", 'true');

    $page->click("{$card} [data-testid=\"post-card-link\"]");
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"post-drawer\"]')].some((panel) => panel.textContent.includes('Post 8'))");

    $page->assertNoJavaScriptErrors();
});

it('takes a deleted post off the page, and leaves the visitor where they were', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['post_detail_overlay_mode' => true]]);
    actingAs($author = User::factory()->create());
    endlessFeedOf(9, $author);
    $gone = Post::query()->where('title', 'Post 7')->sole();
    $card = "[data-testid=\"post-card\"][data-post-id=\"{$gone->id}\"]";

    $page = visit(route('feed'))->resize(1280, 900)->assertSee('Post 1');
    $page->script(TO_THE_END);
    waitForScript($page, "document.querySelector('{$card}') !== null");

    // One before it stays where the visitor sees it.
    $page->script("document.querySelector('{$card}').scrollIntoView({ block: 'center' })");
    $before = cardOnScreen($page, 'Post 6');

    $page->script("Livewire.dispatch('delete-post', { postId: {$gone->id} })");
    waitForScript($page, "document.querySelector('{$card}') === null");
    expect(cardOnScreen($page, 'Post 6'))->toBe($before);

    scrollFeedTo($page, 8);

    expect($page->script(FEED_IDS_ONCE))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('is where it was left when the visitor comes back to it, and goes on from there', function () {
    endlessFeedOf(20);

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    $page->script(TO_THE_END);
    waitForScript($page, FEED_CARDS.' >= 8');
    waitForScript($page, "Alpine.\$data(document.querySelector('[data-testid=\"endless-feed\"]')).loading === false");
    $before = (int) $page->script(FEED_CARDS);

    $page->script("document.querySelectorAll('[data-testid=\"post-card\"]')[5].scrollIntoView({ block: 'center' })");
    $left = (int) $page->script('window.scrollY');

    // A card's author, followed without a page load, and back.
    $page->script("document.querySelectorAll('[data-testid=\"post-card\"]')[5].querySelector('a[href*=\"/u/\"]').click()");
    waitForScript($page, "document.querySelector('[data-testid=\"profile-page\"]') !== null");
    $page->script('history.back()');
    waitForScript($page, "document.querySelector('[data-testid=\"endless-feed\"]') !== null");
    waitForScript($page, 'Math.abs(window.scrollY - '.$left.') < 50');

    expect($page->script(FEED_CARDS))->toBeGreaterThanOrEqual($before);

    scrollFeedTo($page, 20);

    expect($page->script(FEED_IDS_ONCE))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('says nothing of what was on its way when the visitor left the page', function () {
    endlessFeedOf(20);

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    // The feed taken off the page as its next posts are asked for, and again just before it looks where its end is.
    $page->script(<<<'JS'
        window.feedLeft = false;
        const feed = document.querySelector('[data-testid="endless-feed"]');
        const data = Alpine.$data(feed);
        const asked = data.more();
        data.watchAnew();
        Alpine.destroyTree(feed);
        feed.remove();
        Promise.resolve(asked).finally(() => setTimeout(() => window.feedLeft = true, 200));
    JS);
    waitForScript($page, 'window.feedLeft === true');

    $page->assertNoJavaScriptErrors();
});

it('asks again by its button after a failure, and takes whoever pressed it to the first of the posts it brought', function () {
    endlessFeedOf(16);
    $feed = "Alpine.\$data(document.querySelector('[data-testid=\"endless-feed\"]'))";
    $button = "document.querySelector('[data-testid=\"endless-feed-more\"]')";

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    waitForScript($page, "{$feed}.loading === false && ".FEED_CARDS.' < 16');

    // The server answers with an error from here on, as in a deploy; the feed asks it by itself as its end comes near.
    $page->script("window.__fetch = window.fetch; window.__asked = 0; window.fetch = () => { window.__asked++; return Promise.resolve(new Response('Be right back', { status: 503 })); }");
    waitForScript($page, '('.TO_THE_END.', window.__asked > 0)');
    waitForScript($page, "{$feed}.loading === false && getComputedStyle({$button}).display !== 'none'");
    // Nobody pressed anything, so nothing tells of it.
    expect($page->script(FEED_FAILURE_TOLD))->toBeFalse();

    // A press of the button is told that it failed too.
    $page->script("{$button}.click()");
    waitForScript($page, FEED_FAILURE_TOLD);
    waitForScript($page, "{$feed}.loading === false && getComputedStyle({$button}).display !== 'none'");
    $before = (int) $page->script(FEED_CARDS);

    $page->script("window.fetch = window.__fetch; {$button}.focus(); {$button}.click()");
    waitForScript($page, FEED_CARDS.' > '.$before);
    waitForScript($page, "document.activeElement?.closest('[data-testid=\"post-card\"]')?.textContent.includes('Post ".($before + 1)."')", true);

    scrollFeedTo($page, 16);
    expect($page->script(FEED_IDS_ONCE))->toBeTrue();
});

it('answers a press made while it was asking by itself', function () {
    endlessFeedOf(16);

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    waitForScript($page, "Alpine.\$data(document.querySelector('[data-testid=\"endless-feed\"]')).loading === false && ".FEED_CARDS.' < 16');

    // It asks by itself, the press comes before the answer, and the answer is a failure.
    $page->script(<<<'JS'
        const feed = Alpine.$data(document.querySelector('[data-testid="endless-feed"]'));
        window.fetch = () => new Promise((answer) => window.answerFeed = () => answer(new Response('Be right back', { status: 503 })));
        feed.more();
        feed.more(true);
    JS);
    waitForScript($page, 'typeof window.answerFeed === "function" && (window.answerFeed(), true)');
    waitForScript($page, FEED_FAILURE_TOLD);
});

it('goes back to its beginning for a post just uploaded, and goes on again from there', function () {
    endlessFeedOf(12);

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    scrollFeedTo($page, 12);
    $new = Post::factory()->published()->create(['title' => 'Just uploaded', 'published_at' => now()]);

    $page->script("Livewire.dispatch('post-uploaded', { postId: {$new->id} })");
    waitForScript($page, "document.querySelector('[data-testid=\"post-card\"]').textContent.includes('Just uploaded')");
    waitForScript($page, 'window.scrollY', 0);
    scrollFeedTo($page, 13);

    expect($page->script(FEED_IDS_ONCE))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('goes on again by itself when a hidden post is put back at its end', function () {
    endlessFeedOf(6);
    $post = Post::query()->where('title', 'Post 5')->sole();

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    scrollFeedTo($page, 6);

    $post->forceFill(['status' => PostStatus::Hidden])->save();
    $page->script("Livewire.dispatch('post-moderated', { postId: {$post->id}, action: 'hidden' })");
    waitForScript($page, FEED_CARDS, 5);

    $post->forceFill(['status' => PostStatus::Published])->save();
    $page->script("Livewire.dispatch('post-moderated', { postId: {$post->id}, action: 'restored' })");
    waitForScript($page, FEED_CARDS, 6);

    expect($page->script(FEED_IDS_ONCE))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('draws only the cards near the screen, and brings one back as it was left', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    actingAs(User::factory()->create());
    endlessFeedOf(20);
    $post = Post::query()->where('title', 'Post 2')->sole();
    $card = "[data-testid=\"post-card\"][data-post-id=\"{$post->id}\"]";
    $up = "{$card} [data-testid=\"post-upvote-button-{$post->id}\"]";
    $kept = "document.querySelector('[data-feed-kept=\"{$post->id}\"]')";
    $saved = "document.querySelector('{$card} [wire\\\\:name=\"posts.save-post-button\"] button')?.getAttribute('aria-pressed')";

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    narrowFeedWindow($page, 1);

    // A click waits for its element as long as it takes: it is drawn before it is pressed, here and below.
    waitForScript($page, "document.querySelector('{$up}') !== null");
    $page->click($up);
    waitForScript($page, "document.querySelector('{$up}').getAttribute('aria-pressed')", 'true');
    $page->click("{$card} [wire\\:name=\"posts.save-post-button\"] button");
    waitForScript($page, $saved, 'true');
    // The Save answered: a card with a request on its way stays drawn, and is kept out a moment after it is done.
    waitForScript($page, "document.querySelector('{$card} [data-loading]') === null");

    // On to the feed's end, far from Post 2, which waits in a box meanwhile.
    waitForScript($page, '('.TO_THE_END.', '.FEED_SHOWN.')', 20, 20.0);
    waitForFeedWindow($page, "{$kept} !== null", $post->id);

    expect($page->script(FEED_CARDS))->toBeLessThan(20)
        ->and($page->script(FEED_ALL_IN_ORDER))->toBeTrue();

    // Near it again: drawn with its vote and its save as they were, and its controls answer as before.
    $page->script("{$kept}.scrollIntoView({ block: 'center' })");
    waitForFeedWindow($page, "document.querySelector('{$up}')?.getAttribute('aria-pressed') === 'true'", $post->id);
    waitForScript($page, $saved, 'true');

    $page->click("{$card} [wire\\:name=\"posts.save-post-button\"] button");
    waitForScript($page, $saved, 'false');
    // The other arrow takes the vote back.
    $page->click("{$card} [data-testid=\"post-downvote-button-{$post->id}\"]");
    waitForScript($page, "document.querySelector('{$up}').getAttribute('aria-pressed')", 'false');

    expect($page->script(FEED_ALL_IN_ORDER))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('leaves the cards off the screen undrawn, never one on it, and opens a card\'s own dialog over the whole screen', function () {
    actingAs($author = User::factory()->create());
    endlessFeedOf(12, $author);
    $last = Post::query()->where('title', 'Post 12')->sole();
    $card = "[data-testid=\"post-card\"][data-post-id=\"{$last->id}\"]";

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    scrollFeedTo($page, 12);

    // The cards up the page rest, out of the browser's drawing; none on the screen or next to it does. Waited for: the
    // last of the feed's cards came while the screen was above them, where they rested, and the window wakes them at
    // its first look after the screen came to them — never later.
    waitForFeedWindow($page, "(() => { const resting = [...document.querySelectorAll('[data-feed-resting]')]; return resting.length > 0 && resting.every((card) => card.getBoundingClientRect().bottom < 0 || card.getBoundingClientRect().top > innerHeight) && ! document.querySelector('{$card}').hasAttribute('data-feed-resting'); })()", $last->id);

    // The delete confirmation drawn inside the last card covers the screen, not the card.
    $page->script("document.querySelector('{$card}').scrollIntoView({ block: 'center' })");
    waitForScript($page, "document.querySelector('{$card} [data-testid=\"post-actions-menu-{$last->id}\"]') !== null");
    $page->click("{$card} [data-testid=\"post-actions-menu-{$last->id}\"]");
    waitForScript($page, "document.querySelector('{$card} [data-testid=\"post-card-delete\"]').checkVisibility()");
    $page->click("{$card} [data-testid=\"post-card-delete\"]");
    waitForScript($page, "(() => { const dialog = document.querySelector('{$card} [role=\"dialog\"]').getBoundingClientRect(); return dialog.width >= innerWidth - 1 && dialog.height >= innerHeight - 1; })()");

    $page->assertNoJavaScriptErrors();
});

it('comes back with the cards it kept, and what the visitor left from in its place', function () {
    endlessFeedOf(20);
    $left = Post::query()->where('title', 'Post 11')->sole();
    $card = "document.querySelector('[data-testid=\"post-card\"][data-post-id=\"{$left->id}\"]')";

    $page = visit(route('feed'))->resize(390, 800)->assertSee('Post 1');
    narrowFeedWindow($page, 1);
    waitForScript($page, '('.TO_THE_END.', '.FEED_SHOWN.' >= 12)', true, 20.0);
    waitForScript($page, "Alpine.\$data(document.querySelector('[data-testid=\"endless-feed\"]')).loading === false");
    waitForScript($page, "document.querySelectorAll('[data-feed-kept]').length > 0");

    // Its card, or the box keeping it, to the middle of the screen: drawn there.
    $page->script("document.querySelector('[data-post-id=\"{$left->id}\"], [data-feed-kept=\"{$left->id}\"]').scrollIntoView({ block: 'center' })");
    waitForScript($page, "{$card} !== null");
    // Read where it is once the window has put back what it puts back there, a frame at a time.
    waitForScript($page, FEED_WINDOW_SETTLED);
    $before = cardOnScreen($page, 'Post 11');

    // A card's author, followed without a page load, and back.
    $page->script("{$card}.querySelector('a[href*=\"/u/\"]').click()");
    waitForScript($page, "document.querySelector('[data-testid=\"profile-page\"]') !== null");
    $page->script('history.back()');
    waitForScript($page, "document.querySelector('[data-testid=\"endless-feed\"]') !== null");

    // As wide a window as by default again: every card it kept is drawn, those above the one left from too, and that
    // one stays where the visitor saw it.
    waitForScript($page, FEED_CARDS.' === '.FEED_SHOWN);
    waitForScript($page, FEED_WINDOW_SETTLED);
    expect(abs(cardOnScreen($page, 'Post 11') - $before))->toBeLessThanOrEqual(1)
        ->and($page->script(FEED_ALL_IN_ORDER))->toBeTrue();

    scrollFeedTo($page, 20);

    expect($page->script(FEED_IDS_ONCE))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});
