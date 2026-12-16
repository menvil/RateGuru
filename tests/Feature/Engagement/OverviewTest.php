<?php

use App\Actions\Translations\UpdateProjectTranslationAction;
use App\Enums\UserStatus;
use App\Filament\Pages\EngagementOverviewPage;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardScore;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\EngagementQuest;
use App\Models\ProjectSettings;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * Engagement → Overview (docs/admin/engagement.md, "Overview"): the figures,
 * what is waiting on someone, the medals earned most lately, and the quests
 * running.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    // Saturday, 12 December 2026, noon: the week's boards close in a day and a half.
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00'));
    $this->actingAs($this->admin = User::factory()->admin()->create());
});

it('says Engagement is off on the site, and that a medal waits for a signal not recorded yet', function () {
    EngagementMedal::query()->where('key', 'getting-warm')->update([
        'condition' => json_encode(['match' => 'all', 'rows' => [['signal' => 'duel.sent', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]]),
    ]);

    Livewire::test(EngagementOverviewPage::class)
        ->assertSee('Members do not see Engagement yet')
        ->assertSee('waits for a signal the site does not record yet');
});

it('counts the translations of Engagement’s names made from English changed since', function () {
    allowEngagementOnSite();
    [$target] = twoTranslatedLocales();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $medal->update(['status' => EngagementMedal::ACTIVE]);
    app(UpdateProjectTranslationAction::class)->handle($this->admin, "engagement_medals:{$medal->id}:name", $target, 'Разогрев');
    $medal->update(['name' => 'Warming up']);

    Livewire::test(EngagementOverviewPage::class)->assertSee('1 translation of Engagement’s names to update');
});

it('lists a leaderboard closing within two days, the medals earned lately and the quests running', function () {
    allowEngagementOnSite();
    EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly points', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    EngagementQuest::query()->where('key', 'daily-set')->update(['status' => 'active']);
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $member = User::factory()->create();
    EngagementProfile::query()->create(['user_id' => $member->id, 'xp' => 10, 'level' => 1]);
    EngagementMedalAward::query()->create(['user_id' => $member->id, 'medal_id' => $medal->id, 'tier' => 0, 'period' => '', 'source' => 'rule', 'awarded_at' => CarbonImmutable::now()->subDay()]);

    Livewire::test(EngagementOverviewPage::class)
        ->assertSee('Weekly points closes in 1 day and 12 hours')
        ->assertSee($medal->name)
        ->assertSee('Daily set')
        ->assertViewHas('members', 1)
        ->assertViewHas('boards', 1)
        ->assertViewHas('quests', 1);
});

it('counts as running what members see running, and players as the board ranks them', function () {
    allowEngagementOnSite();
    EngagementBoard::query()->create(['key' => 'winter', 'name' => 'Winter', 'measure' => 'points', 'period' => 'season', 'starts_on' => '2027-01-01', 'ends_on' => '2027-02-01', 'status' => 'active']);
    $weekly = EngagementBoard::query()->create(['key' => 'weekly', 'name' => 'Weekly points', 'measure' => 'points', 'period' => 'week', 'status' => 'active']);
    [$ann, $bob] = User::factory()->count(2)->create()->all();
    $bob->forceFill(['status' => UserStatus::Banned])->save();

    foreach ([$ann, $bob] as $member) {
        EngagementBoardScore::query()->create(['board_id' => $weekly->id, 'period' => '2026-w50', 'user_id' => $member->id, 'score' => 10]);
    }

    Livewire::test(EngagementOverviewPage::class)
        ->assertViewHas('boards', 1)
        ->assertSee('1 player.');
});
