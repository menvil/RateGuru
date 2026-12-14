<?php

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\ManageCollectionsAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Actions\Engagement\SaveEngagementMedalAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Exceptions\Engagement\MedalHistoryNotAskedException;
use App\Jobs\Engagement\AwardMedalFromHistoryJob;
use App\Models\EngagementCollection;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\EngagementStreak;
use App\Models\EngagementXpGroup;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Medals (docs/architecture/engagement.md, "Medals"): given when a member's
 * facts meet a medal's condition — once, tier by tier, or again each week —
 * each award a fact carrying the medal's XP; given from history when a medal
 * is switched on; given and taken back by hand, with a reason.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    $this->member = User::factory()->create();
});

/** A medal of the given type, reading votes cast. */
function voterMedal(array $attributes = [], array $tiers = []): EngagementMedal
{
    $medal = EngagementMedal::query()->create([
        'key' => 'test-voter',
        'name' => 'Test Voter',
        'type' => EngagementMedal::ONCE,
        'status' => EngagementMedal::ACTIVE,
        'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 2, 'period' => ['type' => 'all']]]],
        'xp' => 10,
        ...$attributes,
    ]);

    foreach ($tiers as $position => $threshold) {
        $medal->tiers()->create(['position' => $position + 1, 'threshold' => $threshold]);
    }

    return $medal->fresh();
}

function votes(User $member, int $count, int $from = 1): void
{
    foreach (range($from, $from + $count - 1) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }
}

it('gives a medal once its condition is met, as a fact carrying its XP and collection', function () {
    voterMedal(['collection_id' => EngagementCollection::query()->where('key', 'activity')->value('id')]);

    votes($this->member, 1);
    expect(EngagementMedalAward::query()->exists())->toBeFalse();

    votes($this->member, 2, 2);

    $fact = EngagementFact::query()->where('signal', 'medal.earned')->sole();

    expect(EngagementMedalAward::query()->sole())->source->toBe('rule')->tier->toBe(0)
        ->and($fact->subject)->toBe('medal:test-voter')
        ->and($fact->filters)->toBe(['collection' => 'activity'])
        // 3 votes and the medal's 10.
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(13);
});

it('starts with the brief medals as drafts, in its five collections, each one the engine can give', function () {
    $medals = EngagementMedal::query()->get();

    expect(EngagementCollection::query()->orderBy('position')->pluck('key')->all())->toBe(['welcome', 'loyalty', 'activity', 'expertise', 'special'])
        ->and($medals)->toHaveCount(27)
        ->and($medals->pluck('status')->unique()->all())->toBe([EngagementMedal::DRAFT])
        ->and(EngagementMedal::query()->where('key', 'voter')->sole()->tiers()->pluck('threshold')->all())->toBe([10, 50, 250, 1000, 5000])
        ->and(EngagementMedal::query()->where('key', 'bug-hunter')->sole()->byHand())->toBeTrue();

    $medals->each(fn (EngagementMedal $medal) => $medal->ensureValid());
});

it('never gives a medal given by hand only by a condition, nor from history', function () {
    $medal = voterMedal(['condition' => null]);
    votes($this->member, 3);

    app(ManageMedalsAction::class)->activate(User::factory()->admin()->create(), $medal);

    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(app(ManageMedalsAction::class)->give(User::factory()->admin()->create(), $this->member, $medal, 0, 'Found a bug.'))->toBeTrue();
});

it('gives tiers one by one, each at its own threshold', function () {
    voterMedal(['type' => EngagementMedal::TIERS], [2, 4, 8]);

    votes($this->member, 5);

    expect(EngagementMedalAward::query()->orderBy('tier')->pluck('tier')->all())->toBe([1, 2]);
});

