<?php

use App\Enums\VoteType;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Models\User;
use Database\Seeders\DefaultRatingConfigurationSeeder;

use function Pest\Laravel\actingAs;

/*
 * A post card's votes, kept by the card and handed to its list's one voting (docs/architecture/performance.md,
 * "One voting per list"): the card and the open panel's copy of the same post stay one, both ways; a vote asks
 * the server once, for its own post alone; and what is on its way disables what would send it again.
 */

beforeEach(function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);
    actingAs(User::factory()->create());
});

it('carries a vote on a card over to the open panel\'s copy of its post, its arrows and its answers', function () {
    $post = Post::factory()->published()->create(['title' => 'Voted on its card']);
    $option = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->firstOrFail();
    $card = '[data-testid="post-card"][data-post-id="'.$post->id.'"]';
    $panel = '[data-testid="post-detail-column"] [data-testid="post-drawer"]';

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Voted on its card');
    $page->click($card.' [data-testid="post-card-link"]')
        ->assertVisible($panel.' [data-testid="post-drawer-voting"] [data-testid="post-upvote-button-'.$post->id.'"]');

    $page->click($card.' [data-testid="post-upvote-button-'.$post->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$panel.' [data-testid="post-upvote-button-'.$post->id.'"]\').getAttribute("aria-pressed")', 'true');

    $page->assertSeeIn($panel.' [data-testid="post-upvote-count-'.$post->id.'"]', '1')
        ->assertAttribute($card.' [data-testid="post-upvote-button-'.$post->id.'"]', 'aria-pressed', 'true')
        ->assertSeeIn($card.' [data-testid="post-upvote-count-'.$post->id.'"]', '1');

    $page->click($card.' [data-testid="rating-option-'.$post->id.'-'.$option->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$panel.' [data-testid="rating-option-'.$post->id.'-results"]\') !== null');

    $page->assertPresent($card.' [data-testid="rating-option-'.$post->id.'-results"]')
        ->assertNoJavaScriptErrors();

    expect(PostVote::query()->sole()->type)->toBe(VoteType::Up)
        ->and(RatingVote::query()->sole()->rating_option_id)->toBe($option->id);
});

it('carries a vote in the open panel over to its post\'s card', function () {
    $post = Post::factory()->published()->create(['title' => 'Voted in its panel']);
    $option = RatingGroup::query()->where('key', 'attribute')->firstOrFail()->options()->ordered()->firstOrFail();
    $card = '[data-testid="post-card"][data-post-id="'.$post->id.'"]';
    $panel = '[data-testid="post-detail-column"] [data-testid="post-drawer"]';

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Voted in its panel');
    $page->click($card.' [data-testid="post-card-link"]')
        ->assertVisible($panel.' [data-testid="post-drawer-voting"] [data-testid="post-downvote-button-'.$post->id.'"]');

    $page->click($panel.' [data-testid="post-downvote-button-'.$post->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="post-downvote-button-'.$post->id.'"]\').getAttribute("aria-pressed")', 'true');

    $page->assertSeeIn($card.' [data-testid="post-upvote-count-'.$post->id.'"]', '-1')
        ->assertAttribute($card.' [data-testid="post-downvote-button-'.$post->id.'"]', 'data-state', 'active');

    // A question of many answers: drawn as its bars, not as two sides.
    $page->click($panel.' [data-testid="rating-option-'.$post->id.'-'.$option->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="rating-option-'.$post->id.'-'.$option->id.'"] [aria-current="true"]\') !== null');

    $page->assertMissing($card.' button[data-testid="rating-option-'.$post->id.'-'.$option->id.'"]')
        ->assertNoJavaScriptErrors();
});

