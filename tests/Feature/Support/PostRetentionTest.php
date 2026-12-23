<?php

use App\Actions\Posts\DeletePostAction;
use App\Models\Post;
use App\Models\User;
use App\Services\Posts\PostRetentionPurgeService;
use App\Support\Posts\PostRetention;

/*
 * Fail-closed retention resolution: a misconfigured
 * posts.author_delete_retention_days must stop every retention computation
 * with an exception — it must never silently collapse to 0 and feed an
 * immediate destructive purge.
 */

it('accepts valid retention values', function (mixed $configured, int $expected) {
    config(['posts.author_delete_retention_days' => $configured]);

    expect(PostRetention::days())->toBe($expected);
})->with([
    'integer zero' => [0, 0],
    'integer thirty' => [30, 30],
    'env-style string' => ['30', 30],
    'env-style zero string' => ['0', 0],
    'leading zeroes' => ['030', 30],
]);

it('fails closed on invalid retention values', function (mixed $configured) {
    config(['posts.author_delete_retention_days' => $configured]);

    expect(fn () => PostRetention::days())->toThrow(InvalidArgumentException::class);
})->with([
    'negative integer' => [-1],
    'negative env string' => ['-30'],
    'non-numeric env string' => ['foo'],
    'float-like string' => ['1.5'],
    'null' => [null],
    'beyond PHP_INT_MAX' => ['9223372036854775808'],
    'far beyond PHP_INT_MAX' => ['99999999999999999999999'],
]);

it('stops the purge service instead of purging immediately on bad config', function (mixed $configured) {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();
    app(DeletePostAction::class)->handle($owner, $post);

    config(['posts.author_delete_retention_days' => $configured]);

    expect(fn () => app(PostRetentionPurgeService::class)->purge($post->id))
        ->toThrow(InvalidArgumentException::class);

    expect(Post::withTrashed()->find($post->id))->not->toBeNull();
})->with([
    'negative' => [-30],
    'non-numeric' => ['foo'],
]);

it('fails the posts:purge run cleanly on bad config without touching any post', function () {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();
    app(DeletePostAction::class)->handle($owner, $post);

    config(['posts.author_delete_retention_days' => 'foo']);

    $this->artisan('posts:purge')->assertFailed();

    expect(Post::withTrashed()->find($post->id))->not->toBeNull();
});

it('refuses even an explicit --older-than override while the configured retention cannot be read', function () {
    // As the comment and moderation purges do: whether an override is shorter
    // than the configured window — and so needs --force — cannot be told
    // from a broken value, so the run fails closed until the config is fixed.
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();
    app(DeletePostAction::class)->handle($owner, $post);
    Post::withTrashed()->whereKey($post->id)->update(['deleted_at' => now()->subDays(40)]);

    config(['posts.author_delete_retention_days' => 'foo']);

    $this->artisan('posts:purge --older-than=30 --force')->assertFailed();

    expect(Post::withTrashed()->find($post->id))->not->toBeNull();
});

it('fails closed for the restore boundary as well', function () {
    $owner = User::factory()->create();
    $post = Post::factory()->published()->for($owner)->create();
    app(DeletePostAction::class)->handle($owner, $post);

    config(['posts.author_delete_retention_days' => -30]);

    $trashed = Post::withTrashed()->findOrFail($post->id);

    // Neither "expired" nor "restorable": the computation itself refuses.
    expect(fn () => $trashed->isAuthorRestorable())->toThrow(InvalidArgumentException::class);
});
