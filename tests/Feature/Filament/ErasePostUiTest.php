<?php

use App\Enums\PostStatus;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Posts → Erase everywhere: an administrator's, in every tab, once shown all that goes with the post.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    ProjectSettings::factory()->create();
    $this->actingAs($this->admin = User::factory()->admin()->create());
});

/** A published post showing a picture with these bytes. */
function postShowing(string $bytes, string $title = 'A post'): Post
{
    $asset = createReadyPostAsset(path: 'media/post-images/'.fake()->uuid().'.jpg', masterBytes: $bytes);
    $asset->update(['checksum_sha256' => hash('sha256', $bytes)]);

    return Post::factory()->published()->create(['title' => $title, 'image_asset_id' => $asset->id]);
}

it('shows what goes with the post, and erases it with a reason and an acknowledgement', function () {
    $post = postShowing('the photo', 'Complained of');
    $copy = postShowing('the photo', 'Posted again');
    $member = User::factory()->create(['username' => 'copycat', 'avatar_asset_id' => $copy->image_asset_id]);

    $page = Livewire::test(ListPosts::class, ['status' => 'published'])
        ->assertSee('Erase everywhere')
        ->call('askToErase', $post->id)
        ->assertSee('Erase everywhere?')
        ->assertSee('1 other post with the same picture: #'.$copy->id.' Posted again')
        ->assertSee('The profile picture of copycat')
        ->assertDontSee('no fingerprint yet')
        ->call('confirm')
        ->assertHasErrors(['reason', 'acknowledged']);
    expect(Post::query()->count())->toBe(2);

    $page->set('reason', 'Asked by the person shown')
        ->set('acknowledged', true)
        ->call('confirm')
        ->assertHasNoErrors()
        ->assertSet('confirming', null)
        ->assertDispatched('rg-admin-toast', message: '#'.$post->id.' is erased');

    expect(Post::withTrashed()->count())->toBe(0)
        ->and($member->fresh()->avatar_asset_id)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(ModerationLog::query()->sole()->reason)->toBe('Asked by the person shown');
});

it('shows the list again when something joined it since it was opened, and erases nothing', function () {
    $post = postShowing('the photo');
    $page = Livewire::test(ListPosts::class, ['status' => 'published'])->call('askToErase', $post->id);
    postShowing('the photo', 'Just posted');

    $page->set('reason', 'why not')->set('acknowledged', true)->call('confirm')
        ->assertDispatched('rg-admin-toast', tone: 'error')
        ->assertSee('Just posted')
        ->assertSet('acknowledged', false)
        ->assertSet('reason', 'why not');
    expect(MediaErasure::query()->count())->toBe(0);

    $page->set('acknowledged', true)->call('confirm')->assertSet('confirming', null);
    expect(MediaErasure::query()->count())->toBe(2);
});

it('names the live game the post stops, as gone for good', function () {
    $draft = publishableGameDraft(2);
    liveGame($draft);
    $post = $draft['set']->rounds()->orderBy('position')->firstOrFail()->options()->orderBy('position')->firstOrFail()->post;

    Livewire::test(ListPosts::class, ['status' => 'published'])
        ->call('askToErase', $post->id)
        ->assertSee('stops for players: this post is in pair 1.')
        ->assertSee('It goes on once a version with another post is published and takes over the traffic.')
        ->assertDontSee('is restored');
});

it('says when copies may be missed, as older files have no fingerprint yet', function () {
    $post = postShowing('the photo');
    MediaAsset::factory()->postImage()->create();

    Livewire::test(ListPosts::class, ['status' => 'published'])->call('askToErase', $post->id)->assertSee('1 older file has no fingerprint yet');
});

it('offers it for a finalized post too, and to administrators alone', function () {
    $post = postShowing('the photo');
    $post->update(['status' => PostStatus::Hidden, 'moderation_removed_at' => now()]);

    Livewire::test(ListPosts::class, ['status' => 'hidden'])->assertSee('Final')->assertSee('Erase everywhere')
        ->call('askToErase', $post->id)->assertSee('Erase for good');

    $this->actingAs(User::factory()->moderator()->create());
    Livewire::test(ListPosts::class, ['status' => 'hidden'])->assertSee('Final')->assertDontSee('Erase everywhere')
        ->call('askToErase', $post->id)->assertSet('confirming', null);
});
