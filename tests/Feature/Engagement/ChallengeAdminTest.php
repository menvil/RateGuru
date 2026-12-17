<?php

use App\Actions\Engagement\JoinChallengeAction;
use App\Actions\Engagement\OfferChallengesAction;
use App\Actions\Engagement\SaveEngagementChallengeAction;
use App\Filament\Pages\EngagementChallengePage;
use App\Filament\Pages\EngagementChallengesPage;
use App\Jobs\Engagement\MeasureChallengeEffectJob;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Queries\Engagement\ChallengeReportQuery;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Engagement → Challenges (docs/admin/engagement.md, "Challenges"): a draft made
 * and saved, what it asks before it goes live, what stays once members were
 * shown it, its copy, its report and its texts in Translation Center.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->actingAs(User::factory()->admin()->create());
});

/** The editor of a challenge, its draft changed and saved from the top bar. */
function savedChallenge(EngagementChallenge $challenge, array $changes): mixed
{
    $page = Livewire::test(EngagementChallengePage::class, ['challenge' => $challenge->key]);

    foreach ($changes as $field => $value) {
        $page->set("data.{$field}", $value);
    }

    return $page->dispatch('save-engagement-challenge');
}

function draftChallenge(): EngagementChallenge
{
    Livewire::test(EngagementChallengesPage::class)->dispatch('create-challenge');

    return EngagementChallenge::query()->latest('id')->firstOrFail();
}

/** A live challenge with a prize and a control group, one member shown it and joined. */
function reportedChallenge(): EngagementChallenge
{
    $challenge = EngagementChallenge::query()->create([
        'key' => 'seats', 'name' => 'Seats', 'status' => 'live', 'opens_at' => '2026-12-01 00:00:00', 'days' => 2, 'control' => 10,
        'audience' => ['who' => 'everyone', 'countries' => []], 'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 10]], 'prize' => 'A code', 'prizes' => 10,
    ]);
    $member = User::factory()->create();

    while ($challenge->keepsOut($member->id)) {
        $member = User::factory()->create();
    }

    app(OfferChallengesAction::class)->handle($member, CarbonImmutable::now());
    app(JoinChallengeAction::class)->handle($member, $challenge, true, CarbonImmutable::now());

    return $challenge;
}

it('makes a draft from Create challenge and lists it, then saves its texts, dates, audience, tasks and prize', function () {
    $challenge = draftChallenge();

    expect($challenge)->status->toBe('draft')->name->toBe('New challenge')
        ->and($challenge->tasks['rows'][0]['period'])->toBe(['type' => 'joined']);

    Livewire::test(EngagementChallengesPage::class)->assertSee('New challenge')->assertSee('Draft');

    savedChallenge($challenge, [
        'name' => 'US Welcome', 'description' => 'Five votes in your first week.', 'opens_on' => '2026-12-12', 'closes_on' => '2027-01-12',
        'days' => 5, 'who' => 'new', 'countries' => 'us, CA', 'has_prize' => true, 'prize' => 'A $5 gift card', 'prizes' => 40, 'overbooking' => 50, 'control' => 10,
        'rules' => 'Open to members 18 and over who signed up in the US or Canada. One prize a person.',
    ])->assertHasNoErrors();

    expect($challenge->fresh())->name->toBe('US Welcome')->days->toBe(5)->prizes->toBe(40)->overbooking->toBe(50)->control->toBe(10)
        ->audience->toBe(['who' => 'new', 'away_days' => 30, 'countries' => ['US', 'CA']])
        ->opens_at->toDateTimeString()->toBe('2026-12-12 00:00:00')
        ->and($challenge->fresh()->seats())->toBe(60);
});

