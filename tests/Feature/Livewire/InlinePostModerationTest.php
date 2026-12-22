<?php

use App\Enums\ModerationActionType;
use App\Enums\PostStatus;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Livewire\Feed\PostFeed;
use App\Livewire\Moderation\InlinePostModeration;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

it('hides inline post moderation for normal user', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($user)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertDontSee('data-testid="inline-post-moderation-panel"', false)
        ->assertDontSee('Hide')
        ->assertDontSee('Restore');
});

it('hides inline post moderation for guest', function () {
    $post = Post::factory()->published()->create();

    Livewire::test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertDontSee('data-testid="inline-post-moderation-panel"', false)
        ->assertDontSee('Hide');
});

it('shows inline post moderation panel for admin', function () {
    $admin = User::factory()->admin()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($admin)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertSee('data-testid="inline-post-moderation-panel"', false);
});

it('shows a moderator the hide and reason controls and an unlinked admin label for a published post', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertSee('data-testid="inline-post-moderation-panel"', false)
        ->assertSee('Moderator')
        ->assertSee('data-testid="moderation-hide"', false)
        ->assertSee('Hide')
        ->assertDontSee('data-testid="moderation-restore"', false)
        ->assertSee('name="moderation_reason"', false)
        ->assertSee('maxlength="1000"', false)
        ->assertSee('id="moderation-reason-'.$post->id.'"', false)
        ->assertSee('for="moderation-reason-'.$post->id.'"', false)
        ->assertDontSee('id="moderation-reason"', false)
        ->assertSee('data-testid="hide-confirmation-modal"', false)
        ->assertSee('confirmHideOpen', false)
        ->assertSee('Hide this post?')
        ->assertSee('data-testid="hide-confirmation-cancel"', false)
        ->assertSee('data-testid="hide-confirmation-confirm"', false)
        // The panel has no post edit page, so the admin entry is a label, not a link.
        ->assertSee('data-testid="open-in-admin-link"', false)
        ->assertSee('Open in admin')
        ->assertDontSee('href="http', false);
});

it('renders restore button for hidden post', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->hidden()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertSee('data-testid="moderation-restore"', false)
        ->assertSee('Restore');
});

it('does not render moderation reason input for normal user', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($user)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertDontSee('name="moderation_reason"', false);
});

it('does not hide a post when a normal user calls hide', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($user)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->call('hide')
        ->assertNotDispatched('post-moderated');

    expect($post->fresh()->status)->toBe(PostStatus::Published);
    $this->assertDatabaseCount('moderation_logs', 0);
});

it('hides published post from inline moderation', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->set('reason', 'Reported content.')
        ->call('hide')
        ->assertDispatched('post-moderated')
        ->assertSet('success', 'Post hidden.');

    expect($post->fresh()->status)->toBe(PostStatus::Hidden);

    $this->assertDatabaseHas('moderation_logs', [
        'moderator_id' => $moderator->id,
        'action' => ModerationActionType::HidePost->value,
        'target_id' => $post->id,
        'reason' => 'Reported content.',
    ]);
});

it('shows error when hiding non published post', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->pending()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->call('hide')
        ->assertNotDispatched('post-moderated')
        ->assertSet('error', 'Post status is invalid for this moderation action.');

    expect($post->fresh()->status)->toBe(PostStatus::Pending);
});

it('restores hidden post from inline moderation', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->hidden()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->set('reason', 'Restored after review.')
        ->call('restore')
        ->assertDispatched('post-moderated')
        ->assertSet('success', 'Post restored.');

    expect($post->fresh()->status)->toBe(PostStatus::Published);

    $this->assertDatabaseHas('moderation_logs', [
        'moderator_id' => $moderator->id,
        'action' => ModerationActionType::RestorePost->value,
        'target_id' => $post->id,
    ]);
});

it('dispatches post moderated event with post id and action on hide', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->call('hide')
        ->assertDispatched('post-moderated', postId: $post->id, action: 'hidden');
});

