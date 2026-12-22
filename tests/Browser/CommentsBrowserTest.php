<?php

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Comments\CommentListQuery;

use function Pest\Laravel\actingAs;

it('allows authenticated user to submit a comment', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'title' => 'Browser Comment Test Post',
    ]);

    actingAs($user);

    visit(route('posts.show', $post))
        ->assertPresent('[data-testid="comment-form"]')
        ->type('[data-testid="comment-body"]', 'Browser smoke test comment')
        ->click('[data-testid="comment-submit"]')
        ->waitForText('Browser smoke test comment')
        ->assertSee('Browser smoke test comment')
        ->assertPresent('[data-testid="comment-item"]');

    $this->assertDatabaseHas('comments', [
        'post_id' => $post->id,
        'user_id' => $user->id,
        'body' => 'Browser smoke test comment',
    ]);
});

it('closes a comment\'s menu with Escape or a reply, and the page\'s report dialog it opens with Escape, leaving the post open', function () {
    ProjectSettings::factory()->create([
        'feature_flags' => ['post_detail_overlay_mode' => true],
    ]);
    $post = Post::factory()->published()->create(['title' => 'A post with comments']);
    Comment::factory()->for($post)->for(User::factory())->create(['body' => 'A comment with a menu']);

    actingAs(User::factory()->create());

    $page = visit(route('feed'))
        ->resize(1440, 900)
        ->click('[data-testid="post-card"]')
        ->waitForText('A comment with a menu');

    waitForPostDetailOverlayOpen($page);

    $comment = '[data-testid="post-detail-overlay"] [data-testid="comment-item"]';
    $menuButton = $comment.' button[aria-controls^="comment-actions-"]';
    $shown = fn (string $selector): string => "getComputedStyle(document.querySelector('{$selector}')).display !== 'none'";
    // The menu is drawn into the page only while it is open.
    $menuShown = "document.querySelector('{$comment} [id^=\"comment-actions-\"]') !== null";
    // The page's one report dialog, which the comment's menu opens.
    $reportShown = $shown('[data-testid="report-dialog"] [data-testid="report-modal"]');
    $panelOpen = 'document.querySelector(\'[data-testid="post-detail-overlay"]\').classList.contains(\'translate-x-0\')';

    $page->click($menuButton);
    waitForScript($page, $menuShown);
    $page->keys($menuButton, 'Escape');
    waitForScript($page, $menuShown, false);
    $page->assertScript($panelOpen, true);

    // Reporting is the menu's last step: it closes as the dialog opens.
    $page->click($menuButton)->click($comment.' [data-testid="report-button"]');
    waitForScript($page, $reportShown);
    $page->assertScript($menuShown, false);
    $page->keys('[data-testid="report-dialog"] [data-testid="report-modal"] [data-testid="modal-close"]', 'Escape');
    waitForScript($page, $reportShown, false);
    $page->assertScript($panelOpen, true);

    $page->click($menuButton);
    waitForScript($page, $menuShown);
    $page->click($comment.' button[wire\\:click^="startReply"]');
    waitForScript($page, $menuShown, false);
});

it('shows the rest of a thread on its button and hands the focus to the first reply it brings', function () {
    $post = Post::factory()->published()->create();
    [, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $firstNew = $replies[CommentListQuery::FIRST_REPLIES];

    $page = visit(route('posts.show', $post))
        ->assertSee('Show 2 more replies')
        ->assertDontSee($firstNew->body)
        ->click('[data-testid="show-more-replies"]');

    waitForScript($page, "document.activeElement?.id === 'comment-{$firstNew->id}'");
    $page->assertSee($firstNew->body)
        ->assertSee($replies->last()->body)
        ->assertNotPresent('[data-testid="show-more-replies"]');
});

it('shows and scrolls to a reply past the first few of its thread that a link points at', function () {
    $post = Post::factory()->published()->create();
    [, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $linked = $replies[CommentListQuery::FIRST_REPLIES];

    $page = visit(route('posts.show', $post).'#comment-'.$linked->id);

    waitForScript($page, "document.getElementById('comment-{$linked->id}') !== null");
    $page->assertSee($linked->body)
        // The one between the first few and it still waits behind the button.
        ->assertDontSee($replies->last()->body)
        ->assertSee('Show 1 more reply');
    waitForScript($page, "(() => { const box = document.getElementById('comment-{$linked->id}').getBoundingClientRect(); return box.top >= 0 && box.bottom <= window.innerHeight; })()");
});

it('lets a moderator hide a comment from its menu once the confirm is accepted', function () {
    $post = Post::factory()->published()->create();
    $comment = Comment::factory()->for($post)->create(['body' => 'A comment to take down']);

    actingAs(User::factory()->moderator()->create());

    $page = visit(route('posts.show', $post))
        ->assertSee('A comment to take down');

    // Hiding asks through the browser's own confirm(), which a test cannot
    // answer; what is under test is what happens once the moderator agrees.
    $page->script('() => { window.confirm = () => true; return true; }');

    $page->click("#comment-{$comment->id} button[aria-controls=\"comment-actions-{$comment->id}\"]")
        ->click("#comment-{$comment->id} button[wire\\:click^=\"hideComment\"]")
        ->assertDontSee('A comment to take down');

    expect($comment->fresh()->status)->toBe(CommentStatus::Hidden);
});
