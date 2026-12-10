<?php

use App\Enums\EngagementSignal;
use App\Filament\Pages\EngagementSignalsPage;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\User;

/*
 * Engagement → Signals: every signal Engagement can count, read from code, for
 * an active administrator alone (docs/admin/engagement.md).
 */
it('lists every signal with its key, meaning, counts, filters, guests and status', function () {
    $response = $this->actingAs(User::factory()->admin()->create())->get('/admin/engagement/signals')->assertOk();
    $html = $response->getContent();

    expect($html)->toContain('rg-admin-screen')
        ->toContain('<h1 id="rg-admin-engagement-signals-title" class="rg-admin-page-header__title">Signals</h1>')
        ->not->toContain('fi-header-heading');

    $dom = livewireDom($html);

    expect($dom->query('//*[@role="row"][@data-search]')->length)->toBe(count(EngagementSignal::cases()));

    $response
        ->assertSee('Voted on a post')
        ->assertSee('vote.cast')
        ->assertSee('A vote on someone else’s post, once a post: taken back and cast again, it is still one.')
        ->assertSee('Count, Distinct days, Distinct posts, Distinct categories, First time')
        ->assertSee('Game, Round type, Outcome, Tag')
        ->assertSee('Arrives with friend duels')
        ->assertSee('Not planned · no referrals')
        ->assertSee('Not recorded yet');

    // A guest can have a game's facts, never a vote's.
    expect($dom->query('//*[@data-search][.//*[normalize-space()="game.completed"]]//*[@role="cell"][6][normalize-space()="Yes"]')->length)->toBe(1)
        ->and($dom->query('//*[@data-search][.//*[normalize-space()="vote.cast"]]//*[@role="cell"][6][normalize-space()="Yes"]')->length)->toBe(0);
});

it('counts the signals recorded and those not recorded yet', function () {
    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin/engagement/signals')->getContent();
    $dom = livewireDom($html);
    $stat = fn (string $label): string => trim($dom->query('//div[@class="rg-admin-stat"][dt[normalize-space()="'.$label.'"]]/dd')->item(0)?->textContent ?? '');

    expect($stat('Recorded'))->toBe('0')
        ->and($stat('Not recorded yet'))->toBe((string) count(EngagementSignal::cases()));
});

it('opens on the group the address names, and on all of them for one it does not offer', function () {
    $admin = User::factory()->admin()->create();

    expect($this->actingAs($admin)->get('/admin/engagement/signals?group=games')->getContent())->toContain("group: 'games',")->toContain("selected: 'games',")
        ->and($this->actingAs($admin)->get('/admin/engagement/signals?group=nonsense')->getContent())->toContain("group: '',");
});

it('sits in the Engagement section', function () {
    expect(EngagementSignalsPage::getNavigationGroup())->toBe(AdminNavigationGroup::ENGAGEMENT)
        ->and(EngagementSignalsPage::getNavigationLabel())->toBe('Signals');
});

it('is closed to anyone but an active administrator', function (Closure $make) {
    $this->actingAs($make())->get('/admin/engagement/signals')->assertForbidden();
})->with([
    'a moderator' => [fn () => User::factory()->moderator()->create()],
    'a member' => [fn () => User::factory()->create()],
    'a banned administrator' => [fn () => User::factory()->admin()->banned()->create()],
]);

it('sends a guest to sign in', function () {
    $this->get('/admin/engagement/signals')->assertRedirect(route('filament.admin.auth.login'));
});
