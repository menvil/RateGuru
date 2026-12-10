<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * A signed-in member's page sends their browser's time zone when it differs
 * from the one kept, and never when it is the same
 * (docs/architecture/engagement.md, "Days").
 */
it('sends the member browser time zone once it differs from the one kept, and not again', function () {
    $member = User::factory()->create();
    $member->forceFill(['timezone' => 'Europe/Berlin'])->save();
    actingAs($member);

    $page = visit('/')->withTimezone('Asia/Tokyo');
    waitForScript($page, "performance.getEntriesByType('resource').some((entry) => entry.name.endsWith('/account/timezone'))", true, 10.0);

    expect($member->fresh()->timezone)->toBe('Asia/Tokyo');

    // The next page carries the new zone: nothing to send.
    $page->navigate('/');
    // A second is long enough for the script that runs as the page is in to have sent it.
    proveNothingHappensFor($page, 1.0, 'the page sending the zone it already carries');

    expect($page->script("performance.getEntriesByType('resource').filter((entry) => entry.name.endsWith('/account/timezone')).length"))->toBe(0);
});
