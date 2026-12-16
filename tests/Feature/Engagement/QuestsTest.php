<?php

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\CompleteQuestsAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\SaveEngagementQuestAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\EngagementQuestPage;
use App\Filament\Pages\EngagementQuestsPage;
use App\Livewire\Account\GuruJourneyPage;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementQuest;
use App\Models\EngagementQuestOffer;
use App\Models\EngagementStreak;
use App\Models\EngagementXpEntry;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\QuestCompletedNotification;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\SiteQuests;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Livewire\Livewire;

/*
 * Quests (docs/architecture/engagement.md, "Quests"): offered on their
 * schedule — a personal one once its audience matches, and kept — completed
 * once a period when every task is done, their reward given; a member's on
 * their journey; and an administrator's in Engagement → Quests.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    // Thursday, 10 December 2026.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->member = User::factory()->create();
});

/** A quest switched on, its tasks the rows given. */
function activeQuest(string $kind, array $rows, array $rewards = [['type' => 'xp', 'xp' => 40]], array $more = []): EngagementQuest
{
    static $made = 0;
    $made++;

    return EngagementQuest::query()->create([
        'key' => "quest-{$made}",
        'kind' => $kind,
        'name' => "Quest {$made}",
        'status' => EngagementQuest::ACTIVE,
        'days' => $kind === EngagementQuest::DAILY ? [0, 1, 2, 3, 4, 5, 6] : null,
        'tasks' => ['match' => 'all', 'rows' => $rows],
        'rewards' => $rewards,
        ...$more,
    ]);
}

function taskRow(string $signal, int $value, array $period = ['type' => 'today'], string $count = 'count', string $op = 'gte'): array
{
    return ['signal' => $signal, 'count' => $count, 'op' => $op, 'value' => $value, 'period' => $period];
}

function voteFor(User $member, int $post, string $at = '2026-12-10 10:00:00'): void
{
    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post), $at);
}

it('completes a daily quest once every task is done today, once a day, its XP on the fact of it', function () {
    $quest = activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 2)]);

    voteFor($this->member, 1);

    expect(EngagementQuestOffer::query()->exists())->toBeFalse();

    voteFor($this->member, 2);
    voteFor($this->member, 3);

    expect(EngagementQuestOffer::query()->sole())->period->toBe('2026-12-10')->completed_at->not->toBeNull()
        ->and(EngagementFact::query()->where('signal', 'quest.completed')->sole())->subject->toBe("quest:{$quest->key}:period:2026-12-10")->value->toBe(40)
        ->and((int) EngagementXpEntry::query()->where('signal', 'quest.completed')->sum('xp'))->toBe(40);

    // The next day is a new one.
    $this->travelTo(CarbonImmutable::parse('2026-12-11 12:00:00'));
    voteFor($this->member, 4, '2026-12-11 10:00:00');
    voteFor($this->member, 5, '2026-12-11 10:00:00');

    expect(EngagementQuestOffer::query()->whereNotNull('completed_at')->pluck('period')->all())->toBe(['2026-12-10', '2026-12-11']);
});

it('offers a daily quest on its weekdays only, a weekly one by the week, a seasonal one between its dates', function () {
    $daily = activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)], more: ['days' => [1]]);
    $weekly = activeQuest(EngagementQuest::WEEKLY, [taskRow('vote.cast', 1, ['type' => 'week'])]);
    $season = activeQuest(EngagementQuest::SEASONAL, [taskRow('vote.cast', 1, ['type' => 'season', 'from' => '2026-12-01', 'to' => '2026-12-31'])], more: ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
    $later = activeQuest(EngagementQuest::SEASONAL, [taskRow('vote.cast', 1, ['type' => 'season', 'from' => '2027-01-01', 'to' => '2027-01-31'])], more: ['starts_on' => '2027-01-01', 'ends_on' => '2027-01-31']);

    voteFor($this->member, 1);

    expect(EngagementQuestOffer::query()->whereNotNull('completed_at')->pluck('period', 'quest_id')->all())->toBe([
        $weekly->id => '2026-12-07',
        $season->id => '2026-12-01',
    ])->and($daily->periodOn('2026-12-14'))->toBe('2026-12-14')
        ->and($later->periodOn('2026-12-10'))->toBeNull();
});

