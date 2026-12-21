<?php

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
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

it('joins a challenge from the journey once its rules are accepted, on a phone and a desktop', function (int $width) {
    EngagementChallenge::query()->create([
        'key' => 'us-welcome', 'name' => 'US Welcome', 'status' => 'live', 'opens_at' => now()->subDay(), 'days' => 7,
        'audience' => ['who' => 'everyone', 'countries' => []],
        'tasks' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 5, 'period' => ['type' => 'joined']]]],
        'rewards' => [['type' => 'xp', 'xp' => 100]], 'prize' => 'A $5 gift card', 'prizes' => 40, 'rules' => 'One prize a person. Prizes are checked before they are sent.',
    ]);
    $page = visit('/account/journey');
    resizeAndSettle($page, $width, 900);

    $page->assertSee('US Welcome')->assertSee('Prize: A $5 gift card');
    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the journey scrolls sideways at {$width}");

    // Its rules in a dialog that keeps the keyboard's focus, and gives it back as it closes.
    $page->click('[data-testid="journey-challenge-rules"]');
    waitForScript($page, "document.activeElement?.closest('[role=\"dialog\"]') !== null", true);
    $page->keys(':focus', 'Escape');
    waitForScript($page, "document.activeElement?.matches('[data-testid=\"journey-challenge-rules\"]') === true", true);

    $page->click('[data-testid="journey-challenge-join"]');
    waitForScript($page, "document.querySelector('[data-testid=\"journey-challenge-confirm\"]')?.disabled", true);
    $page->click('[data-testid="journey-challenge-accept"]');
    waitForScript($page, "document.querySelector('[data-testid=\"journey-challenge-confirm\"]')?.disabled", false);
    $page->click('[data-testid="journey-challenge-confirm"]');
    waitForScript($page, "document.body.textContent.includes('Time left:')", true);

    expect(EngagementChallengeEntry::query()->sole()->joined_at)->not->toBeNull()
        ->and($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();

    $page->assertNoJavaScriptErrors();
})->with([390, 1440]);