it('asks the server once for a vote on a card, naming that post alone', function () {
    [, $post] = Post::factory()->count(3)->published()->create()->all();

    $page = visit(route('feed'))->assertVisible('[data-testid="post-upvote-button-'.$post->id.'"]');
    watchLivewireUpdates($page);

    $page->click('[data-testid="post-upvote-button-'.$post->id.'"]');
    waitForScript($page, 'document.querySelector(\'[data-testid="post-upvote-button-'.$post->id.'"]\').getAttribute("aria-pressed")', 'true');
    // Long enough for a second request — a card redrawing itself on its own vote's event — to have been sent.
    proveNothingHappensFor($page, 0.5, 'a second request for the same vote');

    $updates = livewireUpdatesSinceWatching($page);
    $components = json_decode(livewireRequestBodiesSinceWatching($page)[0], true)['components'];
    $snapshot = json_decode($components[0]['snapshot'], true);

    expect($updates['fetches'])->toBe(1)
        ->and($components)->toHaveCount(1)
        ->and($snapshot['memo']['name'])->toBe('voting.card-voting')
        // The list's voting keeps nothing of any card: the call names the post, and only it.
        ->and($snapshot['data'])->toBe([])
        ->and($components[0]['calls'])->toHaveCount(1)
        ->and($components[0]['calls'][0]['method'])->toBe('vote')
        ->and($components[0]['calls'][0]['params'])->toBe([$post->id, 'up']);
});

it('disables a card\'s arrows while its vote is on its way, and a question\'s answers while its answer is', function () {
    $post = Post::factory()->published()->create();
    $type = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->get();
    $attribute = RatingGroup::query()->where('key', 'attribute')->firstOrFail()->options()->ordered()->firstOrFail();
    $up = '[data-testid="post-upvote-button-'.$post->id.'"]';
    $down = '[data-testid="post-downvote-button-'.$post->id.'"]';

    $page = visit(route('feed'))->assertVisible($up);
    gateLivewireRequests($page);
    $page->script('window.livewireGate.hold = true');

    $page->click($up);
    waitForScript($page, 'document.querySelector(\''.$up.'\').disabled && document.querySelector(\''.$down.'\').disabled');

    $page->script('window.releaseLivewire()');
    waitForScript($page, 'document.querySelector(\''.$up.'\').getAttribute("aria-pressed") === "true" && ! document.querySelector(\''.$up.'\').disabled');

    $page->script('window.livewireGate.hold = true');
    $page->click('[data-testid="rating-option-'.$post->id.'-'.$type[0]->id.'"]');
    // The question's row disables its answers (a fieldset), and they look it.
    $waiting = 'document.querySelector(\'[data-testid="rating-option-'.$post->id.'-'.$type[1]->id.'"]\')';
    waitForScript($page, $waiting.'.matches(":disabled")');

    expect($page->script('Number(getComputedStyle('.$waiting.').opacity) < 1'))->toBeTrue();

    // Only the question answered waits: the other is free, and so are the arrows.
    $page->assertEnabled('[data-testid="rating-option-'.$post->id.'-'.$attribute->id.'"]')
        ->assertEnabled($down);

    $page->script('window.releaseLivewire()');
    waitForScript($page, 'document.querySelector(\'[data-testid="rating-option-'.$post->id.'-results"]\') !== null');

    $page->assertNoJavaScriptErrors();
});

