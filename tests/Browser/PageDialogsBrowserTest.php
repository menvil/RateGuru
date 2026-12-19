<?php

use App\Enums\ReportReason;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\Report;
use App\Models\User;
use Tests\Browser\Support\ImageFixtures;

use function Pest\Laravel\actingAs;

/*
 * A page carries one share dialog, one picture viewer and one report dialog,
 * and each card opens them for its own post (docs/architecture/performance.md,
 * "One dialog per page"): opened from one card, then from another, the dialog
 * holds the second post, never the first's leftovers.
 */

it('shares the post whose card it was opened from, one card after another', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true]]);
    $older = Post::factory()->published()->create(['title' => 'Older shared post', 'published_at' => now()->subHour()]);
    $newer = Post::factory()->published()->create(['title' => 'Newer shared post', 'published_at' => now()]);

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Older shared post');
    $link = "(document.querySelector('[data-testid=\"share-dialog\"] [data-testid=\"copy-link-fallback-input\"]')?.value ?? '')";

    $page->click("[data-post-id=\"{$newer->id}\"] [data-testid=\"post-card-share\"]");
    waitForScript($page, "{$link}.endsWith('/posts/{$newer->id}')");

    $page->keys('[data-testid="share-dialog"] [data-testid="modal-close"]', 'Escape');
    $page->click("[data-post-id=\"{$older->id}\"] [data-testid=\"post-card-share\"]");
    waitForScript($page, "{$link}.endsWith('/posts/{$older->id}')");
});

it('shows the picture of the card it was opened from, one card after another', function () {
    $first = Post::factory()->published()->create([
        'title' => 'First viewed post',
        'published_at' => now(),
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);
    $second = Post::factory()->published()->create([
        'title' => 'Second viewed post',
        'published_at' => now()->subHour(),
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Second viewed post');
    $shown = fn (Post $post): string => "(() => { const img = document.querySelector('[data-testid=\"post-viewer\"] [data-testid=\"post-card-fullscreen-image\"]'); return !! img && img.checkVisibility() && (img.currentSrc || img.src).includes('".pathinfo($post->imageAsset->path, PATHINFO_FILENAME)."'); })()";

    $page->click("[data-post-id=\"{$first->id}\"] [data-testid=\"post-card-image-open\"]");
    waitForScript($page, $shown($first));

    $page->keys('[data-testid="post-viewer"] [data-testid="modal-close"]', 'Escape');
    $page->click("[data-post-id=\"{$second->id}\"] [data-testid=\"post-card-image-open\"]");
    waitForScript($page, $shown($second));
});

it('reports the post whose card it was opened from, with a fresh form for the next card', function () {
    $first = Post::factory()->published()->create(['title' => 'First reported post', 'published_at' => now()]);
    $second = Post::factory()->published()->create(['title' => 'Second reported post', 'published_at' => now()->subHour()]);
    $member = User::factory()->create();
    actingAs($member);

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Second reported post');
    $dialog = '[data-testid="report-dialog"] [data-testid="report-modal"]';

    foreach ([$first, $second] as $post) {
        $page->click("[data-testid=\"post-actions-menu-{$post->id}\"]")
            ->click("[data-post-id=\"{$post->id}\"] [data-testid=\"report-button\"]");
        waitForScript($page, "document.querySelector('{$dialog} [data-testid=\"report-form\"]')?.checkVisibility() === true");

        $page->click("{$dialog} input[value=\"".ReportReason::Spam->value.'"]')
            ->click("{$dialog} [data-testid=\"report-form\"] button[type=\"submit\"]");
        waitForScript($page, "document.querySelector('{$dialog} [data-testid=\"report-success\"]')?.checkVisibility() === true");

        $page->keys("{$dialog} [data-testid=\"modal-close\"]", 'Escape');
        waitForScript($page, "document.querySelector('{$dialog}').checkVisibility()", false);
    }

    expect(Report::query()->where('reporter_id', $member->id)->pluck('target_id')->sort()->values()->all())
        ->toBe(collect([$first->id, $second->id])->sort()->values()->all());
});

it('takes the focus into the share dialog from the keyboard, and gives it back to the card\'s button', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true]]);
    $post = Post::factory()->published()->create(['title' => 'Shared by keyboard']);

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Shared by keyboard');
    $button = "[data-post-id=\"{$post->id}\"] [data-testid=\"post-card-share\"]";

    $page->script("document.querySelector('{$button}').focus()");
    $page->keys($button, 'Enter');
    waitForScript($page, "!! document.activeElement?.closest('[data-testid=\"share-dialog\"]')");

    $page->keys(':focus', 'Escape');
    waitForScript($page, "document.activeElement === document.querySelector('{$button}')");
});