it('offers a personal quest once its audience matches, and keeps it offered as doing it changes who matches', function () {
    $quest = activeQuest(EngagementQuest::PERSONAL, [taskRow('game.completed', 1, ['type' => 'rolling', 'days' => 7], 'first')], more: [
        'audience' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'all']), taskRow('game.completed', 0, ['type' => 'all'], 'count', 'eq')]],
    ]);

    voteFor($this->member, 1);

    expect(EngagementQuestOffer::query()->sole())->period->toBe('once')->completed_at->toBeNull();

    engagementFact($this->member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 1), '2026-12-10 11:00:00', null, ['game' => 'eagle-eye']);

    expect(EngagementQuestOffer::query()->sole()->completed_at)->not->toBeNull();

    // Another member who played before it was offered was never offered it.
    $other = User::factory()->create();
    engagementFact($other, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 2), '2026-12-10 09:00:00', null, ['game' => 'eagle-eye']);
    voteFor($other, 2);

    expect(EngagementQuestOffer::query()->where('user_id', $other->id)->exists())->toBeFalse()
        ->and($quest->offers()->count())->toBe(1);
});

it('gives a quest’s medal and streak freezes, freezes up to the most a member holds', function () {
    $medal = tap(EngagementMedal::query()->where('key', 'getting-warm')->sole())->update(['status' => EngagementMedal::ACTIVE]);
    activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)], [['type' => 'medal', 'medal' => $medal->key], ['type' => 'freezes', 'count' => 3]]);

    voteFor($this->member, 1);

    expect(EngagementMedalAward::query()->where('user_id', $this->member->id)->sole())->medal_id->toBe($medal->id)->source->toBe(EngagementMedalAward::FROM_QUEST)
        ->and(EngagementStreak::query()->findOrFail($this->member->id)->freezes)->toBe(2);
});

it('tells a member in the bell, while members see Engagement', function () {
    activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)]);
    voteFor($this->member, 1);

    expect($this->member->notifications()->count())->toBe(0);

    allowEngagementOnSite();
    $other = User::factory()->create();
    voteFor($other, 2);

    expect($other->notifications()->sole()->type)->toBe(QuestCompletedNotification::class);
});

it('passes over a quest whose tasks cannot be read', function () {
    $broken = activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)]);
    EngagementQuest::query()->whereKey($broken->id)->update(['tasks' => json_encode(['match' => 'all', 'rows' => [['signal' => 'nonsense']]])]);
    activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)]);

    voteFor($this->member, 1);

    expect(EngagementQuestOffer::query()->sole()->quest_id)->not->toBe($broken->id);
});

it('shows a member their quests on their journey, each task with how far they are, and when new ones come', function () {
    allowEngagementOnSite();
    activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 3)]);
    $personal = activeQuest(EngagementQuest::PERSONAL, [taskRow('game.completed', 1, ['type' => 'all'], 'first')]);
    voteFor($this->member, 1);

    Livewire::actingAs($this->member)->test(GuruJourneyPage::class)
        ->assertSee('Vote on posts')
        ->assertSee('1 of 3')
        ->assertSee('Finish games')
        ->assertSee('Reward: +40 XP')
        ->assertSee('New in 12 hours');

    // A personal quest shown is offered from then on.
    expect($personal->offers()->where('user_id', $this->member->id)->exists())->toBeTrue();
});

it('lists the quests members are offered in Translation Center while they see Engagement', function () {
    $quest = activeQuest(EngagementQuest::WEEKLY, [taskRow('vote.cast', 1, ['type' => 'week'])]);
    $catalog = app(ProjectTranslationCatalog::class);

    expect($catalog->unitsIn(ProjectContentSection::EngagementQuests))->toBe([]);

    allowEngagementOnSite();

    expect(array_map(fn ($unit): string => $unit->id, $catalog->unitsIn(ProjectContentSection::EngagementQuests)))->toBe(["engagement_quests:{$quest->id}:name"]);
});

it('forgets a member’s quests with their account', function () {
    activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)]);
    voteFor($this->member, 1);

    app(ForgetAccountEngagementAction::class)->handle($this->member->id);

    expect(EngagementQuestOffer::query()->exists())->toBeFalse();
});

