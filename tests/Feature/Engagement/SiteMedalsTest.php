<?php

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Actions\Engagement\TellMedalSummariesAction;
use App\Actions\Translations\UpdateProjectTranslationAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Translations\CannotSaveTranslationException;
use App\Filament\Pages\TranslationCenterPage;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Livewire\Account\GuruJourneyPage;
use App\Livewire\Engagement\EngagementMoment;
use App\Livewire\Engagement\MedalPage;
use App\Livewire\Notifications\NotificationBell;
use App\Livewire\Profile\ProfilePage;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\SiteMedals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * Medals on the site (docs/architecture/engagement.md, "On the site"): a
 * member's showcase on their profile, a medal's page, a medal earned told at
 * once and those given without a word told together, and the medals a member
 * is closest to on their journey — none of it while Engagement is off.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    $this->member = User::factory()->create();
    EngagementMedal::query()->whereIn('key', ['game-on', 'voter', 'eternal-guru'])->update(['status' => EngagementMedal::ACTIVE]);
});

function castVotes(User $member, int $count): void
{
    foreach (range(1, $count) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }
}

it('tells a medal earned at once while Engagement is on, and keeps the medals given without a word for one summary', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    $notice = $this->member->notifications()->sole();

    expect($notice->type)->toBe(MedalEarnedNotification::class)
        ->and($notice->data['tier'])->toBe(1)
        ->and(EngagementMedalAward::query()->sole()->notified_at)->not->toBeNull();

    // Switched on: the members whose history earns it get it, and are told later, together.
    EngagementMedal::query()->where('key', 'first-impression')->update(['status' => EngagementMedal::DRAFT]);
    app(ManageMedalsAction::class)->activate(User::factory()->admin()->create(), EngagementMedal::query()->where('key', 'first-impression')->sole());

    expect(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()))->toBe(0);

    $this->travel(TellMedalSummariesAction::SETTLE_MINUTES + 1)->minutes();

    expect(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()))->toBe(1)
        ->and($this->member->notifications()->where('type', MedalsSummaryNotification::class)->sole())
        ->data->toMatchArray(['count' => 1, 'message_params' => ['count' => 1]])
        ->and(EngagementMedalAward::query()->whereNull('notified_at')->exists())->toBeFalse();
});

it('tells nothing while Engagement is off, then everything in one summary once it is on', function () {
    castVotes($this->member, 10);

    expect($this->member->notifications()->count())->toBe(0)
        ->and(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()->addHour()))->toBe(0);

    allowEngagementOnSite();

    expect(app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now()->addHour()))->toBe(1);
});

it('shows a member showcase on their profile, a hidden medal not earned as a silhouette', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    Livewire::test(ProfilePage::class, ['username' => $this->member->username])
        ->call('setTab', 'medals')
        ->assertSee('The Voter')
        ->assertSee('Bronze')
        ->assertSee('Hidden medal')
        ->assertDontSee('Eternal Guru')
        // Of Activity's medals switched on, The Voter alone.
        ->assertSee('1 of 1');
});