it('gives the focus back to the menu\'s button when a report dialog opened from it closes', function () {
    $post = Post::factory()->published()->create(['title' => 'Reported by keyboard']);
    actingAs(User::factory()->create());

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Reported by keyboard');
    $toggle = "[data-testid=\"post-actions-menu-{$post->id}\"]";

    $page->click($toggle)->click("[data-post-id=\"{$post->id}\"] [data-testid=\"report-button\"]");
    waitForScript($page, "!! document.activeElement?.closest('[data-testid=\"report-dialog\"]')");

    $page->keys(':focus', 'Escape');
    waitForScript($page, "document.activeElement === document.querySelector('{$toggle}')");
});

it('plays a card\'s video in the page\'s viewer', function () {
    $post = Post::factory()->published()->create(['title' => 'Viewed video', 'image_asset_id' => ImageFixtures::writeVideo()->id]);

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Viewed video');
    $page->click("[data-post-id=\"{$post->id}\"] button[aria-label=\"".__('ui.post.video_open').'"]');

    waitForScript($page, "document.querySelector('[data-testid=\"post-viewer\"] [data-testid=\"post-video\"] video')?.checkVisibility() === true");
    expect($page->script("document.querySelector('[data-testid=\"post-viewer\"] h2').textContent.trim()"))->toBe('Viewed video');
});

