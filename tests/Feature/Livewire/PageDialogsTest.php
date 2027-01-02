<?php

use App\Enums\PostStatus;
use App\Livewire\Posts\PostShareDialog;
use App\Livewire\Posts\PostViewer;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\View\AppLayoutData;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

/*
 * The page's one share dialog, picture viewer and report dialog
 * (docs/architecture/performance.md, "One dialog per page"): the first two are
 * on the pages with post cards alone. A browser can ask them for any post, so
 * they keep the rules of the post's own page themselves — a post that is not
 * public, and any post for a guest while guests may not view the site, leaves
 * them empty.
 */

beforeEach(function () {
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'show_share_buttons' => true, 'show_saved_posts' => true]])->save();
    app(ProjectSettingsManager::class)->flush();
});

it('shows a guest nothing of a post while guests may not view the site', function (string $dialog, string $mark) {
    $settings = ProjectSettings::query()->findOrFail(1);
    $settings->forceFill(['feature_flags' => [...$settings->feature_flags, 'allow_guest_viewing' => false]])->save();
    app(ProjectSettingsManager::class)->flush();
    $post = Post::factory()->published()->withImage(path: 'posts/1/dish.jpg')->create(['title' => 'Kept from guests']);

    Livewire::test($dialog)
        ->call('show', $post->id, 1)
        ->assertDontSeeHtml($mark)
        ->assertDontSee('Kept from guests');

    // A member sees it, as on the post's own page.
    Livewire::actingAs(User::factory()->create())
        ->test($dialog)
        ->call('show', $post->id, 2)
        ->assertSeeHtml($mark);
})->with([
    'the share dialog' => [PostShareDialog::class, 'data-testid="share-buttons"'],
    'the viewer' => [PostViewer::class, 'data-testid="post-card-fullscreen-image"'],
]);

it('draws what a card opens on the pages with post cards alone', function (string $where, bool $cards) {
    // The member's own post, and saved by them: each page of cards has one.
    $member = User::factory()->create(['username' => 'cardholder']);
    $post = Post::factory()->published()->create(['user_id' => $member->id]);
    PostSave::factory()->create(['user_id' => $member->id, 'post_id' => $post->id]);
    $this->actingAs($member);

    $page = $this->get(match ($where) {
        'the feed' => route('feed'),
        'the SFW feed' => route('feed.sfw'),
        'a profile' => route('profile.show', ['username' => 'cardholder']),
        'the saved posts' => route('saved-posts.index'),
        'the post\'s own page' => route('posts.show', $post),
        'a static page' => route('pages.privacy'),
        'a game' => route('games.play', ['slug' => tap(publishableGameDraft(2), fn (array $draft) => liveGame($draft))['game']->slug]),
    })->assertOk();

    foreach (['share-dialog', 'post-viewer', 'post-detail-overlay-host', 'post-detail-overlay-backdrop-root'] as $dialog) {
        // Whether the feed has the panel is the view mode's to say: its split view draws a selected post itself.
        if (str_contains($where, 'feed') && str_starts_with($dialog, 'post-detail')) {
            continue;
        }

        $cards ? $page->assertSee('data-testid="'.$dialog.'"', false) : $page->assertDontSee('data-testid="'.$dialog.'"', false);
    }
})->with([
    ['the feed', true],
    ['the SFW feed', true],
    ['a profile', true],
    ['the saved posts', true],
    ['the post\'s own page', false],
    ['a static page', false],
    ['a game', false],
]);

it('writes the page\'s content before what opens over it', function (string $where) {
    $post = Post::factory()->published()->create();
    $html = (string) $this->get(match ($where) {
        'the feed' => route('feed'),
        'the post\'s own page' => route('posts.show', $post),
        'a game' => route('games.play', ['slug' => tap(publishableGameDraft(2), fn (array $draft) => liveGame($draft))['game']->slug]),
    })->assertOk()->getContent();

    $content = strpos($html, '</main>');
    $dialogs = collect(['auth-modal-root', 'mobile-nav-drawer', 'post-detail-overlay-host', 'post-detail-overlay-backdrop-root'])
        ->map(fn (string $dialog): int|false => strpos($html, 'data-testid="'.$dialog.'"'))
        ->reject(fn (int|false $at): bool => $at === false);

    expect($content)->not->toBeFalse()
        ->and($dialogs)->not->toBeEmpty()
        ->and($dialogs->min())->toBeGreaterThan($content);
})->with(['the feed', 'the post\'s own page', 'a game']);