it('links a showcase medal only where the viewer may open its page', function () {
    allowEngagementOnSite();
    EngagementMedal::query()->where('key', 'eternal-guru')->update(['condition' => json_encode(['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]])]);
    castVotes($this->member, 1);
    $showcase = fn (?User $viewer) => collect(app(SiteMedals::class)->showcase($this->member, $viewer))->flatMap(fn (array $collection): array => $collection['medals'])->keyBy('key');

    expect($showcase($this->member)['eternal-guru']['linked'])->toBeTrue()
        ->and($showcase(User::factory()->create())['eternal-guru']['linked'])->toBeFalse()
        ->and($showcase(null)['voter']['linked'])->toBeTrue();
});

it('shows a medal moment at the highest tier one count gave, reading its tiers together', function () {
    allowEngagementOnSite();
    castVotes($this->member, 50);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->call('claim')
        ->assertSee('The Voter · Silver')
        ->call('seen');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('lists each member once among those who earned a medal recently, members only', function () {
    allowEngagementOnSite();
    castVotes($this->member, 50);
    $moderator = User::factory()->moderator()->create();
    EngagementMedalAward::query()->create(['user_id' => $moderator->id, 'medal_id' => EngagementMedal::query()->where('key', 'voter')->value('id'), 'tier' => 1, 'source' => 'manual', 'awarded_at' => now()]);

    $recent = Livewire::test(MedalPage::class, ['key' => 'voter'])->viewData('recent');

    expect($recent->pluck('id')->all())->toBe([$this->member->id]);
});

it('lists a member once however many weeks they earned a medal, and the members before them after', function () {
    allowEngagementOnSite();
    $voter = EngagementMedal::query()->where('key', 'voter')->value('id');
    $earlier = User::factory()->create();
    EngagementMedalAward::query()->create(['user_id' => $earlier->id, 'medal_id' => $voter, 'tier' => 0, 'period' => '2025-w01', 'source' => 'manual', 'awarded_at' => now()->subWeeks(60)]);

    // More weeks of it than a page of recent awards holds.
    foreach (range(1, 50) as $week) {
        EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $voter, 'tier' => 0, 'period' => "2026-w{$week}", 'source' => 'manual', 'awarded_at' => now()->subWeeks(51 - $week)]);
    }

    $recent = Livewire::test(MedalPage::class, ['key' => 'voter'])->viewData('recent');

    expect($recent->pluck('id')->all())->toBe([$this->member->id, $earlier->id]);
});

it('shows a medal page no more once it is a draft again, or Engagement is switched off, to a page kept open', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);
    $page = Livewire::actingAs($this->member)->test(MedalPage::class, ['key' => 'voter'])->assertSee('The Voter');

    EngagementMedal::query()->where('key', 'voter')->update(['status' => EngagementMedal::DRAFT]);

    $page->call('$refresh')->assertStatus(404);
});

it('shows a medal page while Engagement is on, a hidden one only to who has it', function () {
    $this->get(route('medals.show', 'voter'))->assertNotFound();

    allowEngagementOnSite();
    castVotes($this->member, 10);

    Livewire::actingAs($this->member)->test(MedalPage::class, ['key' => 'voter'])
        ->assertSee('The Voter')
        ->assertSee('Cast 10 votes.')
        ->assertSee('Cast 5,000 votes.')
        ->assertSee('You earned it on')
        ->assertSee('@'.$this->member->username);

    $this->get(route('medals.show', 'eternal-guru'))->assertNotFound();
});

it('shows the medal a moment says, and reads its notice when closed', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->call('claim')
        ->assertSee('New medal!')
        ->assertSee('The Voter · Bronze')
        ->call('seen');

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('shows the medals a member is closest to on their journey', function () {
    allowEngagementOnSite();
    castVotes($this->member, 12);

    // 12 votes: Silver at 50 is next for The Voter.
    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('Your next medals')
        ->assertSee('The Voter · Silver')
        ->assertSee('12 of 50');
});

it('never shows a draft, nor an archived medal but to who has it, on a profile or at its page', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    $stranger = User::factory()->create();

    // Archived: on its holder's profile, and its page theirs alone.
    $voter->update(['status' => EngagementMedal::ARCHIVED]);
    $shown = fn (User $owner): array => collect(app(SiteMedals::class)->showcase($owner))->flatMap(fn (array $collection): array => array_column($collection['medals'], 'key'))->all();

    expect($shown($this->member))->toContain('voter')
        ->and($shown($stranger))->not->toContain('voter')
        ->and(SiteMedals::visibleTo($voter->fresh(), $this->member))->toBeTrue()
        ->and(SiteMedals::visibleTo($voter->fresh(), $stranger))->toBeFalse()
        ->and(SiteMedals::visibleTo($voter->fresh(), null))->toBeFalse();

    // Back to a draft: nowhere, had or not.
    $voter->update(['status' => EngagementMedal::DRAFT]);

    expect($shown($this->member))->not->toContain('voter')
        ->and(SiteMedals::visibleTo($voter->fresh(), $this->member))->toBeFalse();
});

it('takes back a medal’s notice with it, and never says it in a moment', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);

    app(ManageMedalsAction::class)->revoke(User::factory()->admin()->create(), EngagementMedalAward::query()->sole(), 'Given by mistake.');

    $this->actingAs($this->member);

    expect($this->member->notifications()->where('type', MedalEarnedNotification::class)->exists())->toBeFalse();
    Livewire::test(EngagementMoment::class)->call('claim')->assertSet('kind', '');
});

