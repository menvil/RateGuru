<?php

use App\Enums\NoticeKind;
use App\Models\User;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

/*
 * The header's notifications: a dropdown that says whether it is open and
 * goes away as the other header menus do.
 */

it('closes the notifications on a click elsewhere and says whether they are open', function () {
    actingAs(User::factory()->create());

    $page = visit(route('feed'))->resize(1440, 900);
    $bell = '[data-testid="notification-bell"] > button';
    $shown = "document.querySelector('[data-testid=\"notifications-dropdown\"]').checkVisibility()";

    $page->assertAttribute($bell, 'aria-expanded', 'false');
    // And which list it opens: the one dropdown with that id.
    $page->assertAttribute($bell, 'aria-controls', 'notifications-dropdown');
    $page->assertScript("document.querySelectorAll('#notifications-dropdown').length === 1 && document.getElementById('notifications-dropdown').dataset.testid === 'notifications-dropdown'", true);

    $page->click($bell);
    waitForScript($page, $shown);
    $page->assertAttribute($bell, 'aria-expanded', 'true');

    $page->click('[data-testid="feed-content-shell"]');
    waitForScript($page, $shown, false);
    $page->assertAttribute($bell, 'aria-expanded', 'false');
});

it('reads every notification at once, the badge gone with them', function () {
    $member = User::factory()->create();
    foreach (['Somebody commented', 'Somebody replied'] as $says) {
        $member->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'told', 'data' => ['message' => $says, 'url' => '/']]);
    }
    actingAs($member);

    $page = visit(route('feed'))->resize(390, 844)->assertSeeIn('@notification-unread-count', '2');

    openNotificationBell($page)
        ->assertSeeIn('@notification-item', 'Somebody replied')
        ->click('@mark-all-notifications-read')
        ->assertMissing('@mark-all-notifications-read')
        ->assertMissing('@notification-unread-count')
        ->assertMissing('@mark-notification-read');

    expect($member->unreadNotifications()->count())->toBe(0);
});

it('says how long ago by the time the list is opened, however long the page has been open', function () {
    $member = User::factory()->create();
    // Between two whole minutes, so the seconds the test takes change neither.
    $member->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'told', 'data' => ['message' => 'Your video is ready', 'url' => '/'], 'created_at' => now()->subSeconds(330)]);
    actingAs($member);

    $page = visit(route('feed'));
    openNotificationBell($page)->assertSeeIn('@notification-item', '5 minutes ago');
    $page->click('[data-testid="feed-content-shell"]')->assertMissing('@notifications-dropdown');

    // Ten minutes later, by the clocks of both.
    $this->travel(10)->minutes();
    $page->script('() => { const now = Date.now; Date.now = () => now() + 600000; return true; }');

    openNotificationBell($page)->assertSeeIn('@notification-item', '15 minutes ago');
});

it('leads from the bell to what it tells, where a switch is kept as it is turned', function () {
    $member = User::factory()->create();
    actingAs($member);

    $page = visit(route('feed'));
    openNotificationBell($page)->click('@notification-settings-link')
        ->assertPathIs(route('profile.edit', absolute: false))
        ->assertChecked('@notice-kind-votes');
    // Turned before the page's scripts have run, the switch keeps nothing.
    waitForScript($page, "document.readyState === 'complete' && !! window.Livewire && window.Livewire.all().length > 0");

    $page->click('label[for="notice-kind-votes"]')
        ->assertSeeIn('@notice-choices-saved', 'Saved')
        ->assertNotChecked('@notice-kind-votes');

    expect($member->fresh()->wantsNotice(NoticeKind::Votes))->toBeFalse();

    // On the page itself the link only scrolls: the list goes out of its way.
    openNotificationBell($page)->click('@notification-settings-link')->assertMissing('@notification-settings-link');

    visit(route('profile.edit'))->assertNotChecked('@notice-kind-votes')->assertChecked('@notice-kind-followers');
});
