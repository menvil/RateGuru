<?php

use App\Enums\PostStatus;
use App\Livewire\Posts\PostShareDialog;
use App\Livewire\Posts\PostViewer;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use Livewire\Livewire;

/*
 * The page's one share dialog, picture viewer and report dialog
 * (docs/architecture/performance.md, "One dialog per page"): they are on every
 * page, the static ones too, so they keep the rules of the post's own page
 * themselves — a post that is not public, and any post for a guest while
 * guests may not view the site, leaves them empty.
 */

beforeEach(function () {
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'show_share_buttons' => true]])->save();
    app(ProjectSettingsManager::class)->flush();
});

it('shows a guest nothing of a post while guests may not view the site, not even from a page they may open', function (string $dialog, string $mark) {
    $settings = ProjectSettings::query()->findOrFail(1);
    $settings->forceFill(['feature_flags' => [...$settings->feature_flags, 'allow_guest_viewing' => false]])->save();
    app(ProjectSettingsManager::class)->flush();
    $post = Post::factory()->published()->withImage(path: 'posts/1/dish.jpg')->create(['title' => 'Kept from guests']);

    // The static pages stay open to guests, and the dialogs are on them.
    $this->get(route('pages.privacy'))->assertOk()->assertSee('data-testid="'.($dialog === PostViewer::class ? 'post-viewer' : 'share-dialog').'"', false);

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
