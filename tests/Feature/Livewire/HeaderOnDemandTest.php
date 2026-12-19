<?php

use App\Livewire\Feed\UploadPostForm;
use App\Livewire\Notifications\NotificationBell;
use App\Models\Category;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Notifications\PostCommentedNotification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The upload form and the bell's list in every member's header are drawn the
 * first time they are opened, not on every page
 * (docs/architecture/performance.md, "The upload form and the bell on demand").
 */

it('asks nothing of the database for the header\'s upload form until it is opened', function () {
    Tag::factory()->create(['name' => 'tagged-only-in-the-form']);
    $this->actingAs(User::factory()->create());

    DB::enableQueryLog();
    $html = $this->get(route('feed'))->assertOk()->getContent();
    // The form's own: every tag with its count of posts (the sidebar's few popular tags are another query).
    // Quoted either way: MariaDB quotes names with backticks.
    $tagCounts = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/as [`"]posts_count[`"] from [`"]tags[`"]/', $query['query']) === 1);
    DB::disableQueryLog();

    expect($html)->toContain('data-testid="upload-post-form-loading"')
        ->not->toContain('tagged-only-in-the-form')
        ->and($tagCounts->pluck('query')->all())->toBe([]);

    // Shut, the form asks nothing at all: not its tags, its categories or its rating groups.
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(UploadPostForm::class, ['opened' => false]);
    $asked = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => preg_match('/from [`"](tags|categories|rating_groups)[`"]/', $query) === 1);
    DB::disableQueryLog();

    expect($asked->all())->toBe([]);
});

it('draws the form, its tags and categories, the first time it is opened', function () {
    Category::factory()->create(['name' => 'Opened category']);
    Tag::factory()->hasAttached(Post::factory()->published())->create(['name' => 'opened-tag']);

    Livewire::actingAs(User::factory()->create())
        ->test(UploadPostForm::class, ['opened' => false])
        ->assertSeeHtml('data-testid="upload-post-form-loading"')
        ->assertSet('tags', [])
        ->dispatch('upload-modal-opened')
        ->assertSet('opened', true)
        ->assertDontSeeHtml('data-testid="upload-post-form-loading"')
        ->assertSee('Opened category')
        ->assertSee('opened-tag');
});

it('asks for the bell\'s list the first time it is opened, counting the unread meanwhile', function () {
    $member = User::factory()->create();
    $commenter = User::factory()->create();
    $post = Post::factory()->published()->for($member)->create();
    $member->notify(new PostCommentedNotification($post, Comment::factory()->for($post)->for($commenter)->create(), $commenter));

    $this->actingAs($member);
    DB::enableQueryLog();
    $html = $this->get(route('feed'))->assertOk()->getContent();
    $lists = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/from [`"]notifications[`"]/', $query['query']) === 1 && str_contains($query['query'], 'limit'));
    DB::disableQueryLog();

    expect($html)->toContain('data-testid="notification-unread-count"')
        ->toContain('data-testid="notifications-loading"')
        ->not->toContain('data-testid="notification-item"')
        ->and($lists->pluck('query')->all())->toBe([]);

    Livewire::actingAs($member)
        ->test(NotificationBell::class, ['listShown' => false])
        ->assertDontSeeHtml('data-testid="notification-item"')
        ->call('showList')
        ->assertSeeHtml('data-testid="notification-item"');
});
