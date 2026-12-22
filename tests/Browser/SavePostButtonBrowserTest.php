<?php

use App\Models\Post;
use App\Models\PostSave;
use App\Models\ProjectSettings;
use App\Models\User;

use function Pest\Laravel\actingAs;

it('says a Save press got no answer when the connection dropped, and saves on the next press once it is back', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $post = Post::factory()->published()->create(['title' => 'A post to save offline']);
    $reader = User::factory()->create();
    actingAs($reader);
    $page = visit(route('feed'))->assertSee('A post to save offline');
    $button = '[data-testid="post-card"] [data-testid="save-post-button"]';
    $status = '[data-testid="post-card"] [data-testid="save-post-no-connection"]';
    $shown = "getComputedStyle(document.querySelector('{$status}')).display !== 'none'";
    waitForScript($page, $shown, false);

    // The connection drops: every request fails the way a fetch does offline.
    $page->script(<<<'JS'
        (() => {
            window.rgOnlineFetch = window.fetch;
            window.rgUnanswered = 0;
            window.fetch = () => {
                window.rgUnanswered++;

                return Promise.reject(new TypeError('Failed to fetch'));
            };
        })()
    JS);
    $page->click($button);

    waitForScript($page, $shown);
    expect($page->script("document.querySelector('{$button}').getAttribute('aria-pressed')"))->toBe('false')
        ->and($page->script('window.rgUnanswered'))->toBe(1)
        ->and(PostSave::query()->count())->toBe(0);

    // Back online, the person presses again: the press goes, and the note goes with it.
    $page->script('window.fetch = window.rgOnlineFetch');
    $page->click($button);

    waitForScript($page, "document.querySelector('{$button}').getAttribute('aria-pressed') === 'true'");
    waitForScript($page, $shown, false);
    expect($page->script('window.rgUnanswered'))->toBe(1)
        ->and(PostSave::query()->where('user_id', $reader->id)->where('post_id', $post->id)->exists())->toBeTrue();
});

it('lets the no-connection note go once the post is saved from its other button', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    Post::factory()->published()->create(['title' => 'A post saved from the panel']);
    actingAs(User::factory()->create());
    $page = visit(route('feed'))->resize(1440, 900)->assertSee('A post saved from the panel');
    $card = '[data-testid="post-card"] [data-testid="save-post-button"]';
    $panel = '[data-testid="post-detail-column"] [data-testid="save-post-button"]';
    $shown = "getComputedStyle(document.querySelector('[data-testid=\"post-card\"] [data-testid=\"save-post-no-connection\"]')).display !== 'none'";

    $page->script(<<<'JS'
        (() => {
            window.rgOnlineFetch = window.fetch;
            window.fetch = () => Promise.reject(new TypeError('Failed to fetch'));
        })()
    JS);
    $page->click($card);
    waitForScript($page, $shown);

    // Back online, the reader saves it from the open panel instead: the card's button hears of it, and its note goes.
    $page->script('window.fetch = window.rgOnlineFetch');
    $page->click('[data-testid="post-card"] [data-testid="post-card-link"]');
    waitForScript($page, "document.querySelector('{$panel}') !== null");
    $page->click($panel);

    waitForScript($page, "document.querySelector('{$card}').getAttribute('aria-pressed') === 'true'");
    waitForScript($page, $shown, false);
});
