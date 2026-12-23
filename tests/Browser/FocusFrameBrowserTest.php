<?php

use App\Models\Comment;
use App\Models\Post;

/*
 * A frame around what has the focus is for the keyboard alone, and a comment a link leads to is washed with colour.
 */

/** The frame around what has the focus: its outline and the width of its ring. */
function focusFrame(mixed $page): mixed
{
    return $page->script(<<<'JS'
        () => {
            const style = getComputedStyle(document.activeElement);
            const ring = style.boxShadow === 'none' ? [] : (style.boxShadow.match(/0px 0px 0px (\d+)px/g) ?? []).filter((each) => ! each.endsWith(' 0px'));

            return document.activeElement.matches(':focus-visible') && (style.outlineStyle !== 'none' || ring.length > 0);
        }
    JS);
}

it('leads to a comment with a wash of colour and no frame, though the browser gave it the focus', function (bool $drawnAtOnce) {
    $post = Post::factory()->published()->create();
    $root = Comment::factory()->for($post)->create();
    $replies = Comment::factory()->count(12)->for($post)->create(['parent_id' => $root->id]);
    $comment = $drawnAtOnce ? $root : $replies->last();

    $page = visit(route('posts.show', $post).'#comment-'.$comment->id);

    waitForScript($page, "document.querySelector('#comment-{$comment->id}')?.getAnimations().map((each) => each.animationName).includes('rg-comment-arrived') ?? false");
    // The soft accent behind it while it lasts.
    expect($page->script(<<<JS
        () => {
            const comment = document.querySelector('#comment-{$comment->id}');
            const wash = comment.getAnimations().find((each) => each.animationName === 'rg-comment-arrived');
            wash.pause();
            wash.currentTime = 500;

            return getComputedStyle(comment).backgroundColor;
        }
    JS))->toMatch('/^rgba\(\d+, \d+, \d+, 0\.1/');

    // Gone by itself, once its time is over.
    $page->script("() => { document.querySelector('#comment-{$comment->id}').getAnimations().forEach((each) => each.finish()); return true; }");

    expect($page->script("() => { document.querySelector('#comment-{$comment->id}').focus(); return true; }"))->toBeTrue()
        ->and(focusFrame($page))->toBeFalse()
        ->and($page->script("getComputedStyle(document.querySelector('#comment-{$comment->id}')).backgroundColor"))->toBe('rgba(0, 0, 0, 0)');
})->with(['drawn with the page' => [true], 'asked for by the page' => [false]]);

it('frames what has the focus from the first Tab to the next press of a pointer', function () {
    Post::factory()->published()->create();
    $page = visit(route('feed'));

    $page->script('() => { document.querySelector(\'[data-testid="site-brand"]\').focus(); return true; }');
    expect(focusFrame($page))->toBeFalse();

    $page->keys('[data-testid="site-brand"]', 'Tab');
    waitForScript($page, "document.documentElement.hasAttribute('data-keyboard')");
    expect(focusFrame($page))->toBeTrue();

    $page->click('[data-testid="feed-content-shell"]');
    waitForScript($page, "! document.documentElement.hasAttribute('data-keyboard')");
});