it('takes back one week’s notice of a medal given each week, the other week’s kept', function () {
    allowEngagementOnSite();
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();

    foreach (['2026-w50', '2026-w51'] as $week) {
        EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $voter->id, 'tier' => 0, 'period' => $week, 'source' => 'manual', 'awarded_at' => now(), 'notified_at' => now()]);
        $this->member->notify(new MedalEarnedNotification($voter->id, $voter->key, 0, $week));
    }

    app(ManageMedalsAction::class)->revoke(User::factory()->admin()->create(), EngagementMedalAward::query()->where('period', '2026-w50')->sole(), 'Given by mistake.');

    expect($this->member->notifications()->where('type', MedalEarnedNotification::class)->get()->pluck('data.period')->all())->toBe(['2026-w51']);
});

it('leaves a medal taken back out of a summary, and lets a summary left with none go', function () {
    allowEngagementOnSite();
    $admin = User::factory()->admin()->create();

    foreach (['voter' => 1, 'game-on' => 0] as $key => $tier) {
        EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => EngagementMedal::query()->where('key', $key)->value('id'), 'tier' => $tier, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
    }

    app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());
    $gameOn = EngagementMedalAward::query()->whereHas('medal', fn ($medal) => $medal->where('key', 'game-on'))->sole();
    app(ManageMedalsAction::class)->revoke($admin, $gameOn, 'Given by mistake.');

    expect($this->member->notifications()->where('type', MedalsSummaryNotification::class)->sole()->data)
        ->toMatchArray(['medals' => [EngagementMedal::query()->where('key', 'voter')->value('id')], 'count' => 1, 'message_params' => ['count' => 1]]);

    app(ManageMedalsAction::class)->revoke($admin, EngagementMedalAward::query()->whereNull('revoked_at')->sole(), 'Given by mistake.');

    expect($this->member->notifications()->where('type', MedalsSummaryNotification::class)->exists())->toBeFalse();
});

it('counts a medal once across the summaries that tell of it', function () {
    allowEngagementOnSite();
    $voter = EngagementMedal::query()->where('key', 'voter')->value('id');

    // Bronze told in one summary, Silver given later from history and told in another.
    foreach ([1, 2] as $tier) {
        EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $voter, 'tier' => $tier, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
        app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());
    }

    expect($this->member->notifications()->where('type', MedalsSummaryNotification::class)->count())->toBe(2);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)
        ->call('claim')->assertSet('kind', 'medals')->assertSet('what.count', 1);
});

it('never says in a moment a medal back to a draft, its notice left for when it is on again', function () {
    allowEngagementOnSite();
    castVotes($this->member, 10);
    EngagementMedal::query()->where('key', 'voter')->update(['status' => EngagementMedal::DRAFT]);

    Livewire::actingAs($this->member)->test(EngagementMoment::class)->call('claim')->assertSet('kind', '');

    expect($this->member->unreadNotifications()->where('type', MedalEarnedNotification::class)->count())->toBe(1);
});

it('leads a summary in the bell to the member’s medals under the name they have now', function () {
    allowEngagementOnSite();
    EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => EngagementMedal::query()->where('key', 'game-on')->value('id'), 'tier' => 0, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
    app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());
    $this->member->forceFill(['username' => 'renamed_guru'])->save();

    $address = route('profile.show', ['username' => 'renamed_guru', 'tab' => 'medals']);
    $this->actingAs($this->member->fresh())->get(route('notifications.open', $this->member->notifications()->sole()->id))->assertRedirect($address);

    // Read by now, the bell itself names the address.
    Livewire::actingAs($this->member->fresh())->test(NotificationBell::class)->assertSeeHtml('href="'.e($address).'"');
});