it('gives the viewer\'s title a direction of its own only when it has a letter', function (string $title, ?string $dir) {
    $post = Post::factory()->published()->create([
        'title' => $title,
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);

    $page = visit(route('feed'))->resize(1440, 900);
    $page->click("[data-post-id=\"{$post->id}\"] [data-testid=\"post-card-image-open\"]");
    waitForScript($page, "document.querySelector('[data-testid=\"post-viewer\"] h2')?.textContent.trim() === ".json_encode($title));

    expect($page->script("document.querySelector('[data-testid=\"post-viewer\"] h2').getAttribute('dir')"))->toBe($dir);
})->with([
    'words' => ['A titled picture', 'auto'],
    // As WrittenText decides: no letter, the page's own direction.
    'no letter' => ['100% 2024!', null],
]);

it('shows neither the last post\'s share links nor its picture when opening another fails on the way', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true]]);
    $first = Post::factory()->published()->create(['title' => 'First of two', 'published_at' => now(), 'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id]);
    $second = Post::factory()->published()->create(['title' => 'Second of two', 'published_at' => now()->subHour(), 'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id]);

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Second of two');
    $failNextRequest = failNextLivewireCall('show');

    // The first post's share links, then the second asked for while the connection is down.
    $page->click("[data-post-id=\"{$first->id}\"] [data-testid=\"post-card-share\"]");
    waitForScript($page, "(document.querySelector('[data-testid=\"share-dialog\"] [data-testid=\"copy-link-fallback-input\"]')?.value ?? '').endsWith('/posts/{$first->id}')");
    $page->keys('[data-testid="share-dialog"] [data-testid="modal-close"]', 'Escape');
    $page->script($failNextRequest);
    $page->script("window.dispatchEvent(new CustomEvent('open-share', { detail: { postId: {$second->id} } }))");

    proveNothingHappensFor($page, 1, 'the first post\'s share links shown for the second');
    expect($page->script("document.querySelector('[data-testid=\"share-dialog\"] [data-testid=\"share-dialog-answer\"]').checkVisibility()"))->toBeFalse()
        ->and($page->script("document.querySelector('[data-testid=\"share-dialog\"] [data-testid=\"share-dialog-loading\"]').checkVisibility()"))->toBeTrue();

    // The same for the picture viewer.
    $page->keys('[data-testid="share-dialog"] [data-testid="modal-close"]', 'Escape');
    $page->click("[data-post-id=\"{$first->id}\"] [data-testid=\"post-card-image-open\"]");
    waitForScript($page, "document.querySelector('[data-testid=\"post-viewer\"] [data-testid=\"post-viewer-answer\"] img')?.checkVisibility() === true");
    $page->keys('[data-testid="post-viewer"] [data-testid="modal-close"]', 'Escape');
    $page->script($failNextRequest);
    $page->script("window.dispatchEvent(new CustomEvent('open-post-viewer', { detail: { postId: {$second->id}, title: 'Second of two' } }))");

    proveNothingHappensFor($page, 1, 'the first post\'s picture shown under the second\'s title');
    expect($page->script("document.querySelector('[data-testid=\"post-viewer\"] [data-testid=\"post-viewer-answer\"]').checkVisibility()"))->toBeFalse();
});

it('offers no report form for the last post when opening the dialog for another fails on the way', function () {
    $first = Post::factory()->published()->create(['title' => 'First reported', 'published_at' => now()]);
    $second = Post::factory()->published()->create(['title' => 'Second reported', 'published_at' => now()->subHour()]);
    actingAs(User::factory()->create());

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Second reported');
    $form = '[data-testid="report-dialog"] [data-testid="report-dialog-form"]';

    $page->script("window.dispatchEvent(new CustomEvent('open-report', { detail: { type: 'post', id: {$first->id} } }))");
    waitForScript($page, "document.querySelector('{$form}')?.checkVisibility() === true");
    $page->keys('[data-testid="report-dialog"] [data-testid="modal-close"]', 'Escape');

    $page->script(failNextLivewireCall('open'));
    $page->script("window.dispatchEvent(new CustomEvent('open-report', { detail: { type: 'post', id: {$second->id} } }))");

    proveNothingHappensFor($page, 1, 'the first post\'s report form offered for the second');
    expect($page->script("document.querySelector('{$form}').checkVisibility()"))->toBeFalse();
});

it('shows nothing of an earlier opening when the same post\'s dialogs are opened again and that fails on the way', function () {
    // Hidden elsewhere between the two openings, or simply not answered: the second opening is not the first.
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true]]);
    $post = Post::factory()->published()->create(['title' => 'Opened twice', 'published_at' => now(), 'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id]);
    actingAs(User::factory()->create());

    $page = visit(route('feed'))->resize(1440, 900)->assertSee('Opened twice');
    $dialogs = [
        ['share-dialog', 'open-share', "{ postId: {$post->id} }", 'show', 'share-dialog-answer', 'share-dialog-loading'],
        ['post-viewer', 'open-post-viewer', "{ postId: {$post->id}, title: 'Opened twice' }", 'show', 'post-viewer-answer', 'post-viewer-loading'],
        ['report-dialog', 'open-report', "{ type: 'post', id: {$post->id} }", 'open', 'report-dialog-form', 'report-dialog-loading'],
    ];

    foreach ($dialogs as [$dialog, $event, $detail, $method, $answer, $loading]) {
        $shown = "document.querySelector('[data-testid=\"{$dialog}\"] [data-testid=\"{$answer}\"]')";

        $page->script("window.dispatchEvent(new CustomEvent('{$event}', { detail: {$detail} }))");
        waitForScript($page, "{$shown}?.checkVisibility() === true");
        $page->keys("[data-testid=\"{$dialog}\"] [data-testid=\"modal-close\"]", 'Escape');
        waitForScript($page, "{$shown}?.checkVisibility() !== true");

        $page->script(failNextLivewireCall($method));
        $page->script("window.dispatchEvent(new CustomEvent('{$event}', { detail: {$detail} }))");

        proveNothingHappensFor($page, 1, "the earlier opening's answer shown in {$dialog}");
        // Opened again — its placeholder on screen — and nothing of the earlier opening in it.
        expect($page->script("document.querySelector('[data-testid=\"{$dialog}\"] [data-testid=\"{$loading}\"]').checkVisibility()"))->toBeTrue("{$dialog} did not open again")
            ->and($page->script("{$shown}.checkVisibility()"))->toBeFalse("{$dialog} showed what its earlier opening answered");
        $page->keys("[data-testid=\"{$dialog}\"] [data-testid=\"modal-close\"]", 'Escape');
    }
});