it('refuses a country that is none, and a challenge going live without rules to accept, a prize without saying what it is, or nothing to win', function () {
    $challenge = draftChallenge();

    savedChallenge($challenge, ['countries' => 'XX'])->assertHasErrors('data');
    savedChallenge($challenge, ['status' => 'live', 'has_prize' => true, 'prize' => '', 'rules' => ''])->assertHasErrors('data');
    savedChallenge($challenge, ['status' => 'live', 'has_prize' => true, 'prize' => 'A $5 gift card', 'rules' => ''])->assertHasErrors('data');
    // Without a prize too: members accept its rules, and say they are 18 or older, as they join.
    savedChallenge($challenge, ['status' => 'live', 'rules' => ''])->assertHasErrors('data');
    // Neither a reward nor a prize: its notice would say a reward is theirs.
    savedChallenge($challenge, ['status' => 'live', 'rules' => 'One a person.', 'rewards' => []])->assertHasErrors('data');

    expect($challenge->fresh()->status)->toBe('draft');

    savedChallenge($challenge, ['status' => 'live', 'has_prize' => true, 'prize' => 'A $5 gift card', 'rules' => 'One prize a person.'])->assertHasNoErrors();

    expect($challenge->fresh()->status)->toBe('live');
});

it('keeps what members were shown it on, its rules once one joined, grows its prizes only, and never goes back to a draft', function () {
    $challenge = draftChallenge();
    savedChallenge($challenge, ['status' => 'live', 'opens_on' => '2026-12-01', 'has_prize' => true, 'prize' => 'A $5 gift card', 'prizes' => 10, 'rules' => 'One prize a person.']);
    $member = User::factory()->create();
    app(OfferChallengesAction::class)->handle($member, CarbonImmutable::now());

    savedChallenge($challenge, ['days' => 9])->assertHasErrors('data');
    savedChallenge($challenge, ['prize' => 'A $10 gift card'])->assertHasErrors('data');
    savedChallenge($challenge, ['status' => 'draft'])->assertHasErrors('data');
    savedChallenge($challenge, ['name' => 'Renamed', 'prizes' => 20, 'overbooking' => 30, 'status' => 'paused'])->assertHasNoErrors();

    expect($challenge->fresh())->name->toBe('Renamed')->prizes->toBe(20)->overbooking->toBe(30)->status->toBe('paused');

    savedChallenge($challenge, ['status' => 'live', 'rules' => 'New rules.'])->assertHasNoErrors();
    app(JoinChallengeAction::class)->handle($member, $challenge->fresh(), true, CarbonImmutable::now());

    savedChallenge($challenge, ['rules' => 'Other rules.'])->assertHasErrors('data');
    savedChallenge($challenge, ['status' => 'finished'])->assertHasNoErrors();
    savedChallenge($challenge, ['status' => 'live'])->assertHasErrors('data');
});

it('duplicates a challenge into a draft to run it again', function () {
    $challenge = draftChallenge();
    savedChallenge($challenge, ['name' => 'Winter', 'rules' => 'One a person.', 'status' => 'live'])->assertHasNoErrors();

    Livewire::test(EngagementChallengePage::class, ['challenge' => $challenge->key])->call('duplicate')
        ->assertRedirect(EngagementChallengePage::getUrl(['challenge' => 'winter-copy']));

    expect(EngagementChallenge::query()->where('key', 'winter-copy')->sole())->status->toBe('draft')->tasks->toBe($challenge->fresh()->tasks);
});

it('asks a challenge for no task a member who may join can no longer do', function () {
    $challenge = draftChallenge();

    // Joining asks for a confirmed address, and an address is confirmed once: never in a member's days.
    $refused = savedChallenge($challenge, ['tasks' => ['match' => 'all', 'rows' => [taskRow('account.email_confirmed', 1, ['type' => 'joined'], 'first')]]]);

    expect($refused->errors()->first('data'))->toContain('cannot be one');

    $offered = fn (bool $inChallenge): array => collect(EngagementConditionEditor::taskSignals($inChallenge))->flatten(1)->pluck('value')->all();

    expect($offered(true))->not->toContain('account.email_confirmed')->toContain('vote.cast')
        ->and($offered(false))->toContain('account.email_confirmed');
});