it('refreshes a feed split into pages when post-moderated event is dispatched', function () {
    // The endless feed's page takes the card out itself (EndlessFeedTest).
    ProjectSettings::factory()->create(['feature_flags' => ['endless_feed' => false]]);
    $moderator = User::factory()->moderator()->create();
    $visible = Post::factory()->published()->create(['title' => 'Visible post']);

    // Single PostFeed instance: it must see the post on first render,
    // then drop it after handling post-moderated. If the #[On('post-moderated')]
    // listener were missing, the same instance would keep its cached render
    // and still show the title — making this test fail.
    $component = Livewire::actingAs($moderator)
        ->test(PostFeed::class)
        ->assertSee('Visible post');

    Post::query()->whereKey($visible->id)->update(['status' => PostStatus::Hidden]);

    $component
        ->dispatch('post-moderated', postId: $visible->id, action: 'hidden')
        ->assertDontSee('Visible post');
});

it('does not render open in admin link for normal user', function () {
    $user = User::factory()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($user)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertDontSee('data-testid="open-in-admin-link"', false)
        ->assertDontSee('Open in admin');
});

it('links the admin entry to the post edit page once the panel has one', function () {
    Route::get('/admin/posts/{record}/edit', fn () => '')->name('filament.admin.resources.posts.edit');
    Route::getRoutes()->refreshNameLookups();

    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->assertSee('href="'.route('filament.admin.resources.posts.edit', ['record' => $post->id]).'"', false);
});

it('offers Restore for a hidden post, and none for a removal finalized since, which the action would refuse', function () {
    $moderator = User::factory()->moderator()->create();
    $hidden = Post::factory()->hidden()->create();
    $finalized = Post::factory()->hidden()->create(['moderation_removed_at' => now()]);

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $hidden->id, 'variant' => 'menu'])
        ->assertSee('data-testid="moderation-restore"', false);

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $finalized->id, 'variant' => 'menu'])
        ->assertDontSee('data-testid="moderation-restore"', false);
});

it('holds the reason to its limit on the server, not only in the field, and says so in either form', function (string $variant) {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id, 'variant' => $variant])
        ->set('reason', str_repeat('a', InlinePostModeration::REASON_LIMIT + 1))
        ->call('hide')
        ->assertSee('data-testid="moderation-error"', false)
        ->assertSee(__('validation.max.string', ['attribute' => __('ui.moderation.reason'), 'max' => InlinePostModeration::REASON_LIMIT]));

    expect($post->fresh()->status)->toBe(PostStatus::Published);
})->with(['inline', 'menu']);

it('measures the reason as the moderation log stores it, its invisible edges taken off', function (string $edge) {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();

    Livewire::actingAs($moderator)
        ->test(InlinePostModeration::class, ['postId' => $post->id])
        ->set('reason', str_repeat('a', InlinePostModeration::REASON_LIMIT).$edge)
        ->call('hide')
        ->assertDontSee('data-testid="moderation-error"', false);

    expect($post->fresh()->status)->toBe(PostStatus::Hidden);
})->with(['a space' => ' ', 'a zero-width space' => "\u{200B}"]);

it('says in the post menu what a refused hide is about', function () {
    $moderator = User::factory()->moderator()->create();
    $post = Post::factory()->published()->create();
    $menu = Livewire::actingAs($moderator)->test(InlinePostModeration::class, ['postId' => $post->id, 'variant' => 'menu']);

    // Hidden by someone else since the menu was drawn.
    $post->forceFill(['status' => PostStatus::Hidden])->save();

    $logs = ModerationLog::query()->count();

    $menu->call('hide')
        ->assertSee('data-testid="moderation-error"', false)
        ->assertSee(CannotModeratePostException::becausePostStatusIsInvalid()->getMessage())
        ->assertNotDispatched('post-moderated');

    expect($post->fresh()->status)->toBe(PostStatus::Hidden)
        ->and(ModerationLog::query()->count())->toBe($logs);
});