it('counts the medals of a summary, not their tiers, and says every summary not read in one moment', function () {
    allowEngagementOnSite();
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    // Bronze and Silver of one medal, given without a word.
    foreach ([1, 2] as $tier) {
        EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => $voter->id, 'tier' => $tier, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
    }

    app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());

    expect($this->member->notifications()->sole()->data['count'])->toBe(1);

    EngagementMedalAward::query()->create(['user_id' => $this->member->id, 'medal_id' => EngagementMedal::query()->where('key', 'game-on')->value('id'), 'tier' => 0, 'source' => EngagementMedalAward::FROM_HISTORY, 'awarded_at' => now()->subHour()]);
    app(TellMedalSummariesAction::class)->handle(CarbonImmutable::now());
    $this->actingAs($this->member);

    Livewire::test(EngagementMoment::class)->assertSet('kind', '')
        ->call('claim')->assertSet('kind', 'medals')->assertSet('what.count', 2)->assertCount('notices', 1);

    expect($this->member->unreadNotifications()->count())->toBe(0);
});

it('lets a medal’s history asked for again go on, never written over by the run it replaced', function () {
    $firstImpression = EngagementMedal::query()->where('key', 'first-impression')->sole();
    // Met by a member with no facts at all: the run reads every member, a batch at a time.
    EngagementMedal::query()->whereKey($firstImpression->id)->update(['status' => EngagementMedal::ACTIVE, 'condition' => json_encode(['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'lte', 'value' => 5, 'period' => ['type' => 'all']]]])]);
    User::factory()->count(200)->create();
    Bus::fake();
    AwardMedalFromHistoryJob::start($firstImpression->id);
    $first = Bus::dispatched(AwardMedalFromHistoryJob::class)->sole();

    // Saved again while the first run gives its first batch.
    $asked = false;
    User::retrieved(function () use (&$asked, $firstImpression): void {
        if (! $asked) {
            $asked = true;
            AwardMedalFromHistoryJob::start($firstImpression->id);
        }
    });

    $first->handle(app(AwardMedalsAction::class));

    $runs = Bus::dispatched(AwardMedalFromHistoryJob::class);

    // The first run stops after its batch; the one asked for since starts from the first member, still the one running.
    expect($runs)->toHaveCount(2)
        ->and($runs->last()->afterUserId)->toBe(0)
        ->and($runs->last()->run)->not->toBe($first->run)
        ->and(Cache::get('engagement.medal_history_run.'.$firstImpression->id))->toBe($runs->last()->run);
});

it('gives quietly a medal a member’s facts earn while its history is still being read', function () {
    allowEngagementOnSite();
    $firstImpression = EngagementMedal::query()->where('key', 'first-impression')->sole();
    $firstImpression->update(['status' => EngagementMedal::DRAFT]);
    // A first vote, cast before the medal was switched on.
    castVotes($this->member, 1);
    Bus::fake();
    app(ManageMedalsAction::class)->activate(User::factory()->admin()->create(), $firstImpression);

    // Another medal's history, say, sends the member to be looked at before this one's run reaches them.
    expect(AwardMedalFromHistoryJob::running($firstImpression->id))->toBeTrue();

    app(AwardMedalsAction::class)->handle($this->member->fresh(), CarbonImmutable::now(), EngagementMedalAward::BY_RULE, $firstImpression->id);

    expect(EngagementMedalAward::query()->where('medal_id', $firstImpression->id)->pluck('source')->all())->toBe([EngagementMedalAward::FROM_HISTORY])
        ->and($this->member->notifications()->exists())->toBeFalse();
});

it('gives a tier’s description the form for its number, by the rules of the language it is in', function () {
    $russian = 'Отдайте {count} голос|Отдайте {count} голоса|Отдайте {count} голосов';

    expect(SiteMedals::counted($russian, 1, 'ru'))->toBe('Отдайте 1 голос')
        ->and(SiteMedals::counted($russian, 3, 'ru'))->toBe('Отдайте 3 голоса')
        ->and(SiteMedals::counted($russian, 25, 'ru'))->toBe('Отдайте 25 голосов')
        // The number as the language the text is in writes it, whichever the page is in.
        ->and(SiteMedals::counted($russian, 1000, 'ru'))->toBe("Отдайте 1\u{a0}000 голосов")
        ->and(SiteMedals::counted('Gib {count} Stimmen ab', 1000, 'de'))->toBe('Gib 1.000 Stimmen ab')
        ->and(SiteMedals::counted('Cast one vote|Cast {count} votes', 1, 'en'))->toBe('Cast one vote')
        ->and(SiteMedals::counted('Cast one vote|Cast {count} votes', 1000, 'en'))->toBe('Cast 1,000 votes')
        // By the site's own rules: Montenegrin as Serbian, its few form for 2 to 4; the spaces around a | let go.
        ->and(SiteMedals::counted('Daj {count} glas|Daj {count} glasa|Daj {count} glasova', 3, 'cnr'))->toBe('Daj 3 glasa')
        ->and(SiteMedals::counted('Cast {count} vote | Cast {count} votes', 5, 'en'))->toBe('Cast 5 votes')
        ->and(SiteMedals::counted('Cast {count} votes', 10, 'en'))->toBe('Cast 10 votes');
});

it('reads a translated description by its own language’s rules, even one that reads as the English does', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    // The same in English and Russian: 21 is a "one" in Russian, an "other" in English.
    $medal->forceFill(['type' => EngagementMedal::TIERS, 'description' => '{count} 🏆|{count} 🏆🏆', 'description_translations' => ['ru' => '{count} 🏆|{count} 🏆🏆']])->save();
    $medal->tiers()->create(['position' => 1, 'threshold' => 21]);
    app()->setLocale('ru');

    expect(app(SiteMedals::class)->present($medal->fresh(['tiers']), 1)['description'])->toBe('21 🏆');

    app()->setLocale('en');

    expect(app(SiteMedals::class)->present($medal->fresh(['tiers']), 1)['description'])->toBe('21 🏆🏆');
});

it('keeps a tier’s description able to give forms as a translation of it is saved', function () {
    [$target] = twoTranslatedLocales();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $medal->forceFill(['type' => EngagementMedal::TIERS, 'status' => EngagementMedal::ACTIVE, 'description' => 'Cast {count} vote|Cast {count} votes'])->save();

    $saved = app(UpdateProjectTranslationAction::class)->handle(User::factory()->admin()->create(), "engagement_medals:{$medal->id}:description", $target, 'Отдайте {count} голос|Отдайте {count} голоса|Отдайте {count} голосов');

    expect($saved->pluralForms)->toBeTrue();
});

it('refuses a translation of a tier’s description that leaves its threshold out of one of its forms', function () {
    [$target] = twoTranslatedLocales();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $medal->forceFill(['type' => EngagementMedal::TIERS, 'status' => EngagementMedal::ACTIVE, 'description' => 'Cast {count} vote|Cast {count} votes'])->save();
    $unit = "engagement_medals:{$medal->id}:description";
    $save = fn (string $text) => app(UpdateProjectTranslationAction::class)->handle(User::factory()->admin()->create(), $unit, $target, $text);

    // Its count of 2, 3 or 4 would show no number.
    expect(fn () => $save('Отдайте {count} голос|Отдайте голоса|Отдайте {count} голосов'))->toThrow(CannotSaveTranslationException::class);

    $save('Отдайте {count} голос|Отдайте {count} голоса|Отдайте {count} голосов');

    expect($medal->fresh()->description_translations[$target])->toBe('Отдайте {count} голос|Отдайте {count} голоса|Отдайте {count} голосов');
});

it('reads an English description by English rules for a reader whose language has none', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $medal->forceFill(['type' => EngagementMedal::TIERS, 'description' => 'Cast one vote|Cast {count} votes', 'description_translations' => null])->save();
    $medal->tiers()->create(['position' => 1, 'threshold' => 5]);
    app()->setLocale('ru');

    expect(app(SiteMedals::class)->present($medal->fresh(['tiers']), 1)['description'])->toBe('Cast 5 votes');
});

it('marks every translation of a medal’s name to check again when its English changes', function () {
    [$target] = twoTranslatedLocales();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $medal->update(['status' => EngagementMedal::ACTIVE]);
    $unit = "engagement_medals:{$medal->id}:name";
    app(UpdateProjectTranslationAction::class)->handle(User::factory()->admin()->create(), $unit, $target, 'Разогрев');

    $medal->update(['name' => 'Warming up']);
    $this->actingAs(User::factory()->admin()->create());

    expect(collect(Livewire::withQueryParams(['locale' => $target])->test(TranslationCenterPage::class)->viewData('rows'))->firstWhere('id', $unit))
        ->toMatchArray(['stored' => 'Разогрев', 'outdated' => true]);
});
