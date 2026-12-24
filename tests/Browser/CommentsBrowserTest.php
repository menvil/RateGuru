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
    $page->click($comment.' [data-testid="comment-reply"]');
    waitForScript($page, $menuShown, false);
});

it('puts the cursor in the reply\'s field when Reply is pressed, and keeps what is written when it is pressed again', function (bool $phone) {
    $post = Post::factory()->published()->create();
    [$first, $second] = Comment::factory()->count(2)->for($post)->create()->all();
    actingAs(User::factory()->create());

    $page = visit(route('posts.show', $post))->assertVisible("#comment-{$second->id}");
    $focusedReply = 'document.activeElement.dataset.replyField';

    if ($phone) {
        $page->script("() => { const ask = window.matchMedia.bind(window); window.matchMedia = (query) => query === '(pointer: coarse)' ? { matches: true } : ask(query); return true; }");
    }

    // In the very tap a phone has a field to keep its keyboard up for; elsewhere the focus stays where it is.
    expect($page->script("() => { document.querySelector('#comment-{$second->id} [data-testid=\"comment-reply\"]').click(); const held = document.activeElement; if (held.tagName === 'INPUT') { held.value = 'Yes, '; } return held.tagName; }"))
        ->toBe($phone ? 'INPUT' : 'BODY');
    waitForScript($page, $focusedReply, (string) $second->id);
    $page->assertScript("document.querySelectorAll('input[aria-hidden=\"true\"][style*=\"opacity\"]').length", 0);

    // What was typed before the field was there is in it, and goes to the server with the rest.
    $written = $phone ? 'Yes, ' : '';
    $page->assertValue('[data-testid="reply-form"] input[name="replyBody"]', $written)
        ->assertScript("Livewire.find(document.querySelector('[data-testid=\"comments-section\"]').closest('[wire\\\\:id]').getAttribute('wire:id')).get('replyBody')", $written);

    $page->type('[data-testid="reply-form"] input[name="replyBody"]', 'Half a reply')
        ->click("#comment-{$second->id} [data-testid=\"comment-reply\"]");
    waitForScript($page, $focusedReply, (string) $second->id);
    $page->assertValue('[data-testid="reply-form"] input[name="replyBody"]', 'Half a reply');

    // Another comment's Reply moves it there.
    $page->click("#comment-{$first->id} [data-testid=\"comment-reply\"]");
    waitForScript($page, $focusedReply, (string) $first->id);
})->with(['at a computer' => [false], 'on a phone' => [true]]);

it('puts a member\'s cursor in the comment field from the comment button of a post, and leaves a guest to read', function (string $where, bool $member) {
    // The feed opens a post beside itself, unless it opens it in a panel over the page.
    ProjectSettings::factory()->create(['feature_flags' => ['post_detail_overlay_mode' => $where !== 'its card, beside the feed']]);
    $post = Post::factory()->published()->create();
    Comment::factory()->for($post)->create();

    if ($member) {
        actingAs(User::factory()->create());
    }

    $page = visit($where === 'its page' ? route('posts.show', $post) : route('feed'))->resize(1440, 900);
    $button = '[data-testid="post-card"][data-post-id="'.$post->id.'"] button:has([data-comments-count])';

    if ($where === 'its page') {
        $page->click('[data-testid="post-show-comments-scroll"]');
    } elseif ($where === 'its card, beside the feed') {
        $page->click($button);
    } elseif ($where === 'its card, over the feed') {
        waitForPostDetailOverlay($page);
        $page->click($button);
    } else {
        openPostInOverlay($page, $post);
        $page->click('[data-testid="post-detail-overlay"] [data-testid="post-drawer-comments"]');
    }

    if ($member) {
        waitForScript($page, 'document.activeElement.dataset.testid', 'comment-body');

        return;
    }

    $page->assertVisible('[data-testid="comment-body"]');
    proveNothingHappensFor($page, 0.6, 'the cursor going into a field that takes nothing from a guest')
        ->assertScript('document.activeElement.dataset.testid !== "comment-body"');
})->with(['its page', 'its card, beside the feed', 'its card, over the feed', 'its panel'])->with(['a member' => [true], 'a guest' => [false]]);

