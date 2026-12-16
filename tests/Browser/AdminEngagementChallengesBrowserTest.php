<?php

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Engagement → Challenges in a real browser: the list and a challenge's page at
 * every width without the page scrolling sideways; and a challenge's tasks,
 * built in the condition editor counting the member's days in it, its prize
 * and overbooking, reaching the challenge as saved.
 */
beforeEach(function () {
    actingAs(User::factory()->admin()->create());
    EngagementChallenge::query()->create([
        'key' => 'us-welcome', 'name' => 'US Welcome', 'status' => 'draft', 'opens_at' => '2026-12-20 00:00:00', 'days' => 7,
        'audience' => ['who' => 'new', 'away_days' => 30, 'countries' => ['US']],
        'tasks' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 10, 'period' => ['type' => 'joined']]]],
        'rewards' => [['type' => 'xp', 'xp' => 100]], 'prize' => 'A $5 gift card', 'prizes' => 40, 'overbooking' => 50,
    ]);
});

it('fits every width without the page scrolling sideways', function (string $url) {
    $page = visitAdminEditor($url);

    foreach ([1440, 1024, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the page scrolls sideways at {$width} on {$url}");
    }

    $page->assertNoJavaScriptErrors();
})->with(['/admin/engagement/challenges', '/admin/engagement/challenges/us-welcome']);

it('saves a challenge’s task, counted in a member’s days in it, and its prize’s overbooking', function () {
    $page = visitAdminEditor('/admin/engagement/challenges/us-welcome');
    resizeAndSettle($page, 1440, 900);

    waitForScript($page, "document.querySelector('[data-condition-editor] .rg-admin-condition__summary')?.textContent.includes('during the challenge')");
    // Its tasks count the member's days in it: no period to choose.
    expect($page->script("document.getElementById('rg-admin-condition-task-0-period') === null && document.getElementById('rg-admin-condition-task-0-signal') !== null"))->toBeTrue()
        ->and($page->script("document.body.textContent.includes('Up to 60 members can be in it at once for 40 prizes.')"))->toBeTrue();

    $page->select('#rg-admin-condition-task-0-signal', 'game.completed');
    waitForScript($page, "Livewire.all().some((component) => component.\$wire.data?.tasks?.rows?.[0]?.signal === 'game.completed')");
    $page->script("Livewire.all().find((component) => component.\$wire.data?.overbooking !== undefined).\$wire.set('data.overbooking', 100)");
    waitForScript($page, "document.body.textContent.includes('Up to 80 members can be in it at once for 40 prizes.')");

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'Saved US Welcome.');

    $challenge = EngagementChallenge::query()->where('key', 'us-welcome')->sole();

    expect($challenge->tasks['rows'][0])->toMatchArray(['signal' => 'game.completed', 'period' => ['type' => 'joined']])
        ->and($challenge->overbooking)->toBe(100);

    $page->assertNoJavaScriptErrors();
});

it('gives a prize from Engagement → Prizes in its dialog, and fits every width', function () {
    $challenge = EngagementChallenge::query()->where('key', 'us-welcome')->sole();
    $member = User::factory()->create(['username' => 'kestrel_ny']);
    EngagementChallengeEntry::query()->create([
        'challenge_id' => $challenge->id, 'user_id' => $member->id, 'group' => 'shown', 'seen_at' => now(), 'joined_at' => now()->subHour(),
        'consented_at' => now()->subHour(), 'due_at' => now()->addDays(6), 'completed_at' => now(), 'prize' => 'review',
    ]);
    $page = visitAdminEditor('/admin/engagement/prizes');

    foreach ([1440, 1024, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the page scrolls sideways at {$width}");
    }

    resizeAndSettle($page, 1440, 900);
    $page->assertSee('kestrel_ny')->click('Give');
    waitForScript($page, "document.querySelector('#rg-admin-prize-code') !== null", true);
    $page->type('#rg-admin-prize-code', 'GIFT-123');
    $page->click('Give the prize');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'Prize given.');

    expect(EngagementChallengeEntry::query()->sole()->prize)->toBe('approved');

    $page->assertNoJavaScriptErrors();
});
