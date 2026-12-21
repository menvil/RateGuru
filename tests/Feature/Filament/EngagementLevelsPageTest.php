<?php

use App\Filament\Pages\EngagementLevelsPage;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementLadderStep;
use App\Models\EngagementProfile;
use App\Models\EngagementXpGroup;
use App\Models\EngagementXpRule;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Engagement → Levels and XP: the XP rules and the site's levels, edited in
 * one draft and saved together from the top bar, for an active administrator
 * alone (docs/admin/engagement.md).
 */
beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('draws the screen in Admin v2, saving from the top bar', function () {
    $html = $this->get('/admin/engagement/levels')->assertOk()->getContent();

    expect($html)->toContain('<h1 id="rg-admin-engagement-levels-title" class="rg-admin-page-header__title">Levels and XP</h1>')
        ->toContain('XP measures taking part and only grows. It comes from games, duels and actions on the site, and sets the site level.')
        ->toContain("\$dispatch('save-engagement-levels')")
        ->toContain("\$dispatch('discard-engagement-levels')")
        ->not->toContain('fi-header-heading');

    $dom = livewireDom($html);

    expect(collect($dom->query('//*[contains(concat(" ", normalize-space(@class), " "), " rg-admin-tab ")]'))->map(fn (DOMNode $tab): string => trim($tab->textContent))->all())
        ->toBe(['Actions on the site', 'Games', 'Duels', 'Site levels']);
});

it('lists the actions on the site with their XP, and a daily limit or Once', function () {
    $dom = livewireDom($this->get('/admin/engagement/levels')->getContent());
    $row = fn (string $label): string => trim(preg_replace('/\s+/', ' ', $dom->query('//*[@role="row"][.//*[contains(@class, "rg-admin-table__primary")][normalize-space()="'.$label.'"]]')->item(0)?->textContent ?? ''));

    expect($dom->query('//*[@role="table"][@aria-label="XP for actions on the site"]//*[@role="row"][not(contains(@class, "--head"))]')->length)->toBe(7)
        ->and($row('Signed up'))->toContain('Created an account.')->toContain('Once In an account’s life')
        ->and($row('Voted on a post'))->toContain('a day')
        ->and($dom->query('//input[@id="rg-admin-engagement-levels-xp-vote-cast"]')->item(0)?->getAttribute('value'))->toBe('1')
        ->and($dom->query('//input[@id="rg-admin-engagement-levels-limit-vote-cast"]')->item(0)?->getAttribute('value'))->toBe('30')
        ->and($dom->query('//input[@id="rg-admin-engagement-levels-limit-account-registered"]')->length)->toBe(0);
});

it('opens the tab the address names, and the first for anything else', function (string $tab, string $opened) {
    Livewire::withQueryParams(['tab' => $tab])->test(EngagementLevelsPage::class)->assertSet('tab', $opened);
})->with([
    'a tab' => ['levels', 'levels'],
    'no such tab' => ['nonsense', 'actions'],
]);

it('draws the games, the duels and the site levels on their tabs', function () {
    $games = $this->get('/admin/engagement/levels?tab=games')->getContent();

    expect($games)->toContain('Finished the game')->toContain('Full score')->toContain('Perfect game')->toContain('Beat your own best')
        ->toContain('Replaying a version already finished')->toContain('Daily cap from games and duels')
        ->toContain('one score, from 0 to 100% of the best possible');

    $dom = livewireDom($games);

    expect($dom->query('//input[@id="rg-admin-engagement-levels-games-replay-percent"]')->item(0)?->getAttribute('value'))->toBe('25')
        ->and($dom->query('//input[@id="rg-admin-engagement-levels-games-daily-cap"]')->item(0)?->getAttribute('value'))->toBe('300');

    expect($this->get('/admin/engagement/levels?tab=duels')->getContent())->toContain('Duel won')->toContain('Duel lost, every round played')
        ->toContain('once duels keep a rating for each player');

    $levels = livewireDom($this->get('/admin/engagement/levels?tab=levels')->getContent());

    expect($levels->query('//*[@role="table"][@aria-label="Site levels"]//*[@role="row"][not(contains(@class, "--head"))]')->length)->toBe(10)
        ->and($levels->query('//input[@id="rg-admin-engagement-levels-name-1"]')->item(0)?->getAttribute('value'))->toBe('Newbie')
        // Level 1 starts at 0, never edited.
        ->and($levels->query('//input[@id="rg-admin-engagement-levels-from-1"]')->length)->toBe(0)
        ->and($levels->query('//input[@id="rg-admin-engagement-levels-from-10"]')->item(0)?->getAttribute('value'))->toBe('50000')
        ->and(trim(preg_replace('/\s+/', ' ', $levels->query('//*[contains(@class, "rg-admin-card__footer")]')->item(0)?->textContent ?? '')))
        ->toStartWith('Level names are the English reference; other languages are Translation Center’s, in its Levels section once Engagement is on the site.');
});