// Engagement → Quests ---------------------------------------------------------------

it('makes a quest of the kind shown as a draft and opens it', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::withQueryParams(['kind' => 'weekly'])->test(EngagementQuestsPage::class)
        ->assertSee('Weekly set')
        ->dispatch('create-quest')
        ->assertRedirect(EngagementQuestPage::getUrl(['quest' => 'new-weekly-quest']));

    expect(EngagementQuest::query()->where('key', 'new-weekly-quest')->sole())->status->toBe('draft')->kind->toBe('weekly');
});

it('saves a draft quest, its tasks over its kind’s period and its reward each kind once', function () {
    $this->actingAs(User::factory()->admin()->create());
    // A medal members can earn, for the reward.
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ACTIVE]);

    Livewire::test(EngagementQuestPage::class, ['quest' => 'daily-set'])
        ->set('data.name', 'Busy day')
        ->call('toggleDay', 0)
        ->set('data.tasks.rows.0.period', ['type' => 'all'])
        ->call('addReward')
        ->dispatch('save-engagement-quest')
        ->assertHasNoErrors();

    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();

    expect($quest)->name->toBe('Busy day')->days->toBe([1, 2, 3, 4, 5, 6])
        ->and($quest->tasks['rows'][0]['period'])->toBe(['type' => 'today'])
        ->and(array_column($quest->rewards, 'type'))->toBe(['xp', 'medal']);
});

it('refuses a task a member cannot be asked to do, and a daily quest on no weekday', function () {
    $admin = User::factory()->admin()->create();
    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();
    $values = ['name' => 'Daily set', 'status' => 'draft', 'kind' => 'daily', 'days' => [1], 'starts_on' => null, 'ends_on' => null, 'audience' => null, 'tasks' => $quest->tasks, 'rewards' => $quest->rewards];
    $save = fn (array $changed) => app(SaveEngagementQuestAction::class)->handle($admin, $quest, [...$values, ...$changed]);

    expect(fn () => $save(['tasks' => ['match' => 'all', 'rows' => [taskRow('my_post.voted', 1)]]]))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => $save(['tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1), [...taskRow('game.completed', 1), 'not' => true]]]]))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => $save(['days' => []]))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => $save(['rewards' => [['type' => 'xp', 'xp' => 10], ['type' => 'xp', 'xp' => 20]]]))->toThrow(CannotManageEngagementException::class);
});

it('refuses a task met by doing nothing, a season on a day the calendar has not, and an offered quest back to a draft', function () {
    $admin = User::factory()->admin()->create();
    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();
    $values = ['name' => 'Daily set', 'status' => 'draft', 'kind' => 'daily', 'days' => [1], 'starts_on' => null, 'ends_on' => null, 'audience' => null, 'tasks' => $quest->tasks, 'rewards' => $quest->rewards];
    $save = fn (array $changed) => app(SaveEngagementQuestAction::class)->handle($admin, $quest->fresh(), [...$values, ...$changed]);

    expect(fn () => $save(['tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 3, op: 'lte')]]]))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => $save(['tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 0)]]]))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => $save(['kind' => 'seasonal', 'starts_on' => '2026-02-31', 'ends_on' => '2026-03-31']))->toThrow(CannotManageEngagementException::class);

    $save(['status' => 'active']);

    expect(fn () => $save(['status' => 'draft']))->toThrow(CannotManageEngagementException::class)
        ->and($save(['status' => 'archived'])->status)->toBe('archived');
});