it('gives a repeated medal again in each week of the member own', function () {
    voterMedal(['type' => EngagementMedal::REPEAT, 'repeat' => 'week', 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'week']]]]]);

    votes($this->member, 1);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(99), '2026-12-15 10:00:00');

    expect(EngagementMedalAward::query()->orderBy('period')->pluck('period')->all())->toBe(['2026-w50', '2026-w51']);
});

it('gives nothing outside a medal window, for a draft, or to a Persona', function () {
    voterMedal(['available_to' => '2026-12-01 00:00:00']);
    $draft = voterMedal(['key' => 'draft-voter', 'status' => EngagementMedal::DRAFT]);
    $persona = User::factory()->persona()->create();

    votes($this->member, 3);

    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(app(AwardMedalsAction::class)->handle($persona, CarbonImmutable::now()))->toBe(0)
        ->and($draft->status)->toBe('draft');
});

it('gives a medal switched on to the members whose history earns it, quietly', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal(['status' => EngagementMedal::DRAFT]);
    votes($this->member, 3);

    app(ManageMedalsAction::class)->activate($admin, $medal);

    expect(EngagementMedalAward::query()->sole())->source->toBe('history')->notified_at->toBeNull();
});

it('gives a medal by hand with why, and takes one back with why, its XP going with it', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal(['condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1000, 'period' => ['type' => 'all']]]]]);
    $manage = app(ManageMedalsAction::class);

    expect($manage->give($admin, $this->member, $medal, 0, 'For the photo contest.'))->toBeTrue()
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(10);

    $award = EngagementMedalAward::query()->sole();

    expect($award)->source->toBe('manual')->awarded_by_user_id->toBe($admin->id)->reason->toBe('For the photo contest.');

    $manage->revoke($admin, $award, 'Given by mistake.');

    expect($award->fresh())->revoked_at->not->toBeNull()->revoke_reason->toBe('Given by mistake.')->revoked_by_user_id->toBe($admin->id)
        ->and(EngagementFact::query()->where('signal', 'medal.earned')->exists())->toBeFalse()
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(0);

    // Taken back by hand, never given again by its condition.
    expect(app(AwardMedalsAction::class)->handle($this->member, CarbonImmutable::now()))->toBe(0);
});

it('refuses a reason too short, and anyone but an active administrator', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal();
    $manage = app(ManageMedalsAction::class);

    expect(fn () => $manage->give($admin, $this->member, $medal, 0, 'no'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manage->give($admin, User::factory()->moderator()->create(), $medal, 0, 'For the contest.'))->toThrow(CannotManageEngagementException::class)
        ->and(EngagementMedalAward::query()->exists())->toBeFalse();

    $manage->give($admin, $this->member, $medal, 0, 'For the contest.');
    $award = EngagementMedalAward::query()->sole();

    expect(fn () => $manage->revoke($admin, $award, 'no'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manage->revoke(User::factory()->moderator()->create(), $award, 'Not yours to take.'))->toThrow(CannotManageEngagementException::class);
});

it('gives a repeated medal by hand in the member own week', function () {
    // Sunday 22:00 in UTC is Monday 01:00 in Moscow: the member's week 51.
    $this->travelTo(CarbonImmutable::parse('2026-12-13 22:00:00'));
    $this->member->forceFill(['timezone' => 'Europe/Moscow'])->save();
    $medal = voterMedal(['type' => EngagementMedal::REPEAT, 'repeat' => 'week']);

    app(ManageMedalsAction::class)->give(User::factory()->admin()->create(), $this->member, $medal, 0, 'Weekly pick.');

    expect(EngagementMedalAward::query()->sole()->period)->toBe('2026-w51');
});

it('refuses a medal the engine cannot give, and still gives the others when one cannot be read', function (array $attributes) {
    expect(fn () => voterMedal(['key' => 'broken', ...$attributes]))->toThrow(InvalidArgumentException::class);
})->with([
    'a key a fact cannot name' => [['key' => 'First.Vote']],
    'a repeated medal with no period' => [['type' => EngagementMedal::REPEAT]],
    'a period for a medal given once' => [['repeat' => 'week']],
    'tiers of any one row' => [['type' => EngagementMedal::TIERS, 'condition' => ['match' => 'any', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 2]]]]],
    'tiers given by hand' => [['type' => EngagementMedal::TIERS, 'condition' => null]],
    'tiers of whether there is one' => [['type' => EngagementMedal::TIERS, 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1]]]]],
    'tiers of at most a threshold' => [['type' => EngagementMedal::TIERS, 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'lte', 'value' => 2]]]]],
    'a condition it cannot read' => [['condition' => ['rows' => [['signal' => 'vote.cast', 'count' => 'sum', 'op' => 'gte', 'value' => 2]]]]],
]);