it('refuses a prize switched on with none to give, rather than switching it off unasked', function () {
    $challenge = draftChallenge();
    savedChallenge($challenge, ['has_prize' => true, 'prize' => 'A $5 gift card', 'prizes' => 5])->assertHasNoErrors();

    savedChallenge($challenge, ['has_prize' => true, 'prize' => 'A $5 gift card', 'prizes' => 0])->assertHasErrors('data');

    expect($challenge->fresh())->prizes->toBe(5)->prize->toBe('A $5 gift card');
});

it('gives prizes added to a live challenge to those who did it after the prizes ran out, earliest first', function () {
    $challenge = EngagementChallenge::query()->create([
        'key' => 'grows', 'name' => 'Grows', 'status' => 'live', 'opens_at' => '2026-12-01 00:00:00', 'days' => 2, 'rules' => 'One a person.',
        'audience' => ['who' => 'everyone', 'countries' => []], 'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 10]], 'prize' => 'A code', 'prizes' => 1,
    ]);
    $entered = fn (string $prize, string $done): EngagementChallengeEntry => EngagementChallengeEntry::query()->create([
        'challenge_id' => $challenge->id, 'user_id' => User::factory()->create()->id, 'group' => 'shown', 'seen_at' => now(), 'joined_at' => now(),
        'consented_at' => now(), 'due_at' => now()->addDay(), 'completed_at' => $done, 'prize' => $prize,
    ]);
    $entered('review', '2026-12-10 09:00:00');
    $second = $entered('missed', '2026-12-10 10:00:00');
    $third = $entered('missed', '2026-12-10 11:00:00');

    savedChallenge($challenge, ['prizes' => 2])->assertHasNoErrors();

    expect($second->fresh()->prize)->toBe('review')
        ->and($third->fresh()->prize)->toBe('missed');
});

it('refuses a member, and an administrator demoted meanwhile, at the challenge actions themselves, changing nothing', function () {
    $member = User::factory()->create();
    $stale = User::factory()->admin()->create();
    // Demoted after the screen read them: the copy in hand still says administrator.
    User::query()->whereKey($stale->id)->update(['role' => 'moderator']);
    $challenge = draftChallenge();
    $challenges = app(SaveEngagementChallengeAction::class);
    $count = EngagementChallenge::query()->count();
    $values = ['name' => 'Renamed', 'description' => '', 'rules' => '', 'status' => 'draft', 'opens_at' => null, 'closes_at' => null, 'days' => 7,
        'audience' => ['who' => 'everyone', 'away_days' => 30, 'countries' => []], 'tasks' => $challenge->tasks, 'rewards' => $challenge->rewards,
        'prize' => null, 'prizes' => 0, 'overbooking' => 0, 'control' => 0];

    foreach ([$member, $stale] as $actor) {
        expect(refusedEngagementChangeAsNotAllowed(fn () => $challenges->create($actor)))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $challenges->handle($actor, $challenge, $values)))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $challenges->duplicate($actor, $challenge)))->toBeTrue();
    }

    expect(EngagementChallenge::query()->count())->toBe($count)
        ->and($challenge->fresh()->name)->toBe($challenge->name);
    $this->actingAs($member)->get(EngagementChallengePage::getUrl(['challenge' => $challenge->key]))->assertForbidden();
});

it('suggests the overbooking that leaves room for those who run out of time, counted whole', function () {
    $challenge = EngagementChallenge::query()->create([
        'key' => 'whole', 'name' => 'Whole', 'status' => 'live', 'opens_at' => '2026-12-01 00:00:00', 'days' => 2,
        'audience' => ['who' => 'everyone', 'countries' => []], 'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 10]], 'prize' => 'A code', 'prizes' => 10,
    ]);

    // Five did it, one ran out of time: room for one in five more — 20 %, not a float's 19.99… floored to 19.
    foreach ([...array_fill(0, 5, 'completed_at'), 'expired_at'] as $ended) {
        EngagementChallengeEntry::query()->create([
            'challenge_id' => $challenge->id, 'user_id' => User::factory()->create()->id, 'group' => 'shown', 'seen_at' => now(), 'joined_at' => now(),
            'consented_at' => now(), 'due_at' => now()->subHour(), $ended => now(),
        ]);
    }

    expect(app(ChallengeReportQuery::class)->figures($challenge)['overbooking'])->toBe(20);
});

