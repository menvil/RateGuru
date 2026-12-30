<?php

use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\User;
use App\Support\Import\ImportHttpTransport;
use App\Support\Import\ImportTransportResponse;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Browser\Support\ImageFixtures;

use function Pest\Laravel\actingAs;

/*
 * A post's life from its author's side, walked through the pages a person
 * uses rather than component by component: signing up and posting, and taking
 * a post down and bringing it back.
 */

afterEach(function () {
    ImageFixtures::cleanup();
});

it('asks a newcomer to confirm their email before they post, then publishes their post straight into the feed', function () {
    // Stored where the browser test server serves files from, so the picture
    // the application makes of the upload actually loads in the feed.
    config(['media.disks.public' => ImageFixtures::disk()]);

    // The server fetches the picture through the import pipeline; only the
    // network under it is scripted. The address is in the reserved .test
    // zone, so the browser's own preview of it never reaches anyone.
    bindFakeHostResolver(['images.rateguru.test' => ['93.184.216.34']]);
    // Where Livewire keeps its temporary uploads under test: the link's picture is fetched there as the link is read.
    Storage::fake('tmp-for-tests');
    app()->instance(ImportHttpTransport::class, new ScriptedImportHttpTransport([
        new ImportTransportResponse(200, ['content-type' => 'image/jpeg'], jpegMarkerBytes(640, 480)),
    ]));

    // See the registration test in AuthModalBrowserTest: the in-process
    // server hands the next request the very instance registration created.
    Event::listen(Registered::class, fn (Registered $event) => $event->user->refresh());

    $page = visit(route('feed'))
        ->click('@guest-upload-button');

    continueWithEmail($page, 'nadia@rateguru.test', 'register')
        ->type('@auth-modal-register-name', 'Nadia Newcomer')
        ->type('@auth-modal-register-password', 'password')
        ->type('@auth-modal-register-password-confirmation', 'password')
        ->check('@auth-modal-register-age-terms-box');

    // Until the address is confirmed, the newcomer may not post: every page
    // says so, and the upload dialog asks for it instead of a form.
    submitAndWaitForNewPage($page, '@auth-modal-register-submit')
        ->assertPresent('@header-auth-actions')
        ->assertVisible('@account-confirmation-notice');

    openUploadForm($page)
        ->assertVisible('@upload-confirmation-required')
        ->assertMissing('@upload-form');

    $newcomer = User::query()->where('email', 'nadia@rateguru.test')->sole();

    // The link from the confirmation email, opened in the same browser, where
    // the newcomer is signed in. Once it is, their post goes straight into
    // the feed.
    $page->navigate(URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $newcomer->id,
        'hash' => sha1($newcomer->getEmailForVerification()),
    ]));

    expect($newcomer->fresh()->hasVerifiedEmail())->toBeTrue();

    $page->navigate(route('feed'))
        ->assertMissing('@account-confirmation-notice');

    openUploadForm($page)
        ->type('@upload-image-url-input', 'https://images.rateguru.test/second-dish.jpg')
        ->type('#title', 'My second dish');

    // Create post waits for the link to be read: its picture is fetched as it is, and posted as that copy.
    waitForScript($page, "document.querySelector('[data-testid=\"upload-link-preview\"]')?.checkVisibility() && ! document.querySelector('[data-testid=\"upload-submit\"]').disabled", true, 10.0);
    $page->click('[data-testid="upload-form"] button[type="submit"]');

    // Publishing imports, normalises and stores the picture before it answers,
    // and the feed draws the card in a request of its own after: each is
    // waited for, never read the moment the button is pressed. The toast
    // first, since it leaves after five seconds.
    eventually(fn () => $page->assertSeeIn('@toast-container', 'Your post has been published.'), 15.0);
    eventually(fn () => $page->assertMissing('@upload-modal'));
    eventually(fn () => $page->assertSeeIn('@post-card-title', 'My second dish'), 10.0);

    // The picture went through import, normalisation and storage, and the
    // card shows what came out.
    waitForScript($page, '(() => { const img = document.querySelector(\'[data-testid="post-card"] img\'); return img !== null && img.complete && img.naturalWidth > 0; })()');

    $post = Post::query()->where('title', 'My second dish')->sole();

    expect($post->user->is($newcomer))->toBeTrue()
        ->and($post->status)->toBe(PostStatus::Published);

    // Its author can open it, but not vote for it.
    $page->navigate(route('posts.show', $post))
        ->assertSee('My second dish')
        ->assertAttribute("@post-upvote-button-{$post->id}", 'disabled', '');
});

it('lets an author delete a post from its card and bring it back from recently deleted', function () {
    $author = User::factory()->create();
    $post = Post::factory()->published()->for($author)->create(['title' => 'A post worth keeping']);

    actingAs($author);

    $page = visit(route('feed'))
        ->click("@post-actions-menu-{$post->id}")
        ->click('@post-card-delete')
        ->click('[role="dialog"] button[wire\:click*="delete-post"]')
        ->assertDontSee('A post worth keeping');

    $page->click('@header-user-menu-trigger')
        ->click('@nav-recently-deleted')
        ->assertPathIs(route('posts.recently-deleted', absolute: false))
        ->assertSeeIn('@recently-deleted-item', 'A post worth keeping');
    // Pressed before the page's scripts have run, the button does nothing.
    waitForScript($page, "document.readyState === 'complete' && !! window.Livewire && window.Livewire.all().length > 0");

    $page->click("@restore-post-{$post->id}")
        ->assertSeeIn('@recently-deleted-status', 'The post “A post worth keeping” has been restored.')
        ->assertMissing('@recently-deleted-item');

    expect($post->fresh()->status)->toBe(PostStatus::Published);

    visit(route('feed'))->assertSeeIn('@post-card-title', 'A post worth keeping');
    visit(route('profile.show', $author->username))->assertSee('A post worth keeping');
});
