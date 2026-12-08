<?php

use App\Models\Post;
use App\Models\WaitingVote;

/*
 * A guest's votes as a person meets them (docs/architecture/guest-votes.md): cast without an account, counted at
 * the bottom of the page, and listed above the sign-in that counts them — a sheet from the bottom on a phone,
 * upright or on its side, and the dialog in the middle of a wider screen.
 */

/** Where the sign-in dialog's panel is once it has come up, and how big the screen is. */
const GUEST_VOTES_PANEL_BOX = '(async () => { const panel = document.querySelector(\'[data-testid="auth-modal"] [data-modal-panel]\'); await Promise.all(panel.getAnimations().map((animation) => animation.finished)); const box = panel.getBoundingClientRect(); return { bottom: Math.round(box.bottom), width: Math.round(box.width), screenHeight: window.innerHeight, screenWidth: window.innerWidth }; })()';

beforeEach(fn () => turnGuestVotesOn());

it('lets a guest on a phone vote, counts the votes at the bottom, and brings the sign-in up from below at the third', function () {
    $posts = Post::factory()->published()->count(3)->create();

    $page = visit(route('feed'))->resize(390, 844);

    foreach ($posts as $post) {
        $page->click('[data-testid="post-upvote-button-'.$post->id.'"]')
            ->assertVisible('[data-testid="post-waiting-mark-'.$post->id.'"]');
    }

    $page->assertVisible('[data-testid="waiting-votes-summary"]')
        ->assertSeeIn('[data-testid="waiting-votes-summary"]', 'Your 3 votes are waiting')
        ->assertVisible('[data-testid="auth-modal"] [data-modal-handle]');

    $box = $page->script(GUEST_VOTES_PANEL_BOX);

    expect($box['bottom'])->toBe($box['screenHeight'])
        ->and($box['width'])->toBe($box['screenWidth'])
        ->and(WaitingVote::query()->count())->toBe(3);

    $page->click('[data-testid="auth-modal"] [data-testid="modal-close"]')
        ->assertVisible('[data-testid="waiting-votes-bar"]')
        ->assertSeeIn('[data-testid="waiting-votes-bar"]', '3 votes waiting')
        ->assertNoJavaScriptErrors();
});

it('brings the sign-in up from below on a phone on its side, and puts it in the middle of a wider screen', function () {
    $post = Post::factory()->published()->create();

    $page = visit(route('feed'))->resize(844, 390);
    $page->click('[data-testid="post-upvote-button-'.$post->id.'"]')
        ->click('[data-testid="waiting-votes-bar"]')
        ->assertVisible('[data-testid="waiting-votes-summary"]');

    $sideways = $page->script(GUEST_VOTES_PANEL_BOX);

    expect($sideways['bottom'])->toBe($sideways['screenHeight'])
        ->and($sideways['width'])->toBe(560);

    $page = visit(route('feed'))->resize(1280, 800);
    $page->click('[data-testid="waiting-votes-bar"]')
        ->assertVisible('[data-testid="waiting-votes-summary"]')
        ->assertMissing('[data-testid="auth-modal"] [data-modal-handle]');

    $wide = $page->script(GUEST_VOTES_PANEL_BOX);

    expect($wide['bottom'])->toBeLessThan($wide['screenHeight'] - 20)
        ->and($wide['width'])->toBeLessThan(500);

    $page->assertNoJavaScriptErrors();
});