it('counts the members with XP, the median level, and the members at each level with their share, in one query', function () {
    foreach ([[1, 10], [1, 10], [2, 120], [2, 150], [7, 6000], [1, 0], [9, 0]] as [$level, $xp]) {
        EngagementProfile::query()->create(['user_id' => User::factory()->create()->id, 'xp' => $xp, 'level' => $level]);
    }

    $profileReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$profileReads): void {
        $profileReads += str_contains($query->sql, 'engagement_profiles') ? 1 : 0;
    });

    $dom = livewireDom($this->get('/admin/engagement/levels?tab=levels')->getContent());
    $stat = fn (string $label): string => trim($dom->query('//div[@class="rg-admin-stat"][dt[normalize-space()="'.$label.'"]]/dd')->item(0)?->textContent ?? '');
    $cells = fn (int $position): array => collect($dom->query('//*[@role="row"][.//input[@id="rg-admin-engagement-levels-name-'.$position.'"]]/*[@role="cell"]'))->map(fn (DOMNode $cell): string => trim($cell->textContent))->all();

    // A profile with no XP is no member with XP: it counts nowhere.
    expect($stat('Members with XP'))->toBe('5')
        ->and($stat('Median level'))->toBe('Level 2')
        ->and(array_slice($cells(1), -2))->toBe(['2', '40%'])
        ->and(array_slice($cells(7), -2))->toBe(['1', '20%'])
        ->and(array_slice($cells(3), -2))->toBe(['0', '0%'])
        ->and(array_slice($cells(9), -2))->toBe(['0', '0%'])
        ->and($profileReads)->toBe(1);
});

it('takes the level of the member in the middle, the lower of the two for an even count', function (array $levels, string $median) {
    foreach ($levels as $level) {
        EngagementProfile::query()->create(['user_id' => User::factory()->create()->id, 'xp' => 10, 'level' => $level]);
    }

    $dom = livewireDom($this->get('/admin/engagement/levels')->getContent());

    expect(trim($dom->query('//div[@class="rg-admin-stat"][dt[normalize-space()="Median level"]]/dd')->item(0)?->textContent ?? ''))->toBe($median);
})->with([
    'one member' => [[4], 'Level 4'],
    'an odd count' => [[5, 1, 3], 'Level 3'],
    'an even count' => [[1, 3, 3, 5], 'Level 3'],
    'an even count split between two levels' => [[1, 1, 3, 5], 'Level 1'],
]);

it('says there is no median level while nobody has XP', function () {
    $dom = livewireDom($this->get('/admin/engagement/levels')->getContent());

    expect(trim($dom->query('//div[@class="rg-admin-stat"][dt[normalize-space()="Median level"]]/dd')->item(0)?->textContent ?? ''))->toBe('—');
});

it('sits in the Engagement section, before Signals', function () {
    expect(EngagementLevelsPage::getNavigationGroup())->toBe(AdminNavigationGroup::ENGAGEMENT)
        ->and(EngagementLevelsPage::getNavigationLabel())->toBe('Levels and XP')
        ->and(EngagementLevelsPage::getNavigationSort())->toBeLessThan(90);
});

it('is closed to anyone but an active administrator', function (Closure $make) {
    $this->actingAs($make())->get('/admin/engagement/levels')->assertForbidden();
})->with([
    'a moderator' => [fn () => User::factory()->moderator()->create()],
    'a member' => [fn () => User::factory()->create()],
    'a banned administrator' => [fn () => User::factory()->admin()->banned()->create()],
]);

it('sends a guest to sign in', function () {
    auth()->logout();

    $this->get('/admin/engagement/levels')->assertRedirect(route('filament.admin.auth.login'));
});

it('refuses the page to a moderator on every request', function () {
    Livewire::actingAs(User::factory()->moderator()->create())->test(EngagementLevelsPage::class)->assertForbidden();
});

