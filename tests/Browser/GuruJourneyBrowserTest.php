<?php

use App\Models\EngagementProfile;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\LevelReachedNotification;

use function Pest\Laravel\actingAs;

/*
 * Engagement on the site in a real browser (docs/architecture/engagement.md,
 * "On the site"): My Guru Journey on a phone and a desktop without the page
 * scrolling sideways, and a new level's moment shown once and closed.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    allowEngagementOnSite();
    $this->member = User::factory()->create();
    EngagementProfile::query()->create(['user_id' => $this->member->id, 'xp' => 800, 'level' => 4]);
    actingAs($this->member);
});

it('fits My Guru Journey on a phone and a desktop', function (int $width) {
    $page = visit('/account/journey');
    resizeAndSettle($page, $width, 900);

    $page->assertSee('Level 4 · Connoisseur');

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the journey scrolls sideways at {$width}");

    $page->assertNoJavaScriptErrors();
})->with([390, 1440]);

it('shows a new level moment once, and closes it', function () {
    $this->member->notify(new LevelReachedNotification(4));

    $page = visit('/');
    waitForScript($page, "document.querySelector('[data-testid=\"engagement-moment\"]') !== null");
    $page->assertSee('You are now level 4 · Connoisseur.');

    $page->click('[data-testid="engagement-moment"] button[wire\:click="seen"]');
    waitForScript($page, "document.querySelector('[data-testid=\"engagement-moment\"]') === null");

    expect($this->member->unreadNotifications()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});