it('writes a medal’s fact with its award, the award going back where the fact cannot be written', function () {
    $medal = voterMedal();
    votes($this->member, 2);
    EngagementMedalAward::query()->delete();
    EngagementFact::query()->where('signal', 'medal.earned')->delete();
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'insert') && str_contains($query->sql, 'engagement_facts') && in_array('medal.earned', $query->bindings, true)) {
            throw new RuntimeException('The journal is away.');
        }
    });

    expect(fn () => app(AwardMedalsAction::class)->give($this->member, $medal, 0, '', CarbonImmutable::now(), EngagementMedalAward::BY_RULE))->toThrow(RuntimeException::class)
        ->and(EngagementMedalAward::query()->exists())->toBeFalse();
});

it('gives a medal earned by its condition only as it was judged, and never to an account deleted meanwhile', function () {
    $judged = voterMedal();
    // Changed after the member was judged against it: judged again on the next look.
    EngagementMedal::query()->whereKey($judged->id)->update(['condition' => json_encode(['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 50, 'period' => ['type' => 'all']]]])]);
    $give = fn (User $member, string $source): bool => app(AwardMedalsAction::class)->give($member, $judged, 0, '', CarbonImmutable::now(), $source);
    // Deleted after it was read: the copy in hand still looks a member's.
    $gone = User::factory()->create();
    User::query()->whereKey($gone->id)->update(['anonymized_at' => now()]);

    expect($give($this->member, EngagementMedalAward::BY_RULE))->toBeFalse()
        ->and($give($this->member, EngagementMedalAward::FROM_HISTORY))->toBeFalse()
        // By hand, it is given as the administrator chose.
        ->and($give($this->member, EngagementMedalAward::BY_HAND))->toBeTrue()
        ->and($give($gone, EngagementMedalAward::BY_HAND))->toBeFalse();
});

it('gives a medal by hand as it is now, its tier refused where it no longer has tiers', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal(['type' => EngagementMedal::TIERS, 'xp' => 0], [2, 5]);
    // Made a medal given once meanwhile, its tiers gone.
    $medal->tiers()->delete();
    EngagementMedal::query()->whereKey($medal->id)->update(['type' => EngagementMedal::ONCE]);

    expect(fn () => app(ManageMedalsAction::class)->give($admin, $this->member, $medal, 1, 'For the record.'))->toThrow(InvalidArgumentException::class)
        ->and(EngagementMedalAward::query()->exists())->toBeFalse();
});

it('gives a medal a member with no facts meets to every member, from history', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal(['status' => EngagementMedal::DRAFT, 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'lte', 'value' => 1, 'period' => ['type' => 'all']]]]]);
    $voter = User::factory()->create();
    votes($voter, 3);
    User::factory()->persona()->create();

    app(ManageMedalsAction::class)->activate($admin, $medal);

    expect(EngagementMedalAward::query()->pluck('user_id')->all())->toBe([$this->member->id]);
});