it('reports who was shown it, kept out, joined and did it, the share who did it, the overbooking it leaves room for, and its effect', function () {
    $challenge = EngagementChallenge::query()->create([
        'key' => 'report', 'name' => 'Report', 'status' => 'live', 'opens_at' => '2026-12-01 00:00:00', 'days' => 2, 'control' => 50,
        'audience' => ['who' => 'everyone', 'countries' => []], 'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 10]], 'prize' => 'A code', 'prizes' => 10,
    ]);
    // Members enough that, kept out by their id, some are and two are not, whatever ids the database gives.
    $members = collect();

    while ($members->reject(fn (User $member): bool => $challenge->keepsOut($member->id))->count() < 2 || ! $members->contains(fn (User $member): bool => $challenge->keepsOut($member->id))) {
        $members->push(User::factory()->create());
    }

    foreach ($members as $member) {
        app(OfferChallengesAction::class)->handle($member, CarbonImmutable::now());
    }

    $shown = $members->filter(fn (User $member): bool => ! $challenge->keepsOut($member->id))->values();
    $kept = $members->filter(fn (User $member): bool => $challenge->keepsOut($member->id))->values();
    // Two join; one votes and does it, the other runs out of time. One kept out votes anyway.
    app(JoinChallengeAction::class)->handle($shown[0], $challenge, true, CarbonImmutable::now());
    app(JoinChallengeAction::class)->handle($shown[1], $challenge, true, CarbonImmutable::now());
    voteFor($shown[0], 1, '2026-12-10 13:00:00');
    voteFor($kept[0], 2, '2026-12-10 13:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00'));
    EngagementChallengeEntry::query()->inPlay()->update(['expired_at' => now()]);

    $figures = app(ChallengeReportQuery::class)->figures($challenge);
    $effect = app(ChallengeReportQuery::class)->measureEffect($challenge, CarbonImmutable::now());

    expect($figures)->toMatchArray([
        'shown' => $shown->count(), 'control' => $kept->count(), 'joined' => 2, 'doing' => 0, 'completed' => 1, 'expired' => 1,
        'review' => 1, 'seats' => 10, 'finishing' => 0.5, 'overbooking' => 100,
    ])
        ->and($effect['shown'])->toBe(1.0 / $shown->count())
        ->and($effect['control'])->toBe(1.0 / $kept->count());

    // Its effect measured as the page opens, by a queue that runs at once here.
    Livewire::test(EngagementChallengePage::class, ['challenge' => 'report'])->assertSee('Of those whose time is up, did it')->assertSee('50 %')
        ->assertSee('Measured 13 Dec, 12:00 UTC');
});

it('measures a challenge’s effect in the background, never as its editor is drawn, and says it is being measured', function () {
    $challenge = reportedChallenge();
    Bus::fake([MeasureChallengeEffectJob::class]);

    Livewire::test(EngagementChallengePage::class, ['challenge' => $challenge->key])
        ->assertSet('effect', null)
        ->assertSee('Its effect against those kept out is being measured. Reload in a minute to see it.');

    Bus::assertDispatchedTimes(MeasureChallengeEffectJob::class, 1);

    // Measured, it stands a while: opened again, the editor shows it and asks for no other.
    (new MeasureChallengeEffectJob($challenge->id))->handle(app(ChallengeReportQuery::class));

    Livewire::test(EngagementChallengePage::class, ['challenge' => $challenge->key])->assertSee('Measured 10 Dec, 12:00 UTC');

    Bus::assertDispatchedTimes(MeasureChallengeEffectJob::class, 1);
});

