<?php

use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Users\SetMemberTimezoneAction;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use Carbon\CarbonImmutable;

/*
 * The time zone a member's days are counted in (docs/architecture/engagement.md,
 * "Days"): the one their browser names, sent by the page only when it differs
 * from the one kept; before a browser has said, their country's usual one;
 * otherwise UTC.
 */
it('keeps the time zone a member browser names, and only a real one', function () {
    $member = User::factory()->create(['updated_at' => '2026-12-01 10:00:00']);

    $this->actingAs($member)->postJson(route('account.timezone'), ['timezone' => 'Europe/Berlin'])->assertNoContent();

    expect($member->fresh()->timezone)->toBe('Europe/Berlin')
        // Not a change to the account the member made.
        ->and($member->fresh()->updated_at->toDateTimeString())->toBe('2026-12-01 10:00:00');

    foreach (['not a zone', 'europe/berlin', 'Europe/../../etc/passwd', str_repeat('A', 30).'/'.str_repeat('b', 40)] as $nonsense) {
        $this->actingAs($member)->postJson(route('account.timezone'), ['timezone' => $nonsense])->assertUnprocessable();
    }

    $this->actingAs($member)->postJson(route('account.timezone'), [])->assertUnprocessable();

    expect($member->fresh()->timezone)->toBe('Europe/Berlin');
});

it('keeps a zone this server does not know yet, so the page stops sending it, and counts days as if there were none', function () {
    $member = User::factory()->create();
    // Where it signed up: a visit's own place is read again from each new visit's address.
    $member->forceFill(['signup_country' => 'DE'])->save();

    $this->actingAs($member)->postJson(route('account.timezone'), ['timezone' => 'America/Nowhere_New'])->assertNoContent();

    expect($member->fresh()->timezone)->toBe('America/Nowhere_New')
        ->and(EngagementDay::zoneOf($member->fresh()))->toBe('Europe/Berlin');
});

it('takes the older names browsers still send', function () {
    $member = User::factory()->create();

    $this->actingAs($member)->postJson(route('account.timezone'), ['timezone' => 'Asia/Calcutta'])->assertNoContent();

    expect($member->fresh()->timezone)->toBe('Asia/Calcutta')
        ->and(EngagementDay::forUser($member->fresh(), CarbonImmutable::parse('2026-12-10 19:00:00')))->toBe('2026-12-11');
});

it('takes no time zone from a guest', function () {
    $this->postJson(route('account.timezone'), ['timezone' => 'Europe/Berlin'])->assertUnauthorized();
});

it('gives a signed-in page the zone kept, for its script to compare, and a guest page none', function () {
    $member = User::factory()->create();
    $member->forceFill(['timezone' => 'Europe/Berlin'])->save();

    $this->actingAs($member)->get('/')->assertOk()->assertSee('<meta name="rg-timezone" content="Europe/Berlin">', false);

    auth()->logout();

    $this->get('/')->assertOk()->assertDontSee('rg-timezone', false);
});

it('counts a member days in their country usual zone before a browser has said, then UTC', function () {
    $member = User::factory()->create();
    $at = CarbonImmutable::parse('2026-12-10 23:30:00');

    $member->forceFill(['visit_country' => 'DE', 'signup_country' => 'US']);
    expect(EngagementDay::zoneOf($member))->toBe('Europe/Berlin')
        ->and(EngagementDay::forUser($member, $at))->toBe('2026-12-11');

    $member->forceFill(['visit_country' => null]);
    expect(EngagementDay::zoneOf($member))->toBe('America/New_York')
        ->and(EngagementDay::forUser($member, $at))->toBe('2026-12-10');

    $member->forceFill(['signup_country' => null]);
    expect(EngagementDay::zoneOf($member))->toBe('UTC');

    // A zone kept that PHP no longer knows falls back the same way.
    $member->forceFill(['timezone' => 'Nowhere/Land', 'visit_country' => 'JP']);
    expect(EngagementDay::zoneOf($member))->toBe('Asia/Tokyo');
});

it('knows a country with one zone by it, and a code it does not know as none', function () {
    expect(EngagementDay::ofCountry('fr'))->toBe('Europe/Paris')
        ->and(EngagementDay::ofCountry('RU'))->toBe('Europe/Moscow')
        ->and(EngagementDay::ofCountry('ZZ'))->toBeNull()
        ->and(EngagementDay::ofCountry('USA'))->toBeNull()
        ->and(EngagementDay::ofCountry(null))->toBeNull();
});

it('keeps no time zone for an account deleted while the page sent it', function () {
    $member = User::factory()->create();
    app(AnonymizeUserAccountAction::class)->execute(User::query()->findOrFail($member->id));

    expect(app(SetMemberTimezoneAction::class)->handle($member, 'Europe/Berlin'))->toBeFalse()
        ->and($member->fresh()->timezone)->toBeNull();
});