it('draws the newest of a card\'s replies, whatever order they come back in', function () {
    $post = Post::factory()->published()->create(['title' => 'Replies out of order']);
    $card = '[data-testid="post-card"][data-post-id="'.$post->id.'"]';
    $panel = '[data-testid="post-detail-column"] [data-testid="post-drawer"]';
    $cardState = 'document.querySelector(\''.$card.' [data-testid="post-upvote-count-'.$post->id.'"]\').textContent.trim() + " " + document.querySelector(\''.$card.' [data-testid="post-downvote-button-'.$post->id.'"]\').getAttribute("aria-pressed")';

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Replies out of order');
    $page->click($card.' [data-testid="post-card-link"]')
        ->assertVisible($panel.' [data-testid="post-downvote-button-'.$post->id.'"]');

    // The panel's vote makes the card ask for its arrows as they are then: down. That reply is held back, once
    // the server has drawn it, before the card's own vote.
    holdLivewireReplies($page, 'voting.card-voting', 'arrows');
    $page->click($panel.' [data-testid="post-downvote-button-'.$post->id.'"]');
    waitForScript($page, 'window.answeredLivewireReplies()', 1);

    // The card's own vote after it takes the down back, and its reply comes back first.
    $page->click($card.' [data-testid="post-upvote-button-'.$post->id.'"]');
    waitForScript($page, 'window.Alpine.$data(document.querySelector(\''.$card.'\')).votePending', false);

    expect($page->script($cardState))->toBe('0 false');

    $page->script('window.releaseLivewireReplies()');
    // Long enough for the older reply, now handed over, to have been drawn over the newer.
    proveNothingHappensFor($page, 0.5, 'the older reply drawn over the newer');

    expect($page->script($cardState))->toBe('0 false')
        ->and(PostVote::query()->exists())->toBeFalse();

    $page->assertSeeIn($panel.' [data-testid="post-upvote-count-'.$post->id.'"]', '0')
        ->assertNoJavaScriptErrors();
});

it('ends with the card and the panel alike when both vote on a post at almost the same moment', function () {
    $post = Post::factory()->published()->create(['title' => 'Voted twice at once']);
    $card = '[data-testid="post-card"][data-post-id="'.$post->id.'"]';
    $panel = '[data-testid="post-detail-column"] [data-testid="post-drawer"]';
    $state = fn (string $where): string => 'document.querySelector(\''.$where.' [data-testid="post-upvote-count-'.$post->id.'"]\').textContent.trim() + " " + document.querySelector(\''.$where.' [data-testid="post-upvote-button-'.$post->id.'"]\').getAttribute("aria-pressed")';

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Voted twice at once');
    $page->click($card.' [data-testid="post-card-link"]')
        ->assertVisible($panel.' [data-testid="post-downvote-button-'.$post->id.'"]');

    // The card's up is saved, its reply — the arrows with the up — drawn by the server before the panel's vote,
    // and held back on its way.
    holdLivewireReplies($page, 'voting.card-voting', 'vote');
    $page->click($card.' [data-testid="post-upvote-button-'.$post->id.'"]');
    waitForScript($page, 'window.answeredLivewireReplies()', 1);

    // Meanwhile the panel's down takes that up back, and the panel tells the page.
    $page->script('window.addEventListener("post-voted.'.$post->id.'", (event) => { if (event.target.closest(\'[data-testid="post-drawer"]\')) window.panelVoted = true })');
    $page->click($panel.' [data-testid="post-downvote-button-'.$post->id.'"]');
    waitForScript($page, 'window.panelVoted === true');

    // The card's reply comes in after the panel's vote, read before it: drawn, and then the card asks again.
    $page->script('window.releaseLivewireReplies()');
    waitForScript($page, 'window.Alpine.$data(document.querySelector(\''.$card.'\')).votePending', false);
    waitForScript($page, $state($card), '0 false');

    $page->assertSeeIn($panel.' [data-testid="post-upvote-count-'.$post->id.'"]', '0');

    expect(PostVote::query()->exists())->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('keeps a card\'s voting as voted on when the list is drawn again around it', function () {
    // An endless feed is not drawn again for a comment (EndlessFeedTest).
    splitFeedIntoPages();
    $post = Post::factory()->published()->create(['title' => 'Before the list is drawn again']);
    $option = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->ordered()->firstOrFail();
    $card = '[data-testid="post-card"][data-post-id="'.$post->id.'"]';
    $voting = '(() => [...document.querySelectorAll(\''.$card.' [data-card-arrows], '.$card.' [data-card-question]\')].map((el) => el.outerHTML).join(""))()';

    $page = visit(route('feed'))->assertSee('Before the list is drawn again');
    $page->click($card.' [data-testid="post-upvote-button-'.$post->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="post-upvote-button-'.$post->id.'"]\').getAttribute("aria-pressed")', 'true');
    $page->click($card.' [data-testid="rating-option-'.$post->id.'-'.$option->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="rating-option-'.$post->id.'-results"]\') !== null');

    $voted = $page->script($voting);

    // The list drawn again, as a new comment draws it: the card's title is the post's as it is now.
    $post->update(['title' => 'After the list is drawn again']);
    $page->script("window.Livewire.dispatch('comment-created')");
    $page->waitForText('After the list is drawn again');

    expect($page->script($voting))->toBe($voted);

    // And it still votes: down takes the up back.
    $page->click($card.' [data-testid="post-downvote-button-'.$post->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="post-upvote-count-'.$post->id.'"]\').textContent.trim()', '0');

    expect(PostVote::query()->exists())->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('gives the cards of the feed\'s next page voting of their own', function () {
    splitFeedIntoPages();
    $later = Post::factory()->published()->create(['title' => 'On the next page', 'published_at' => now()->subDay()]);
    Post::factory()->count(12)->published()->create(['published_at' => now()]);
    $option = RatingGroup::query()->where('key', 'attribute')->firstOrFail()->options()->ordered()->firstOrFail();
    $card = '[data-testid="post-card"][data-post-id="'.$later->id.'"]';

    $page = visit(route('feed'))->assertDontSee('On the next page');
    $page->click('[data-testid="app-main"] a[rel="next"]');
    $page->waitForText('On the next page');

    $page->click($card.' [data-testid="post-upvote-button-'.$later->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="post-upvote-button-'.$later->id.'"]\').getAttribute("aria-pressed")', 'true');

    $page->click($card.' [data-testid="rating-option-'.$later->id.'-'.$option->id.'"]');
    waitForScript($page, 'document.querySelector(\''.$card.' [data-testid="rating-option-'.$later->id.'-'.$option->id.'"] [aria-current="true"]\') !== null');

    expect(PostVote::query()->sole()->post_id)->toBe($later->id)
        ->and(RatingVote::query()->sole()->post_id)->toBe($later->id);

    $page->assertNoJavaScriptErrors();
});

