<?php

use App\Livewire\Posts\PostShareDialog;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

it('gives a post card a share entry that opens the page\'s one share dialog for its post, not a dialog of its own', function () {
    ProjectSettings::factory()->create([
        'feature_flags' => [
            'show_share_buttons' => true,
        ],
    ]);

    $post = Post::factory()->published()->create();

    $view = Blade::render(
        '<x-feed.post-card :post="$post" :selected="false" :canReportPost="false" :canDeletePost="false" :canModeratePost="false" :ratingVotingState="[]" />',
        ['post' => $post]
    );

    expect($view)->toContain('data-testid="post-card-share"')
        ->toContain("\$dispatch('open-share', { postId: {$post->id} })")
        ->not->toContain('data-testid="share-buttons"');
});

it('fills the page\'s share dialog with the buttons of the post it was opened for', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true]]);
    config(['app.url' => 'https://rateguru.test']);
    $post = Post::factory()->published()->create();

    Livewire::test(PostShareDialog::class)
        ->assertDontSeeHtml('data-testid="share-buttons"')
        ->call('show', $post->id, 1)
        ->assertSeeHtml('data-testid="share-buttons"')
        ->assertSeeHtml('data-testid="share-copy-link"')
        ->assertSeeHtml('https://rateguru.test/posts/'.$post->id);
});

it('shares no post that is not public, and nothing while sharing is off', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_share_buttons' => true]]);
    $draft = Post::factory()->draft()->create();

    Livewire::test(PostShareDialog::class)
        ->call('show', $draft->id, 1)
        ->assertSet('postId', null)
        ->assertDontSeeHtml('data-testid="share-buttons"');

    $post = Post::factory()->published()->create();
    ProjectSettings::query()->firstOrFail()->forceFill(['feature_flags' => ['show_share_buttons' => false]])->save();
    app(ProjectSettingsManager::class)->flush();

    Livewire::test(PostShareDialog::class)
        ->call('show', $post->id, 1)
        ->assertDontSeeHtml('data-testid="share-buttons"');
});

it('hides compact share entry on post card when feature disabled', function () {
    ProjectSettings::factory()->create([
        'feature_flags' => [
            'show_share_buttons' => false,
        ],
    ]);

    $post = Post::factory()->published()->create();

    $view = Blade::render(
        '<x-feed.post-card :post="$post" :selected="false" :canReportPost="false" :canDeletePost="false" :canModeratePost="false" :ratingVotingState="[]" />',
        ['post' => $post]
    );

    expect($view)->not->toContain('data-testid="post-card-share"');
});