it('asks a quest switched on for a medal there is, while one only saved or archived keeps its own', function () {
    $admin = User::factory()->admin()->create();
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ACTIVE]);
    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();
    $values = ['name' => 'Daily set', 'status' => 'draft', 'kind' => 'daily', 'days' => [1], 'starts_on' => null, 'ends_on' => null, 'audience' => null, 'tasks' => $quest->tasks, 'rewards' => [['type' => 'medal', 'medal' => 'getting-warm']]];
    $save = fn (array $changed) => app(SaveEngagementQuestAction::class)->handle($admin, $quest->fresh(), [...$values, ...$changed]);
    $save([]);
    // Archived while the quest is a draft: switched on, it would give nothing.
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ARCHIVED]);

    expect(fn () => $save(['status' => 'active']))->toThrow(CannotManageEngagementException::class)
        ->and($quest->fresh()->status)->toBe('draft')
        // Saved as a draft, or put away archived, it keeps the reward it has.
        ->and($save(['name' => 'Daily set again'])->name)->toBe('Daily set again');

    // Switched on while the medal was there, it keeps it, archived since: renamed, archived, but not switched on again.
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ACTIVE]);
    $save(['status' => 'active']);
    EngagementMedal::query()->where('key', 'getting-warm')->update(['status' => EngagementMedal::ARCHIVED]);

    expect($save(['status' => 'active', 'name' => 'Daily round'])->name)->toBe('Daily round')
        ->and($save(['status' => 'archived', 'name' => 'Daily round'])->status)->toBe('archived')
        ->and(fn () => $save(['status' => 'active', 'name' => 'Daily round']))->toThrow(CannotManageEngagementException::class);

    // A draft archived with its medal archived too.
    $draft = app(SaveEngagementQuestAction::class)->duplicate($admin, $quest->fresh());

    expect(app(SaveEngagementQuestAction::class)->handle($admin, $draft, [...$values, 'name' => $draft->name, 'status' => 'archived'])->status)->toBe('archived');
});

it('refuses a member, and an administrator demoted meanwhile, at the quest actions themselves, changing nothing', function () {
    $member = User::factory()->create();
    $stale = User::factory()->admin()->create();
    // Demoted after the screen read them: the copy in hand still says administrator.
    User::query()->whereKey($stale->id)->update(['role' => 'moderator']);
    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();
    $values = ['name' => 'Renamed', 'status' => $quest->status, 'kind' => $quest->kind, 'days' => $quest->days, 'starts_on' => null, 'ends_on' => null, 'audience' => $quest->audience, 'tasks' => $quest->tasks, 'rewards' => $quest->rewards];
    $quests = app(SaveEngagementQuestAction::class);
    $count = EngagementQuest::query()->count();

    foreach ([$member, $stale] as $actor) {
        expect(refusedEngagementChangeAsNotAllowed(fn () => $quests->create($actor, EngagementQuest::DAILY)))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $quests->handle($actor, $quest, $values)))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $quests->duplicate($actor, $quest)))->toBeTrue();
    }

    expect(EngagementQuest::query()->count())->toBe($count)
        ->and($quest->fresh()->name)->toBe($quest->name);
});

it('gives no medal a quest or a leaderboard asked for once it is switched off, however late', function () {
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    // Archived after the quest or the close read it as on.
    $medal->update(['status' => EngagementMedal::ARCHIVED]);
    $awards = app(AwardMedalsAction::class);

    expect($awards->give($this->member, $medal, 0, '', CarbonImmutable::now(), EngagementMedalAward::FROM_QUEST))->toBeFalse()
        ->and($awards->give($this->member, $medal, 0, '', CarbonImmutable::now(), EngagementMedalAward::FROM_BOARD))->toBeFalse()
        ->and(EngagementMedalAward::query()->exists())->toBeFalse();
});

it('offers an account deleted since it was read nothing', function () {
    $quest = activeQuest(EngagementQuest::PERSONAL, [taskRow('game.completed', 1, ['type' => 'all'])]);
    $read = $this->member->fresh();
    User::query()->whereKey($this->member->id)->update(['anonymized_at' => now()]);

    expect(app(CompleteQuestsAction::class)->offer($read, $quest, CarbonImmutable::now()))->toBeFalse()
        ->and(EngagementQuestOffer::query()->count())->toBe(0);
});

it('counts down to the quest’s own Monday in a language whose week starts on another day', function () {
    activeQuest(EngagementQuest::WEEKLY, [taskRow('vote.cast', 1, ['type' => 'week'])]);
    app()->setLocale('ar');

    $weekly = collect(app(SiteQuests::class)->for($this->member, CarbonImmutable::now()))->firstWhere('kind', 'weekly');

    // Thursday noon to Monday's midnight.
    expect($weekly['refreshesIn'])->toBe(CarbonInterval::seconds((3 * 24 + 12) * 3600)->cascade()->locale('ar')->forHumans(['parts' => 2, 'join' => true]));
});