it('leaves the cursor to a member who went on to search while the post was opening', function () {
    $post = Post::factory()->published()->create();
    actingAs(User::factory()->create());

    $page = visit(route('feed'))->resize(1440, 900)->assertPresent('[data-testid="post-card"][data-post-id="'.$post->id.'"]');
    $page->script("() => { document.querySelector('[data-testid=\"post-card\"] button:has([data-comments-count])').click(); const search = [...document.querySelectorAll('header input[type=\"search\"], header input[name=\"q\"]')].find((field) => field.checkVisibility()); search.dataset.typedIn = 'yes'; search.focus(); return true; }");
    waitForScript($page, "!! document.querySelector('[data-testid=\"post-detail-column\"] [data-comment-field]')");

    proveNothingHappensFor($page, 0.6, 'the comment field taking the cursor from the search')
        ->assertScript('document.activeElement.dataset.typedIn', 'yes');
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

it('lets the replies a thread\'s button brings be voted on and moderated, and keeps them when the section is drawn again', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $firstNew = $replies[CommentListQuery::FIRST_REPLIES];
    $lastNew = $replies->last();
    $shown = $replies->first();

    actingAs(User::factory()->moderator()->create());

    $page = visit(route('posts.show', $post));

    // A reply shown from the start stays the element it was drawn as, through
    // the button's answer and the section drawn again.
    $page->script("() => { document.getElementById('comment-{$shown->id}').rgDrawnOnce = true; return true; }");
    $page->click('[data-testid="show-more-replies"]');

    waitForScript($page, "document.activeElement?.id === 'comment-{$firstNew->id}'");
    waitForScript($page, "document.getElementById('comment-{$shown->id}')?.rgDrawnOnce === true");

    // A vote on a reply the button brought reaches it, and its buttons say so.
    $upOn = fn (Comment $reply): string => "#comment-{$reply->id} [data-testid=\"comment-voting\"] button[aria-label=\"Vote up\"]";
    $page->click($upOn($firstNew));
    waitForScript($page, "document.querySelector('{$upOn($firstNew)}')?.dataset.state === 'active'");

    // Its menu is the section's: it opens, and offers the moderator's hide.
    $page->click("#comment-{$lastNew->id} button[aria-controls=\"comment-actions-{$lastNew->id}\"]");
    waitForScript($page, "document.querySelector('#comment-actions-{$lastNew->id} button[wire\\\\:click^=\"hideComment\"]') !== null");
    $page->click('body');

    // A new order draws the section again: the thread is still whole, with
    // the vote as it was, and nothing it showed was drawn anew.
    $page->click('[data-testid="comments-sort-trigger"]')
        ->click('[data-testid="comments-sort-menu"] button[wire\\:click="setCommentSort(\'newest\')"]');
    waitForScript($page, "document.querySelector('[data-testid=\"comments-sort-trigger\"]').textContent.trim() === 'Newest'");

    $page->assertSee($lastNew->body)
        ->assertNotPresent('[data-testid="show-more-replies"]');
    waitForScript($page, "document.querySelector('{$upOn($firstNew)}')?.dataset.state === 'active'");
    waitForScript($page, "document.getElementById('comment-{$shown->id}')?.rgDrawnOnce === true");
    waitForScript($page, "document.querySelectorAll('#comment-replies-{$root->id} > article').length === ".$replies->count());

    expect($firstNew->fresh()->upvotes_count)->toBe(1);

    // Hiding one of them from its menu takes it from the page. The confirm is the browser's own, which a test cannot
    // answer; what is under test is what happens once the moderator agrees.
    $page->script('() => { window.confirm = () => true; return true; }');
    $page->click("#comment-{$lastNew->id} button[aria-controls=\"comment-actions-{$lastNew->id}\"]")
        ->click("#comment-{$lastNew->id} button[wire\\:click^=\"hideComment\"]")
        ->assertDontSee($lastNew->body);

    expect($lastNew->fresh()->status)->toBe(CommentStatus::Hidden);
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

it('lists the threads up to one a link points at past the first ones, and scrolls to it', function () {
    $post = Post::factory()->published()->create();
    $linked = Comment::factory()->for($post)->create(['body' => 'The thread far down.', 'created_at' => now()->subWeek()]);
    foreach (range(1, 7) as $thread) {
        Comment::factory()->for($post)->create(['created_at' => now()->subDays($thread)]);
    }

    $page = visit(route('posts.show', $post).'#comment-'.$linked->id);

    waitForScript($page, "document.getElementById('comment-{$linked->id}') !== null");
    $page->assertSee('The thread far down.');
    waitForScript($page, "(() => { const box = document.getElementById('comment-{$linked->id}').getBoundingClientRect(); return box.top >= 0 && box.bottom <= window.innerHeight; })()");
});

it('shows and scrolls to a reply a link points at under a thread past the first ones, past that thread\'s first replies', function () {
    $post = Post::factory()->published()->create();
    [$root, $replies] = threadWithReplies($post, CommentListQuery::FIRST_REPLIES + 2);
    $root->update(['created_at' => now()->subWeek()]);
    foreach (range(1, 6) as $thread) {
        Comment::factory()->for($post)->create(['created_at' => now()->subDays($thread)]);
    }
    $linked = $replies[CommentListQuery::FIRST_REPLIES];

    $page = visit(route('posts.show', $post).'#comment-'.$linked->id);

    waitForScript($page, "document.getElementById('comment-{$linked->id}') !== null");
    $page->assertSee($linked->body)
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