it('knows every page that draws post cards', function () {
    $views = collect(File::allFiles(resource_path('views')))
        ->filter(fn (SplFileInfo $view): bool => str_contains((string) file_get_contents($view->getPathname()), '<x-feed.post-card'))
        ->map(fn (SplFileInfo $view): string => str_replace(resource_path('views').'/', '', $view->getPathname()))
        // The developers' page of parts opens nothing.
        ->reject(fn (string $view): bool => str_starts_with($view, 'dev/'))
        ->sort()->values()->all();

    // A view added here belongs to a page whose route AppLayoutData::ROUTES_WITH_POST_CARDS must name: without it the
    // card's Share, its picture and its panel open nothing there.
    expect($views)->toBe([
        'livewire/feed/partials/cards.blade.php',
        'livewire/profile/profile-page.blade.php',
        'livewire/saved-posts/saved-posts-page.blade.php',
    ])->and(AppLayoutData::ROUTES_WITH_POST_CARDS)->toBe(['feed', 'feed.sfw', 'profile.show', 'saved-posts.index']);
});

it('shows no picture of a post that is not public', function () {
    $draft = Post::factory()->draft()->withImage(path: 'posts/1/draft.jpg')->create(['title' => 'Not out yet']);

    Livewire::test(PostViewer::class)
        ->call('show', $draft->id, 3)
        ->assertSet('postId', null)
        ->assertDontSeeHtml('data-testid="post-card-fullscreen-image"')
        ->assertDontSee('Not out yet');
});

it('puts the report dialog on a member\'s pages only', function () {
    $this->get(route('feed'))->assertOk()->assertDontSee('data-testid="report-dialog"', false);

    $this->actingAs(User::factory()->create())
        ->get(route('feed'))->assertOk()->assertSee('data-testid="report-dialog"', false);
});

it('draws no post that is not public, nor one hidden since, whatever id the browser sets', function (string $dialog, string $mark) {
    $draft = Post::factory()->draft()->withImage(path: 'posts/1/draft.jpg')->create(['title' => 'A draft']);

    // Set straight into the component, as a browser can: the drawing refuses it, not only show().
    Livewire::test($dialog)
        ->set('postId', $draft->id)
        ->assertDontSeeHtml($mark)
        ->assertDontSee('A draft');

    $post = Post::factory()->published()->withImage(path: 'posts/1/live.jpg')->create(['title' => 'Live for now']);
    $component = Livewire::test($dialog)->call('show', $post->id, 4)->assertSeeHtml($mark);

    $post->forceFill(['status' => PostStatus::Hidden])->save();

    $component->call('show', $post->id, 5)->assertDontSeeHtml($mark)->assertSet('postId', null);
})->with([
    'the share dialog' => [PostShareDialog::class, 'data-testid="share-buttons"'],
    'the viewer' => [PostViewer::class, 'data-testid="post-card-fullscreen-image"'],
]);

it('tells a guest kept out nothing of whether a post is public', function (string $dialog) {
    $settings = ProjectSettings::query()->findOrFail(1);
    $settings->forceFill(['feature_flags' => [...$settings->feature_flags, 'allow_guest_viewing' => false]])->save();
    app(ProjectSettingsManager::class)->flush();

    $public = Post::factory()->published()->create();
    $draft = Post::factory()->draft()->create();

    // The same answer for both: the id asked for, and no post.
    Livewire::test($dialog)->call('show', $public->id, 6)->assertSet('postId', null)->assertSet('requestedId', $public->id);
    Livewire::test($dialog)->call('show', $draft->id, 7)->assertSet('postId', null)->assertSet('requestedId', $draft->id);
})->with([
    'the share dialog' => [PostShareDialog::class],
    'the viewer' => [PostViewer::class],
]);