it('stops a history run asked for before at its next batch, the one asked for since giving the medal', function () {
    $medal = voterMedal();
    votes($this->member, 2);
    EngagementMedalAward::query()->delete();
    EngagementFact::query()->where('signal', 'medal.earned')->delete();
    Bus::fake();

    AwardMedalFromHistoryJob::start($medal->id);
    AwardMedalFromHistoryJob::start($medal->id);
    [$earlier, $later] = Bus::dispatched(AwardMedalFromHistoryJob::class)->values()->all();

    $earlier->handle(app(AwardMedalsAction::class));

    expect(EngagementMedalAward::query()->exists())->toBeFalse();

    $later->handle(app(AwardMedalsAction::class));

    expect(EngagementMedalAward::query()->sole()->source)->toBe(EngagementMedalAward::FROM_HISTORY);
});

it('sends no history run the cache kept only in part, never taking one as under way that is not, and says so to whoever asked', function (string $write, bool $earlierGoesOn) {
    $medal = voterMedal();
    Bus::fake();
    $store = cacheLosingWrites(null);

    // A run asked for before, still under way; then one asked for again that the cache keeps only in part.
    AwardMedalFromHistoryJob::start($medal->id);
    $earlier = Bus::dispatched(AwardMedalFromHistoryJob::class)->sole();
    $store->loses = $write;

    expect(fn () => AwardMedalFromHistoryJob::start($medal->id))->toThrow(MedalHistoryNotAskedException::class);

    // Nothing sent, and no run taken as under way: the medal's rule tells a member at once meanwhile.
    Bus::assertDispatchedTimes(AwardMedalFromHistoryJob::class, 1);
    expect(AwardMedalFromHistoryJob::running($medal->id))->toBeFalse();

    // The run before goes on where the new one was not kept as asked for, and stops where it was.
    $store->loses = null;
    votes($this->member, 2);
    $earlier->handle(app(AwardMedalsAction::class));

    expect(EngagementMedalAward::query()->exists())->toBe($earlierGoesOn);
})->with([
    'the run last asked for' => ['forever', true],
    'the run under way' => ['put', false],
]);

it('never lets a history run that was replaced go on, even once the run that replaced it is over', function () {
    $medal = voterMedal();
    EngagementMedalAward::query()->delete();
    Bus::fake();

    AwardMedalFromHistoryJob::start($medal->id);
    AwardMedalFromHistoryJob::start($medal->id);
    [$earlier, $later] = Bus::dispatched(AwardMedalFromHistoryJob::class)->values()->all();

    // The run asked for since is over before the earlier one's batch comes; a member earns the medal after it.
    $later->handle(app(AwardMedalsAction::class));
    votes($this->member, 2);

    expect(AwardMedalFromHistoryJob::running($medal->id))->toBeFalse();

    $earlier->handle(app(AwardMedalsAction::class));

    // Not taken up again: the member is not given it from history, and the medal's rule is not kept quiet by it.
    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(AwardMedalFromHistoryJob::running($medal->id))->toBeFalse();
});

it('gives a medal earned by its condition only on the days the member was judged by, their time zone changed meanwhile', function () {
    // Sunday night in UTC: Monday, the next week, in Tokyo.
    $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00'));
    $medal = voterMedal(['type' => EngagementMedal::REPEAT, 'repeat' => 'week']);
    $judged = AwardMedalsAction::period($medal, EngagementDay::forUser($this->member, CarbonImmutable::now()));
    User::query()->whereKey($this->member->id)->update(['timezone' => 'Asia/Tokyo']);
    $give = fn (User $member, string $period): bool => app(AwardMedalsAction::class)->give($member, $medal, 0, $period, CarbonImmutable::now(), EngagementMedalAward::BY_RULE);

    // Judged in UTC's week; given only as read again in Tokyo's.
    expect($judged)->toBe('2026-w50')
        ->and($give($this->member, $judged))->toBeFalse()
        ->and($give($this->member->fresh(), '2026-w51'))->toBeTrue();
});

