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
    $components = json_decode($updates['bodies'][0], true)['components'];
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
    waitForScript($page, 'document.querySelector(\'[data-testid="rating-option-'.$post->id.'-'.$type[1]->id.'"]\').disabled');

    // Only the question answered waits: the other is free, and so are the arrows.
    $page->assertAttributeContains('[data-testid="rating-option-'.$post->id.'-'.$type[1]->id.'"]', 'class', 'opacity-60')
        ->assertEnabled('[data-testid="rating-option-'.$post->id.'-'.$attribute->id.'"]')
        ->assertEnabled($down);

    $page->script('window.releaseLivewire()');
    waitForScript($page, 'document.querySelector(\'[data-testid="rating-option-'.$post->id.'-results"]\') !== null');

    $page->assertNoJavaScriptErrors();
});
