<?php

use App\Enums\PostStatus;
use App\Enums\UserStatus;
use App\Models\Post;
use App\Models\User;
use App\Support\Seo\Indexing;

/*
 * Which pages search engines are asked to leave out (docs/architecture/seo.md,
 * "Indexing"), as production answers them: a private page, a feed address
 * with a choice in it and a profile below the bar get noindex but are still
 * followed; the home page, a post and a profile worth a result get nothing;
 * a post its author deleted is Gone.
 */

beforeEach(function () {
    app()['env'] = 'production';
});

it('leaves the pages for one person out, and keeps following them', function (string $path, bool $member) {
    if ($member) {
        $this->actingAs(User::factory()->create());
    }

    expect($this->get($path)->headers->get(Indexing::HEADER))->toBe('noindex, follow');
})->with([
    'signing in' => ['/login', false],
    'signing up' => ['/register', false],
    'a forgotten password' => ['/forgot-password', false],
    'notification settings' => ['/notifications', false],
    'recently deleted' => ['/account/posts/deleted', true],
    'the account' => ['/profile', true],
]);

it('leaves the feed with a choice in its address out, and keeps the feed and its later pages in', function () {
    config()->set('feed.default_per_page', 1);
    Post::factory()->published()->count(2)->create();

    foreach (['/?search=cat', '/?sort=top', '/?tag=cats', '/?category[]=pets', '/?mode=sfw'] as $faceted) {
        expect($this->get($faceted)->headers->get(Indexing::HEADER))->toBe('noindex, follow', $faceted);
    }

    expect($this->get('/')->headers->has(Indexing::HEADER))->toBeFalse()
        ->and($this->get('/?page=2')->headers->has(Indexing::HEADER))->toBeFalse();
});

it('keeps a post in, and answers Gone for one its author deleted', function () {
    $post = Post::factory()->published()->create();
    $deleted = Post::factory()->authorDeleted()->create();
    $deleted->delete();
    $neverPublic = Post::factory()->authorDeleted(PostStatus::Pending)->create();
    $neverPublic->delete();
    $hidden = Post::factory()->hidden()->create();

    expect($this->get(route('posts.show', $post))->assertOk()->headers->has(Indexing::HEADER))->toBeFalse();

    $this->get(route('posts.show', $deleted->id))->assertStatus(410)->assertSee('data-testid="error-410"', false)
        // Gone, not missing: the post that was there is no longer available.
        ->assertSee('<h1 class="text-xl font-bold text-rg-text">This post is no longer available.</h1>', false)
        ->assertDontSee('Post not found');
    $this->get(route('posts.show', $neverPublic->id))->assertNotFound();
    $this->get(route('posts.show', $hidden->id))->assertNotFound();
});

it('keeps a profile worth a result in, and leaves the rest out', function () {
    $old = now()->subDays(Indexing::PROFILE_NEW_DAYS + 1);
    $worth = User::factory()->create(['username' => 'worth', 'created_at' => $old]);
    Post::factory()->published()->for($worth, 'user')->create();
    $empty = User::factory()->create(['username' => 'empty', 'created_at' => $old]);
    // Every account starts trusted: a new one waits its days all the same.
    $newcomer = User::factory()->create(['username' => 'newcomer']);
    Post::factory()->published()->for($newcomer, 'user')->create();
    $untrusted = User::factory()->create(['username' => 'untrusted', 'created_at' => $old, 'trust_level' => 0]);
    Post::factory()->published()->for($untrusted, 'user')->create();
    $limited = User::factory()->create(['username' => 'limited', 'status' => UserStatus::Limited, 'created_at' => $old]);
    Post::factory()->published()->for($limited, 'user')->create();

    expect($newcomer->trust_level)->toBeGreaterThanOrEqual(1)
        ->and($this->get('/u/worth')->assertOk()->headers->has(Indexing::HEADER))->toBeFalse();

    foreach (['empty', 'newcomer', 'untrusted', 'limited'] as $username) {
        expect($this->get('/u/'.$username)->headers->get(Indexing::HEADER))->toBe('noindex, follow', $username);
    }
});

it('leaves the admin out', function () {
    $this->actingAs(User::factory()->admin()->create());

    expect($this->get('/admin')->headers->get(Indexing::HEADER))->toBe('noindex, follow');
});

it('leaves everything out anywhere but production, and follows nothing there', function () {
    app()['env'] = 'staging';
    Post::factory()->published()->create();

    expect($this->get('/')->headers->get(Indexing::HEADER))->toBe('noindex, nofollow');
});

it('says so on every routed answer anywhere but production: a guard\'s early redirect, a push route, the manifest', function () {
    app()['env'] = 'staging';

    // The Home Screen app's start with a code it cannot use, sent on before any page is drawn.
    $redirect = $this->get('/?source=app&handover=not-a-code');
    $push = $this->postJson('/push/subscriptions/renew', []);

    expect($redirect->isRedirect())->toBeTrue()
        ->and($redirect->headers->get(Indexing::HEADER))->toBe('noindex, nofollow')
        ->and($push->headers->get(Indexing::HEADER))->toBe('noindex, nofollow')
        ->and($this->get('/site.webmanifest')->headers->get(Indexing::HEADER))->toBe('noindex, nofollow');
});

it('leaves a page past a list\'s last out, which shows the last one, and keeps the last one in', function () {
    config()->set('feed.default_per_page', 1);
    Post::factory()->published()->count(2)->create();

    expect($this->get('/?page=99')->assertOk()->headers->get(Indexing::HEADER))->toBe('noindex, follow')
        ->and($this->get('/?page=2')->headers->get(Indexing::HEADER))->toBeNull();
});
