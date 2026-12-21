<?php

use App\Models\Post;
use App\Models\User;
use Tests\Browser\Support\MobileViewports;

use function Pest\Laravel\actingAs;

dataset('phone widths', [
    '375' => [MobileViewports::SMALL_MOBILE],
    '360' => [MobileViewports::NARROWEST_MOBILE],
]);

it('does not horizontally overflow on mobile feed', function (array $viewport) {
    Post::factory()->published()->create([
        'title' => 'Mobile Overflow Smoke Post',
    ]);

    $page = visit(route('feed'))->resize(...$viewport);

    waitForViewportSize($page, ...$viewport);

    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($overflow)->toBeLessThanOrEqual(1);
})->with('phone widths');

it('does not horizontally overflow on mobile post show', function (array $viewport) {
    $post = Post::factory()->published()->create([
        'title' => 'Mobile Overflow Post Show',
    ]);

    $page = visit(route('posts.show', $post))->resize(...$viewport);

    waitForViewportSize($page, ...$viewport);

    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($overflow)->toBeLessThanOrEqual(1);
})->with('phone widths');

it('does not horizontally overflow on login', function (array $viewport) {
    $page = visit(route('login'))->resize(...$viewport);

    waitForViewportSize($page, ...$viewport);

    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($overflow)->toBeLessThanOrEqual(1);
})->with('phone widths');

it('does not horizontally overflow on register', function (array $viewport) {
    $page = visit(route('register'))->resize(...$viewport);

    waitForViewportSize($page, ...$viewport);

    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($overflow)->toBeLessThanOrEqual(1);
})->with('phone widths');

it('does not horizontally overflow on profile', function (array $viewport) {
    $user = User::factory()->create(['username' => 'overflow_smoke_user']);

    actingAs($user);

    $page = visit(route('profile.show', $user->username))->resize(...$viewport);

    waitForViewportSize($page, ...$viewport);

    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($overflow)->toBeLessThanOrEqual(1);
})->with('phone widths');