it('offers staff no quest on a journey', function () {
    activeQuest(EngagementQuest::PERSONAL, [taskRow('game.completed', 1, ['type' => 'all'], 'first')]);

    expect(app(SiteQuests::class)->for(User::factory()->moderator()->create(), CarbonImmutable::now()))->toBe([])
        ->and(EngagementQuestOffer::query()->exists())->toBeFalse();
});

it('keeps an active quest’s tasks and reward, renames it, and duplicates it into a draft to change', function () {
    $this->actingAs(User::factory()->admin()->create());
    EngagementQuest::query()->where('key', 'daily-set')->update(['status' => 'active']);

    Livewire::test(EngagementQuestPage::class, ['quest' => 'daily-set'])
        ->assertSee('Members were offered this quest')
        ->set('data.name', 'Daily round')
        ->dispatch('save-engagement-quest')
        ->assertHasNoErrors()
        ->call('duplicate')
        ->assertRedirect(EngagementQuestPage::getUrl(['quest' => 'daily-round-copy']));

    expect(EngagementQuest::query()->where('key', 'daily-set')->sole()->name)->toBe('Daily round')
        ->and(EngagementQuest::query()->where('key', 'daily-round-copy')->sole())->status->toBe('draft')->tasks->toBe(EngagementQuest::query()->where('key', 'daily-set')->sole()->tasks);

    $admin = User::factory()->admin()->create();
    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();

    expect(fn () => app(SaveEngagementQuestAction::class)->handle($admin, $quest, [
        'name' => $quest->name, 'status' => 'active', 'kind' => 'daily', 'days' => [1], 'starts_on' => null, 'ends_on' => null,
        'audience' => null, 'tasks' => $quest->tasks, 'rewards' => $quest->rewards,
    ]))->toThrow(CannotManageEngagementException::class);
});

it('completes a day’s quest by a fact of its last moments looked at after the member’s midnight', function () {
    $member = User::factory()->create();
    $quest = activeQuest(EngagementQuest::DAILY, [taskRow('vote.cast', 1)]);
    // The vote of 23:59:58, its evaluation waiting in the queue past midnight.
    EngagementFact::query()->forceCreate(['owner' => 'u:'.$member->id, 'user_id' => $member->id, 'signal' => 'vote.cast', 'subject' => 'post:1', 'occurred_at' => '2026-12-10 23:59:58', 'local_day' => '2026-12-10', 'created_at' => now()]);
    $this->travelTo(CarbonImmutable::parse('2026-12-11 00:00:03'));

    expect(app(CompleteQuestsAction::class)->handle($member, CarbonImmutable::now()))->toBe(1)
        ->and(EngagementQuestOffer::query()->where('quest_id', $quest->id)->sole())->period->toBe('2026-12-10')->completed_at->not->toBeNull();
});

it('keys a duplicate of a quest of a long name short enough for its facts to name it', function () {
    $admin = User::factory()->admin()->create();
    $quest = EngagementQuest::query()->where('key', 'daily-set')->sole();
    $quest->update(['name' => 'Finish three games and comment twice on the posts you like']);

    $copy = app(SaveEngagementQuestAction::class)->duplicate($admin, $quest->fresh());

    expect(mb_strlen($copy->key))->toBeLessThanOrEqual(40)
        ->and(EngagementSubject::of('quest', $copy->key, 'period', '2026-12-10')->key)->toStartWith('quest:');

    // A name all digits: its word before them, and the whole still short enough, a number after it too.
    $quest->update(['name' => str_repeat('7', 40)]);
    $first = app(SaveEngagementQuestAction::class)->duplicate($admin, $quest->fresh());
    $second = app(SaveEngagementQuestAction::class)->duplicate($admin, $quest->fresh());

    expect($first->key)->toBe('quest-'.str_repeat('7', 30))
        ->and($second->key)->toBe('quest-'.str_repeat('7', 30).'-2')
        ->and(EngagementSubject::of('quest', $second->key, 'period', '2026-12-10')->key)->toStartWith('quest:');
});

it('starts with four quests the engine can read, every one', function () {
    expect(EngagementQuest::query()->get()->map(fn (EngagementQuest $quest): bool => rescue(fn (): bool => $quest->parsedTasks() !== null, false, report: false))->unique()->all())->toBe([true])
        ->and(EngagementQuest::query()->count())->toBe(4);
});