it('reads the signals of the medals it can, past one it cannot', function () {
    voterMedal(['key' => 'kept-voter', 'condition' => ['match' => 'all', 'rows' => [['signal' => 'comment.kept', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]]]);
    $broken = voterMedal(['key' => 'broken']);
    EngagementMedal::query()->whereKey($broken->id)->update(['condition' => json_encode(['rows' => [['signal' => 'vote.cast', 'count' => 'sum', 'op' => 'gte', 'value' => 2]]])]);
    Cache::forget(EngagementMedal::SIGNALS_KEY);

    expect(EngagementMedal::signals())->toBe(['comment.kept']);
});

it('looks at the member other medals past one that cannot be read', function () {
    voterMedal(['key' => 'first-voter', 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1]]]]);
    $broken = voterMedal(['key' => 'broken']);
    // Written past the model's own check, as an older or hand-edited row would be.
    EngagementMedal::query()->whereKey($broken->id)->update(['condition' => json_encode(['rows' => [['signal' => 'vote.cast', 'count' => 'sum', 'op' => 'gte', 'value' => 2]]])]);

    votes($this->member, 1);

    expect(EngagementMedalAward::query()->sole()->medal_id)->not->toBe($broken->id);
});

it('keeps medal XP whole and the day of actions untouched, whatever their cap', function () {
    EngagementXpGroup::query()->where('key', EngagementXpGroup::ACTIONS)->update(['daily_cap' => 2]);
    voterMedal(['xp' => 500]);

    votes($this->member, 3);

    // 2 for the votes, the day's actions capped there, and the medal's 500 whole.
    expect(EngagementProfile::query()->find($this->member->id)->xp)->toBe(502);
});

it('forgets the medals of an account taken back by the owner of its address', function () {
    voterMedal();
    votes($this->member, 2);

    app(ForgetAccountEngagementAction::class)->handle($this->member->id);

    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(EngagementStreak::query()->find($this->member->id))->toBeNull()
        ->and(EngagementProfile::query()->find($this->member->id))->toBeNull();
});

it('refuses an administrator demoted meanwhile at the collection and medal actions themselves, changing nothing', function () {
    $stale = User::factory()->admin()->create();
    // Demoted after the screen read them: the copy in hand still says administrator.
    User::query()->whereKey($stale->id)->update(['role' => 'moderator']);
    $special = EngagementCollection::query()->where('key', 'special')->sole();
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();
    $data = ['name' => 'Renamed', 'key' => 'game-on', 'description' => null, 'collection' => 'welcome', 'type' => 'once', 'repeat' => null, 'xp' => 15, 'hidden' => false, 'from' => null, 'to' => null, 'status' => 'draft', 'condition' => $medal->condition, 'tiers' => []];
    // Refused because they may not, not for another reason a change can be refused.
    $notAllowed = function (callable $call): bool {
        try {
            $call();
        } catch (CannotManageEngagementException $exception) {
            return $exception->isNotAllowed();
        }

        return false;
    };
    $collections = app(ManageCollectionsAction::class);
    $order = EngagementCollection::query()->orderBy('position')->pluck('key')->all();

    expect($notAllowed(fn () => $collections->create($stale, 'Seasonal')))->toBeTrue()
        ->and($notAllowed(fn () => $collections->rename($stale, $special, 'Specials')))->toBeTrue()
        ->and($notAllowed(fn () => $collections->move($stale, $special, -1)))->toBeTrue()
        ->and($notAllowed(fn () => $collections->delete($stale, $special)))->toBeTrue()
        ->and($notAllowed(fn () => app(SaveEngagementMedalAction::class)->handle($stale, $medal, $data)))->toBeTrue()
        ->and(EngagementCollection::query()->orderBy('position')->pluck('key')->all())->toBe($order)
        ->and(EngagementCollection::query()->where('key', 'seasonal')->exists())->toBeFalse()
        ->and($special->fresh()->name)->toBe('Special')
        ->and($medal->fresh()->name)->toBe('Game On');
});