it('saves every tab together, and has nothing unsaved after', function () {
    $finished = xpRule('game.completed')->option('finished');

    Livewire::test(EngagementLevelsPage::class)
        ->set('data.actions.vote-cast.xp', '2')
        ->set('data.actions.vote-cast.daily_limit', '0')
        ->set('data.actions.comment-kept.daily_limit', 8)
        ->set('data.actions.account-registered.xp', 30)
        ->set('data.games.full', 40)
        ->set('data.games.perfect', 20)
        ->set('data.games.replay_percent', 30)
        ->set('data.games.daily_cap', 0)
        ->set('data.duels.won', 25)
        ->set('data.levels.3.name', '  Fan ')
        ->set('data.levels.3.threshold', 350)
        ->dispatch('save-engagement-levels')
        ->assertHasNoErrors()
        ->assertDispatched('rg-admin-toast', message: 'XP rules saved. They apply from now on; XP already given stays.')
        ->assertSet('saved.actions.vote-cast.daily_limit', 0)
        ->assertSet('data.levels.3.name', 'Fan')
        ->assertSet('saved.levels.3.name', 'Fan');

    expect(xpRule('vote.cast'))->xp->toBe(2)->daily_limit->toBeNull()
        ->and(xpRule('comment.kept')->daily_limit)->toBe(8)
        ->and(xpRule('account.registered'))->xp->toBe(30)->once->toBeTrue()->daily_limit->toBeNull()
        ->and(xpRule('game.completed')->xp)->toBe(40)
        ->and(xpRule('game.completed')->option('replay_percent'))->toBe(30)
        // A value left as it was keeps what is stored.
        ->and(xpRule('game.completed')->option('finished'))->toBe($finished)
        ->and(xpRule('game.perfect')->xp)->toBe(20)
        ->and(xpRule('duel.won')->xp)->toBe(25)
        ->and(xpRule('duel.lost')->xp)->toBe(5)
        ->and(EngagementXpGroup::query()->where('key', 'games')->sole()->daily_cap)->toBeNull()
        ->and(siteLevelStep(3))->name->toBe('Fan')->threshold->toBe(350)
        ->and(siteLevelStep(4)->threshold)->toBe(750);
});

it('writes only what this draft changed, keeping what another administrator saved since', function () {
    $page = Livewire::test(EngagementLevelsPage::class);

    // Saved elsewhere after this page was read.
    EngagementXpRule::query()->where('signal', 'post.published')->update(['xp' => 40]);
    siteLevelStep(2)->forceFill(['name' => 'Scout'])->save();

    $page->set('data.actions.vote-cast.xp', 3)
        ->set('data.levels.5.name', 'Pro')
        ->dispatch('save-engagement-levels')
        ->assertHasNoErrors()
        // The draft becomes what is stored now, theirs included.
        ->assertSet('data.actions.post-published.xp', 40)
        ->assertSet('data.levels.2.name', 'Scout');

    expect(xpRule('post.published')->xp)->toBe(40)
        ->and(xpRule('vote.cast')->xp)->toBe(3)
        ->and(siteLevelStep(2)->name)->toBe('Scout')
        ->and(siteLevelStep(5)->name)->toBe('Pro');
});

it('refuses a level that does not start above the one before, and saves nothing', function () {
    Livewire::withQueryParams(['tab' => 'levels'])->test(EngagementLevelsPage::class)
        ->set('data.actions.vote-cast.xp', 4)
        ->set('data.levels.4.threshold', 300)
        ->set('data.levels.6.threshold', 1500)
        ->dispatch('save-engagement-levels')
        ->assertHasErrors(['data.levels.4.threshold', 'data.levels.6.threshold'])
        ->assertSee('Enter more than 300: each level starts above the one before.')
        ->assertNotDispatched('rg-admin-toast');

    expect(xpRule('vote.cast')->xp)->toBe(1)
        ->and(siteLevelStep(4)->threshold)->toBe(750);
});

it('says an out-of-order level on the threshold that moved', function (array $thresholds, string $refused, string $message, string $untouched) {
    $page = Livewire::withQueryParams(['tab' => 'levels'])->test(EngagementLevelsPage::class);

    foreach ($thresholds as $position => $threshold) {
        $page->set("data.levels.{$position}.threshold", $threshold);
    }

    $page->dispatch('save-engagement-levels')
        ->assertHasErrors([$refused])
        ->assertHasNoErrors([$untouched]);

    expect($page->errors()->first($refused))->toBe($message);
})->with([
    // Level 5 starts at 1,500 and level 4 at 750.
    'level 4 raised past level 5' => [[4 => 2000], 'data.levels.4.threshold', 'Enter less than 1,500: each level starts below the one after.', 'data.levels.5.threshold'],
    'level 5 lowered under level 4' => [[5 => 700], 'data.levels.5.threshold', 'Enter more than 750: each level starts above the one before.', 'data.levels.4.threshold'],
    'both moved' => [[4 => 2000, 5 => 1800], 'data.levels.5.threshold', 'Enter more than 2,000: each level starts above the one before.', 'data.levels.4.threshold'],
]);

it('trims a level’s name before it is checked, compared and saved', function () {
    $this->travelTo(now()->addMinute());

    Livewire::test(EngagementLevelsPage::class)
        // Its own name between spaces is no change; forty letters between spaces are forty letters.
        ->set('data.levels.2.name', '  Explorer  ')
        ->set('data.levels.3.name', '  '.str_repeat('a', 40).'  ')
        ->dispatch('save-engagement-levels')
        ->assertHasNoErrors()
        ->assertSet('data.levels.2.name', 'Explorer');

    expect(siteLevelStep(2)->updated_at->lessThan(now()))->toBeTrue()
        ->and(siteLevelStep(3)->name)->toBe(str_repeat('a', 40));
});