it('votes from a card\'s bottom row when Project settings put a card\'s votes under the post, the post across the card', function () {
    putFeedVotesUnderPost();
    $post = Post::factory()->published()->create(['title' => 'Voted on under the post']);
    $card = '[data-testid="post-card"][data-post-id="'.$post->id.'"]';
    $up = $card.' footer [data-testid="post-upvote-button-'.$post->id.'"]';

    $page = visit(route('feed'))->resize(1440, 900)->assertVisible($up);

    // The post starts at the card's own padding edge: one column, no votes beside it.
    expect($page->script("getComputedStyle(document.querySelector('{$card}')).gridTemplateColumns.split(' ').length"))->toBe(1)
        ->and($page->script("(() => { const card = document.querySelector('{$card}'); const style = getComputedStyle(card); return Math.abs(document.querySelector('{$card} footer').getBoundingClientRect().left - (card.getBoundingClientRect().left + parseFloat(style.borderLeftWidth) + parseFloat(style.paddingLeft))) < 1; })()"))->toBeTrue();

    $page->click($up);
    waitForScript($page, "document.querySelector('{$up}').getAttribute('aria-pressed')", 'true');

    // Drawn anew in the same row, as a pill.
    $page->assertSeeIn($card.' footer [data-testid="post-upvote-count-'.$post->id.'"]', '1')
        ->assertPresent($card.' footer [data-testid="post-voting-pill"]')
        ->assertNoJavaScriptErrors();

    expect(PostVote::query()->sole()->type)->toBe(VoteType::Up);
});