it('reads a challenge’s report once as its editor opens, never again for a step of a field', function () {
    $challenge = reportedChallenge();
    $page = Livewire::test(EngagementChallengePage::class, ['challenge' => $challenge->key])->assertSet('figures.joined', 1);
    // Its figures are counts of its entries; whether members were entered and joined is asked each request, as it
    // decides what may change.
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        $counts += str_contains($query->sql, 'engagement_challenge_entries') && str_contains(strtolower($query->sql), 'count(') ? 1 : 0;
    });

    $page->set('data.overbooking', 30)->set('data.prizes', 12);

    expect($counts)->toBe(0);
});

it('lists the seats a challenge’s members hold, not everyone who ever joined', function () {
    $challenge = reportedChallenge();
    // Out of time: their seat free again, though they joined.
    EngagementChallengeEntry::query()->where('challenge_id', $challenge->id)->update(['expired_at' => now()]);

    Livewire::test(EngagementChallengesPage::class)->assertSeeInOrder(['Seats', '1', '0/10 seats']);
});

it('lists a challenge’s texts in Translation Center once it is out of draft and members see Engagement', function () {
    $challenge = draftChallenge();
    savedChallenge($challenge, ['description' => 'About it.', 'has_prize' => true, 'prize' => 'A $5 gift card', 'rules' => 'One prize a person.']);
    $units = fn (): array => array_map(fn ($unit): string => $unit->id, app(ProjectTranslationCatalog::class)->unitsIn(ProjectContentSection::EngagementChallenges));
    allowEngagementOnSite();

    expect($units())->toBe([]);

    savedChallenge($challenge, ['status' => 'live']);

    expect($units())->toBe([
        "engagement_challenges:{$challenge->id}:name", "engagement_challenges:{$challenge->id}:description",
        "engagement_challenges:{$challenge->id}:prize", "engagement_challenges:{$challenge->id}:rules",
    ]);

    allowEngagementOnSite(false);

    expect($units())->toBe([]);
});

it('never lowers the prizes members were shown, and renames or finishes a challenge stored in any shape', function () {
    // Stored outside the editor: no days away, opening mid-morning.
    $challenge = EngagementChallenge::query()->create([
        'key' => 'odd', 'name' => 'Odd', 'status' => 'live', 'opens_at' => '2026-12-01 09:30:00', 'days' => 3,
        'audience' => ['who' => 'everyone', 'countries' => ['us']], 'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 10]], 'prize' => 'A code', 'prizes' => 10, 'rules' => 'One a person.',
    ]);
    app(OfferChallengesAction::class)->handle(User::factory()->create(['signup_country' => 'US']), CarbonImmutable::now());

    savedChallenge($challenge, ['prizes' => 5])->assertHasErrors('data');
    savedChallenge($challenge, ['name' => 'Renamed'])->assertHasNoErrors();
    savedChallenge($challenge, ['status' => 'finished'])->assertHasNoErrors();

    expect($challenge->fresh())->name->toBe('Renamed')->status->toBe('finished')->prizes->toBe(10)
        ->opens_at->toDateTimeString()->toBe('2026-12-01 09:30:00');
});

it('copies a challenge’s translations with it', function () {
    $challenge = draftChallenge();
    $challenge->update(['rules' => 'One a person.', 'rules_translations' => ['de' => 'Einer pro Person.'], 'prize' => 'A code', 'prize_translations' => ['de' => 'Ein Code'], 'prizes' => 5]);

    Livewire::test(EngagementChallengePage::class, ['challenge' => $challenge->key])->call('duplicate');

    expect(EngagementChallenge::query()->where('key', 'new-challenge-copy')->sole())
        ->rules_translations->toBe(['de' => 'Einer pro Person.'])->prize_translations->toBe(['de' => 'Ein Code']);
});