it('refuses a value out of its range, and says what to enter', function (string $path, mixed $value, string $message) {
    $page = Livewire::test(EngagementLevelsPage::class)
        ->set($path, $value)
        ->dispatch('save-engagement-levels')
        ->assertHasErrors([$path])
        ->assertNotDispatched('rg-admin-toast');

    expect($page->errors()->first($path))->toBe($message);
})->with([
    'an XP over the most' => ['data.actions.vote-cast.xp', 10001, 'Enter a whole number from 0 to 10,000.'],
    'a negative XP' => ['data.duels.lost', -1, 'Enter a whole number from 0 to 10,000.'],
    'a daily limit over the most' => ['data.actions.vote-cast.daily_limit', 1001, 'Enter a whole number from 0 to 1,000. 0 is no limit.'],
    'a replay share over 100' => ['data.games.replay_percent', 101, 'Enter a whole number from 0 to 100.'],
    'a daily cap over the most' => ['data.games.daily_cap', 100001, 'Enter a whole number from 0 to 100,000. 0 is no cap.'],
    'a level from 0' => ['data.levels.2.threshold', 0, 'Enter a whole number from 1 to 10,000,000.'],
    'a level with no name' => ['data.levels.2.name', '  ', 'Enter the level’s name.'],
    'a level name too long' => ['data.levels.2.name', str_repeat('a', 41), 'Keep it to 40 characters or fewer.'],
]);

it('names the tabs holding a refused value', function () {
    Livewire::withQueryParams(['tab' => 'actions'])->test(EngagementLevelsPage::class)
        ->set('data.games.full', 10001)
        ->set('data.levels.2.name', '')
        ->dispatch('save-engagement-levels')
        ->assertSee('Some values can’t be saved yet: Games and Site levels. Each field says what to change.');
});

it('reads nothing a request adds beside the values', function () {
    Livewire::test(EngagementLevelsPage::class)
        ->set('data.actions.forged-rule', ['xp' => 999])
        ->set('data.levels.99', ['name' => 'Forged', 'threshold' => 99999999])
        ->set('data.actions.vote-cast.xp', 2)
        ->dispatch('save-engagement-levels')
        ->assertHasNoErrors()
        ->assertSet('data.levels', fn (array $levels): bool => ! array_key_exists(99, $levels));

    expect(EngagementLadderStep::query()->count())->toBe(10)
        ->and(EngagementXpRule::query()->where('xp', 999)->exists())->toBeFalse();
});

it('puts the saved values back on Discard', function () {
    Livewire::test(EngagementLevelsPage::class)
        ->set('data.actions.vote-cast.xp', 7)
        ->set('data.levels.2.name', 'Scout')
        ->dispatch('discard-engagement-levels')
        ->assertSet('data.actions.vote-cast.xp', 1)
        ->assertSet('data.levels.2.name', 'Explorer');
});

it('refuses a save from an administrator made a moderator since the page opened, and saves nothing', function () {
    $page = Livewire::test(EngagementLevelsPage::class);

    // Demoted elsewhere: the signed-in copy of the account still says administrator, the row no longer does.
    User::query()->whereKey($this->admin->id)->update(['role' => 'moderator']);

    $page->set('data.actions.vote-cast.xp', 9)
        ->dispatch('save-engagement-levels')
        ->assertDispatched('rg-admin-toast', message: 'You can no longer manage Engagement.', tone: 'error');

    expect(xpRule('vote.cast')->xp)->toBe(1);
});

it('refuses a moderator\'s forged save on the page itself, opened before the account was demoted', function () {
    $page = Livewire::test(EngagementLevelsPage::class)->set('data.actions.vote-cast.xp', 9);

    // The same session, demoted since the page was drawn.
    $this->admin->forceFill(['role' => 'moderator'])->save();

    $page->call('save')->assertForbidden();

    expect(xpRule('vote.cast')->xp)->toBe(1);
});

it('keeps a refused save’s reason on the page after its toast is gone, until the draft is saved or let go', function () {
    $page = Livewire::test(EngagementLevelsPage::class)->set('data.actions.vote-cast.xp', '3');
    User::query()->whereKey($this->admin->id)->update(['role' => 'moderator']);

    $page->dispatch('save-engagement-levels')
        ->assertSet('refusal', 'You can no longer manage Engagement.')
        ->assertSee('You can no longer manage Engagement.')
        ->dispatch('discard-engagement-levels')
        ->assertSet('refusal', null);
});
