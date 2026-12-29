<?php

use App\Actions\Analytics\MarkAnalyticsDayAction;
use App\Actions\Analytics\NumberMembersAction;
use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Analytics\RefreshAnalyticsMomentsAction;
use App\Actions\Analytics\RefreshAnalyticsVisitsAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Traffic\LinkAccountBrowserAction;
use App\Actions\Users\PurgeUnconfirmedAccountAction;
use App\Actions\Votes\CountWaitingVotesAction;
use App\Enums\AnalyticsStep;
use App\Enums\UserRole;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\AnalyticsDirtyDay;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Comment;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\TrafficCampaign;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitPost;
use App\Models\User;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\VisitSteps;
use App\Support\Traffic\Capture\BotSignals;
use App\Support\Votes\WaitingVoter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;

/*
 * The moments of each step (analytics_moments): every step a visit recorded
 * and everything a member's account did, each with who, when, on what and in
 * which session; one person across the browsers a member signs in with; a day
 * written again only where something changed; filled from the first visit's
 * day on, and again after a run that wrote none; gone with the visit, with an
 * account never confirmed and past their days, and nobody's once a member
 * deletes the account.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00'));
});

it('keeps the moment of every step a visit recorded, with what it was done on and which kind it was', function () {
    $visit = analyticsVisit('ann', [
        'auth_opened_at' => '2026-11-15 10:05:00', 'auth_trigger' => 'vote', 'register_form_at' => '2026-11-15 10:06:00', 'social_started_at' => '2026-11-15 10:07:00',
        'signup_submitted_at' => '2026-11-15 10:08:00', 'signup_refused_at' => '2026-11-15 10:09:00', 'login_at' => '2026-11-15 10:10:00',
    ]);
    analyticsVisitPost($visit, 7, ['first_at' => '2026-11-15 10:01:00', 'shared_at' => '2026-11-15 10:02:00']);
    analyticsVisitPost($visit, 8, ['views' => 0, 'voted' => true, 'first_at' => '2026-11-15 10:03:00', 'waiting_vote_at' => '2026-11-15 10:03:00', 'waiting_rating_at' => '2026-11-15 10:04:00']);

    writeMoments();

    expect(momentsWritten())->toBe([
        '15 10:00 arrived', '15 10:01 post_opened 7', '15 10:02 post_shared 7', '15 10:03 guest_voted 8', '15 10:04 guest_rated 8', '15 10:05 auth_opened vote',
        '15 10:06 register_form', '15 10:07 social_started', '15 10:08 signup_submitted', '15 10:09 signup_refused', '15 10:10 logged_in',
    ])->and(AnalyticsMoment::query()->distinct()->get(['person_key', 'visit_id', 'session_id', 'day'])->toArray())
        ->toBe([['person_key' => browserKey('ann'), 'visit_id' => $visit->id, 'session_id' => $visit->entry_visit_id ?? $visit->id, 'day' => '2026-11-15']]);
});

it('counts a visit as arrived only once its page ran, and nothing of a crawler’s', function () {
    analyticsVisit('ann', ['opened_at' => null, 'auth_opened_at' => '2026-11-15 10:05:00']);
    analyticsVisit('bot', ['bot_flags' => BotSignals::CRAWLER, 'auth_opened_at' => '2026-11-15 10:05:00']);

    writeMoments();

    expect(momentsWritten())->toBe(['15 10:05 auth_opened']);
});

it('keeps the moment of everything a member’s account did, on the day it did it', function () {
    $ann = memberOf('ann', '2026-11-15 10:10:00', ['confirmed_at' => '2026-11-15 10:20:00', 'activated_at' => '2026-11-16 09:00:00', 'first_post_at' => '2026-11-16 09:30:00', 'returned_at' => '2026-11-16 08:55:00']);
    $post = Post::factory()->published()->create(['user_id' => $ann->id, 'published_at' => '2026-11-16 09:30:00']);
    $other = Post::factory()->published()->create(['published_at' => '2026-11-01 09:30:00']);
    activeOn($ann, '2026-11-16', ['voted', 'commented', 'posted']);
    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => $other->id, 'created_at' => '2026-11-16 09:00:00']);
    RatingVote::factory()->create(['user_id' => $ann->id, 'post_id' => $other->id, 'created_at' => '2026-11-16 09:10:00']);
    // A comment deleted since was still written.
    Comment::factory()->create(['user_id' => $ann->id, 'post_id' => $other->id, 'created_at' => '2026-11-16 09:20:00'])->delete();

    writeMoments();

    expect(momentsWritten(browserKey('ann')))->toBe([
        '15 10:10 signed_up', '15 10:20 confirmed', '16 08:55 returned', '16 09:00 activated', "16 09:00 post_voted {$other->id}", "16 09:10 post_rated {$other->id}",
        "16 09:20 commented {$other->id}", '16 09:30 first_post', "16 09:30 post_published {$post->id}",
    ])->and(AnalyticsMoment::query()->orderBy('happened_at')->pluck('day')->unique()->values()->all())->toBe(['2026-11-15', '2026-11-16']);
});

it('keeps nothing a Persona or a member of staff did', function () {
    foreach ([UserRole::Persona, UserRole::Moderator] as $role) {
        $user = User::factory()->create(['role' => $role]);
        Post::factory()->published()->create(['user_id' => $user->id, 'published_at' => '2026-11-16 09:30:00']);
        PostVote::factory()->create(['user_id' => $user->id, 'created_at' => '2026-11-16 09:00:00']);
        AccountAttribution::factory()->create(['user_id' => $user->id, 'signed_up_at' => '2026-11-16 09:00:00', 'credited_visit_id' => null]);
    }

    writeMoments();

    expect(momentsWritten())->toBe([]);
});

it('makes a member one person: what their browser did before, and every device they sign in on from the visit they do', function () {
    analyticsVisit('phone', ['network_day' => '2026-11-14']);
    analyticsVisit('laptop', ['network_day' => '2026-11-14']);
    $ann = memberOf('phone', '2026-11-15 10:10:00');
    // Signs in on a laptop: the visit is theirs from its start, though the sign-in itself went on a later visit of the session.
    $first = analyticsVisit('laptop', ['arrived_at' => '2026-11-16 08:00:00', 'network_day' => '2026-11-16', 'auth_opened_at' => '2026-11-16 08:01:00']);
    $second = analyticsVisit('laptop', ['arrived_at' => '2026-11-16 08:05:00', 'network_day' => '2026-11-16', 'last_seen_at' => '2026-11-16 08:10:00', 'login_at' => '2026-11-16 08:06:00']);
    analyticsSession($first, $second);
    app(LinkAccountBrowserAction::class)->handle($ann->id, hash('sha256', 'laptop'), CarbonImmutable::parse('2026-11-16 08:06:00'));

    writeMoments();

    expect(momentsWritten(browserKey('phone')))->toBe([
        '14 10:00 arrived', '15 10:10 signed_up', '15 10:10 confirmed', '16 08:00 arrived', '16 08:01 auth_opened', '16 08:05 arrived', '16 08:06 logged_in',
    ])->and(momentsWritten(browserKey('laptop')))->toBe(['14 10:00 arrived'])
        ->and(AccountAttribution::query()->sole()->person_key)->toBe(browserKey('phone'));
});

it('keeps two accounts of one browser apart, and gives a member no browser is known of a number of their own', function () {
    $ann = memberOf('shared', '2026-11-15 10:10:00');
    $bob = memberOf('shared', '2026-11-16 10:10:00');
    analyticsVisit('shared', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:05:00', 'last_seen_at' => '2026-11-16 10:12:00']);
    $cid = User::factory()->create();
    activeOn($cid, '2026-11-16', ['voted']);
    PostVote::factory()->create(['user_id' => $cid->id, 'post_id' => $post = Post::factory()->published()->create(['published_at' => '2026-11-01'])->id, 'created_at' => '2026-11-16 09:00:00']);

    // The later account's day first: whose the browser is doesn't hang on which is asked for first.
    writeMoments('2026-11-16', '2026-11-15');

    expect(momentsWritten(browserKey('shared')))->toBe(['15 10:10 signed_up', '15 10:10 confirmed'])
        ->and(momentsWritten(NumberMembersAction::ofAccount($bob->id)))->toBe(['16 10:05 arrived', '16 10:10 signed_up', '16 10:10 confirmed'])
        ->and(momentsWritten(NumberMembersAction::ofAccount($cid->id)))->toBe(["16 09:00 post_voted {$post}"])
        ->and(app(NumberMembersAction::class)->handle([$ann->id, $bob->id, $cid->id]))->toBe([$ann->id => browserKey('shared'), $bob->id => NumberMembersAction::ofAccount($bob->id), $cid->id => NumberMembersAction::ofAccount($cid->id)]);
});

it('knows no session of what a paid click keeps of a later visit, and counts it on its own day', function () {
    // While a click holds the browser no other visit of it is recorded: what it does days later goes on the click.
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['network_day' => '2026-11-14', 'holds_until' => '2026-11-21 10:00:00', 'last_seen_at' => '2026-11-16 09:05:00', 'auth_opened_at' => '2026-11-14 10:50:00']);

    foreach ([7 => '2026-11-14 10:25:00', 8 => '2026-11-16 09:05:00', 9 => '2026-11-16 09:06:00'] as $post => $at) {
        analyticsVisitPost($click, $post, ['first_at' => $at]);
    }

    writeMoments();

    // Fifty minutes after the visit began, but no more than half an hour after the step before.
    expect(momentOf(AnalyticsStep::AuthOpened))->session_id->toBe($click->entry_visit_id ?? $click->id)->day->toBe('2026-11-14')
        ->and(momentOf(AnalyticsStep::PostOpened, 7)->session_id)->toBe($click->entry_visit_id ?? $click->id)
        ->and(momentOf(AnalyticsStep::PostOpened, 8))->session_id->toBeNull()->day->toBe('2026-11-16')->visit_id->toBe($click->id)
        ->and(momentOf(AnalyticsStep::PostOpened, 9)->session_id)->toBeNull();
});

it('counts what an unpaid visit recorded in its own session on the visit’s network day, past midnight too', function () {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-15', 'arrived_at' => '2026-11-15 23:10:00', 'last_seen_at' => '2026-11-16 00:20:00']);
    analyticsVisitPost($visit, 7, ['first_at' => '2026-11-16 00:20:00']);
    // A visit of an earlier hour, and the sign-in put on it in the evening.
    $morning = analyticsVisit('bob', ['network_day' => '2026-11-15', 'arrived_at' => '2026-11-15 08:00:00', 'login_at' => '2026-11-15 20:00:00']);

    writeMoments();

    expect(momentOf(AnalyticsStep::PostOpened, 7))->day->toBe('2026-11-15')->session_id->toBe($visit->entry_visit_id ?? $visit->id)
        ->and(momentOf(AnalyticsStep::LoggedIn))->visit_id->toBe($morning->id)->session_id->toBeNull();
});

it('puts what a member did on the visit they did it on, their account’s own steps on the visit it is credited to', function () {
    $credited = analyticsVisit('phone', ['network_day' => '2026-11-14']);
    $ann = memberOf('phone', '2026-11-15 10:10:00', ['credited_visit_id' => $credited->id]);
    // Seen for over an hour, on pages that record no step.
    $morning = analyticsVisit('phone', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 08:00:00', 'last_seen_at' => '2026-11-16 09:20:00']);
    $evening = analyticsVisit('phone', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 20:00:00']);
    $early = votedAt($ann, '2026-11-16 09:30:00');
    // Each vote no more than half an hour after the one before, the session goes on.
    $first = votedAt($ann, '2026-11-16 20:25:00');
    $second = votedAt($ann, '2026-11-16 20:50:00');
    $unseen = votedAt($ann, '2026-11-16 22:00:00');

    writeMoments();

    expect(momentOf(AnalyticsStep::SignedUp))->visit_id->toBe($credited->id)->session_id->toBeNull()
        ->and(momentOf(AnalyticsStep::PostVoted, $early))->visit_id->toBe($morning->id)->session_id->toBe($morning->entry_visit_id ?? $morning->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $first)->visit_id)->toBe($evening->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $second)->visit_id)->toBe($evening->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $unseen))->visit_id->toBeNull()->session_id->toBeNull();
});

it('goes on with a member’s session over midnight, and counts what they did days into a paid click with the click', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['network_day' => '2026-11-14', 'arrived_at' => '2026-11-14 23:40:00', 'holds_until' => '2026-11-21 23:40:00']);
    $before = votedAt($ann, '2026-11-14 23:50:00');
    $after = votedAt($ann, '2026-11-15 00:10:00');
    $back = votedAt($ann, '2026-11-16 12:00:00');
    $soon = votedAt($ann, '2026-11-16 12:20:00');

    writeMoments('2026-11-14');
    writeMoments('2026-11-15');
    writeMoments('2026-11-16');
    $session = $click->entry_visit_id ?? $click->id;

    expect([momentOf(AnalyticsStep::PostVoted, $before)->session_id, momentOf(AnalyticsStep::PostVoted, $after)->session_id])->toBe([$session, $session])
        ->and(momentOf(AnalyticsStep::PostVoted, $after)->day)->toBe('2026-11-15')
        ->and(momentOf(AnalyticsStep::PostVoted, $back))->visit_id->toBe($click->id)->session_id->toBeNull()
        ->and(momentOf(AnalyticsStep::PostVoted, $soon))->visit_id->toBe($click->id)->session_id->toBeNull();
});

it('puts what a member did after signing in on the visit they are on, wherever the sign-in was put', function () {
    // A sign-in goes on the browser's game visit of the day before the one it is on.
    $game = analyticsVisit('ann', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 09:00:00', 'login_at' => '2026-11-16 20:00:00']);
    $feed = analyticsVisit('ann', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 19:55:00', 'last_seen_at' => '2026-11-16 20:01:00']);
    $ann = memberOf('ann', '2026-11-14 10:10:00');
    $vote = votedAt($ann, '2026-11-16 20:10:00');
    // Dialogs and posts long over, but the visit was seen a minute after the sign-in on it.
    $long = analyticsVisit('bob', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'auth_opened_at' => '2026-11-16 10:05:00', 'login_at' => '2026-11-16 10:45:00', 'last_seen_at' => '2026-11-16 10:46:00']);

    writeMoments();
    $signedIn = AnalyticsMoment::query()->where('step', AnalyticsStep::LoggedIn);

    expect(momentOf(AnalyticsStep::PostVoted, $vote))->visit_id->toBe($feed->id)->session_id->toBe($feed->entry_visit_id ?? $feed->id)
        ->and((clone $signedIn)->where('visit_id', $game->id)->sole()->session_id)->toBeNull()
        ->and((clone $signedIn)->where('visit_id', $long->id)->sole()->session_id)->toBe($long->entry_visit_id ?? $long->id);
});

it('goes on over midnight with a session an account’s own step was the last of, on the visit it is, not the one credited', function () {
    $credited = analyticsVisit('ann', ['network_day' => '2026-11-14']);
    $ann = memberOf('ann', '2026-11-14 10:10:00', ['credited_visit_id' => $credited->id, 'activated_at' => '2026-11-16 23:50:00']);
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 23:45:00']);
    // Over half an hour since the visit was seen, but not since the account was activated on it.
    $vote = votedAt($ann, '2026-11-17 00:18:00');

    writeMoments();

    expect(momentOf(AnalyticsStep::Activated))->visit_id->toBe($credited->id)->session_id->toBe($visit->entry_visit_id ?? $visit->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $vote))->visit_id->toBe($visit->id)->session_id->toBe($visit->entry_visit_id ?? $visit->id);
});

it('goes on with a visit on one device after a shorter one on another', function () {
    $ann = memberOf('phone', '2026-11-14 10:10:00');
    linkBrowser($ann, 'laptop', '2026-11-15 10:00:00');
    $phone = analyticsVisit('phone', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'last_seen_at' => '2026-11-16 12:00:00']);
    $laptop = analyticsVisit('laptop', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:30:00']);
    $soon = votedAt($ann, '2026-11-16 10:40:00');
    $later = votedAt($ann, '2026-11-16 11:50:00');

    writeMoments();

    expect(momentOf(AnalyticsStep::PostVoted, $soon)->visit_id)->toBe($laptop->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $later)->visit_id)->toBe($phone->id);
});

it('never puts a member’s step on a visit of somebody else on a browser they share', function () {
    $ann = memberOf('phone', '2026-11-14 10:10:00');
    $bob = memberOf('laptop', '2026-11-14 11:10:00');
    $hers = analyticsVisit('phone', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 08:20:00']);
    analyticsVisit('laptop', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 08:30:00']);
    $vote = votedAt($ann, '2026-11-16 08:35:00');
    // Signs in on Bob's laptop the next day.
    linkBrowser($ann, 'laptop', '2026-11-17 09:00:00');

    writeMoments();

    expect(momentOf(AnalyticsStep::PostVoted, $vote)->visit_id)->toBe($hers->id);
});

it('finds the visit of a member’s step on a network day that began before the UTC day it was done on', function () {
    $ann = memberOf('ann', '2026-11-14 10:10:00');
    // Fourteen hours ahead of UTC it is the 16th already.
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-15 12:00:00']);
    $vote = votedAt($ann, '2026-11-15 12:05:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));

    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);

    expect(momentOf(AnalyticsStep::PostVoted, $vote))->visit_id->toBe($visit->id)->day->toBe('2026-11-15')
        ->and(momentOf(AnalyticsStep::Arrived)->day)->toBe('2026-11-16');
});

it('writes nothing again until something changes, then only what did', function () {
    $visit = analyticsVisit('ann');
    $ann = memberOf('ann', '2026-11-15 10:10:00');
    activeOn($ann, '2026-11-15', ['voted']);
    $vote = PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => Post::factory()->published()->create(['published_at' => '2026-11-01'])->id, 'created_at' => '2026-11-15 10:20:00']);

    expect(writeMoments())->toBe(4)->and(writeMoments())->toBe(0);

    $ids = AnalyticsMoment::query()->orderBy('id')->pluck('id')->all();
    $visit->forceFill(['auth_opened_at' => '2026-11-15 10:09:00', 'auth_trigger' => 'vote'])->save();

    expect(writeMoments())->toBe(1)->and(AnalyticsMoment::query()->whereKey($ids)->count())->toBe(4);

    // A vote taken back is no step any more, and the last a member did that day leaves nothing of it behind.
    $vote->delete();
    AccountAttribution::query()->update(['signed_up_at' => '2026-11-14 10:10:00', 'confirmed_at' => '2026-11-14 10:10:00']);
    writeMoments();

    expect(momentsWritten())->toBe(['14 10:10 signed_up', '14 10:10 confirmed', '15 10:00 arrived', '15 10:09 auth_opened vote']);
});

it('reads a day of more visits than one block, each once', function () {
    analyticsVisit('ann');
    $template = TrafficVisit::query()->sole()->getAttributes();
    unset($template['id'], $template['entry_visit_id']);
    $rows = array_map(fn (int $n): array => [...$template, 'visitor_hash' => hash('sha256', 'many-'.$n)], range(1, 2050));

    foreach (array_chunk($rows, 100) as $block) {
        TrafficVisit::query()->insert($block);
    }

    expect(writeMoments('2026-11-15'))->toBe(2051)
        ->and(AnalyticsMoment::query()->distinct()->count('person_key'))->toBe(2051)
        ->and(writeMoments('2026-11-15'))->toBe(0);
});

it('reads a day of more members than one block, each once', function () {
    $users = User::factory()->count(3)->create();
    $template = User::factory()->make()->getAttributes();
    User::query()->insert(array_map(fn (int $n): array => [...$template, 'username' => 'many_'.$n, 'email' => "many{$n}@example.test"], range(1, 510)));
    $attribution = AccountAttribution::factory()->make(['user_id' => $users[0]->id, 'signed_up_at' => '2026-11-15 10:10:00', 'confirmed_at' => null, 'credited_visit_id' => null, 'visitor_hash' => null])->getAttributes();
    AccountAttribution::query()->insert(User::query()->where('username', 'like', 'many_%')->pluck('id')->map(fn (int $id): array => [...$attribution, 'user_id' => $id])->all());

    expect(writeMoments('2026-11-15'))->toBe(510)
        ->and(AnalyticsMoment::query()->distinct()->count('person_key'))->toBe(510)
        ->and(writeMoments('2026-11-15'))->toBe(0);
});

it('reads the members of the days beside a day whose visits changed again', function () {
    $ann = memberOf('ann', '2026-11-14 10:10:00');
    $vote = votedAt($ann, '2026-11-16 00:10:00');
    writeMoments();
    expect(momentOf(AnalyticsStep::PostVoted, $vote)->session_id)->toBeNull();

    $visit = analyticsVisit('ann', ['network_day' => '2026-11-15', 'arrived_at' => '2026-11-15 23:55:00']);
    app(RefreshAnalyticsMomentsAction::class)->handle('2026-11-15');

    expect(momentOf(AnalyticsStep::PostVoted, $vote)->visit_id)->toBe($visit->id)
        ->and(writeMoments())->toBe(0);
});

it('fills every day from the first visit’s, then keeps up with the days that change and those told to it', function () {
    $old = analyticsVisit('ann', ['network_day' => '2026-11-02', 'arrived_at' => '2026-11-02 10:00:00']);
    analyticsVisit('bob', ['network_day' => '2026-11-18']);
    $run = fn (): array => app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    $run();

    expect(momentsWritten())->toBe(['02 10:00 arrived', '18 10:00 arrived'])
        ->and(AnalyticsRollupState::current())->moments_filled_at->not->toBeNull()->moments_refreshed_at->toEqual(now());

    $old->forceFill(['auth_opened_at' => '2026-11-02 10:05:00'])->save();
    $this->travel(1)->minutes();
    $run();

    expect(momentsWritten())->toHaveCount(2);

    app(MarkAnalyticsDayAction::class)->handle('2026-11-02');
    $run();

    expect(momentsWritten())->toBe(['02 10:00 arrived', '02 10:05 auth_opened', '18 10:00 arrived'])
        ->and(AnalyticsDirtyDay::query()->exists())->toBeFalse();
});

it('fills every day again after a run of a release that writes none', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-02', 'arrived_at' => '2026-11-02 10:00:00']);
    analyticsVisit('bob', ['network_day' => '2026-11-10', 'arrived_at' => '2026-11-10 10:00:00']);
    $run = fn (): array => app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    $run();
    // It took the marks of the days that changed meanwhile, however old: none can be told from the rest.
    AnalyticsRollupState::query()->update(['moments_refreshed_at' => '2026-11-17 12:00:00']);
    AnalyticsMoment::query()->delete();
    $this->travel(1)->minutes();
    $run();

    expect(momentsWritten())->toBe(['02 10:00 arrived', '10 10:00 arrived'])
        ->and(AnalyticsRollupState::current())->moments_filled_at->toEqual(now())->moments_refreshed_at->toEqual(now());
});

it('fills every day again once there are steps the last run didn’t know', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-02', 'arrived_at' => '2026-11-02 10:00:00']);
    $run = fn (): array => app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    $run();
    AnalyticsMoment::query()->delete();
    $this->travel(1)->minutes();
    $run();
    expect(momentsWritten())->toBe([]);

    AnalyticsRollupState::query()->update(['moments_of' => md5('arrived')]);
    $this->travel(1)->minutes();
    $run();

    expect(momentsWritten())->toBe(['02 10:00 arrived'])
        ->and(AnalyticsRollupState::current())->moments_of->toBe(AnalyticsStep::known())->moments_filled_at->toEqual(now());
});

it('leaves the rows every tab reads up to date when the moments fail, and fills the days again from before the one that did', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-18']);
    $old = analyticsVisit('bob', ['network_day' => '2026-11-02', 'arrived_at' => '2026-11-02 10:00:00']);
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->atLeast()->once();
    $broken = true;
    DB::beforeExecuting(function (string $sql) use (&$broken): void {
        if ($broken && str_starts_with($sql, 'insert') && str_contains($sql, 'analytics_moments')) {
            throw new RuntimeException('no moments today');
        }
    });
    $run = function (): AnalyticsRollupState {
        $this->travel(1)->minutes();
        app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);

        return AnalyticsRollupState::current();
    };

    expect($run())->refreshed_at->toEqual(now())->filled_at->not->toBeNull()->moments_filled_at->toBeNull()
        ->and(momentsWritten())->toBe([]);

    $broken = false;

    expect($run()->moments_filled_at)->not->toBeNull()
        ->and(momentsWritten())->toBe(['02 10:00 arrived', '18 10:00 arrived']);

    // A day marked as changed whose moments fail loses its mark all the same: they are filled again from before it.
    $old->forceFill(['auth_opened_at' => '2026-11-02 10:05:00'])->save();
    app(MarkAnalyticsDayAction::class)->handle('2026-11-02');
    $broken = true;

    expect($run())->moments_filled_at->toBeNull()->moments_through->toBeLessThan('2026-11-02')
        ->and(AnalyticsDirtyDay::query()->exists())->toBeFalse();

    $broken = false;

    expect($run()->moments_filled_at)->not->toBeNull()
        ->and(momentsWritten())->toBe(['02 10:00 arrived', '02 10:05 auth_opened', '18 10:00 arrived']);

    // A failure of today's, however long ago the days were filled: only today's are filled again.
    $this->travelTo(CarbonImmutable::parse('2026-11-25 12:01:00'));
    analyticsVisit('cat', ['network_day' => '2026-11-25']);
    // Were it reached, it would fail too, and the days be left from there.
    analyticsVisit('dan', ['network_day' => '2026-11-21']);
    $broken = true;

    expect($run())->moments_filled_at->toBeNull()->moments_through->toBe('2026-11-24')->moments_refreshed_at->toEqual(now());
});

it('takes the number of a browser off an account a release that knows no numbers deleted', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-15', 'last_seen_at' => '2026-11-15 10:30:00']);
    $ann = memberOf('ann', '2026-11-15 10:10:00');
    $run = fn (): array => app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    $run();
    expect(momentsWritten(browserKey('ann')))->toBe(['15 10:00 arrived', '15 10:10 signed_up', '15 10:10 confirmed']);

    // What that release does: a new hash for the visits, none for the account, no word of its number; and its own run.
    TrafficVisit::query()->update(['visitor_hash' => hash('sha256', 'nobody')]);
    AccountBrowser::query()->delete();
    AccountAttribution::query()->update(['visitor_hash' => null]);
    AnalyticsRollupState::query()->update(['moments_refreshed_at' => '2026-11-17 12:00:00']);
    $this->travel(1)->minutes();
    $run();

    expect(momentsWritten(browserKey('ann')))->toBe([])
        ->and(momentsWritten(browserKey('nobody')))->toBe(['15 10:00 arrived'])
        ->and(momentsWritten(NumberMembersAction::ofAccount($ann->id)))->toBe(['15 10:10 signed_up', '15 10:10 confirmed']);
});

it('writes nothing of an account deleted while its day is read as it was read', function (string $before) {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-15', 'last_seen_at' => '2026-11-15 10:30:00']);
    $ann = memberOf('ann', '2026-11-15 10:10:00');
    $vote = votedAt($ann, '2026-11-15 10:20:00');
    app(NumberMembersAction::class)->handle([$ann->id]);
    $deleted = false;
    // At the first statement that reads the moments written: everything of the account has been read by then.
    DB::beforeExecuting(function (string $sql) use (&$deleted, $ann, $before): void {
        if (! $deleted && str_starts_with($sql, 'select') && str_contains($sql, 'analytics_moments') && str_contains(str_replace(['"', '`'], '', $sql), $before)) {
            $deleted = true;
            app(AnonymizeUserAccountAction::class)->execute($ann);
        }
    });

    writeMoments('2026-11-15');
    $number = AccountAttribution::query()->where('user_id', $ann->id)->sole()->person_key;

    expect($deleted)->toBeTrue()
        ->and(momentsWritten(browserKey('ann')))->toBe([])
        ->and($number)->toBe(AnalyticsVisitRow::key($visit->fresh()->visitor_hash))
        ->and(momentsWritten($number))->toBe(['15 10:00 arrived', '15 10:10 signed_up', '15 10:10 confirmed', "15 10:20 post_voted {$vote}"])
        ->and(writeMoments())->toBe(0);
})->with(['while its visits are' => 'visit_id in', 'while what it did is' => 'holds_until']);

it('keeps when a guest’s vote and rating answer were first cast on a post, whatever becomes of them', function () {
    recordTraffic(site: true);
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-18', 'arrived_at' => '2026-11-18 11:55:00']);
    $record = app(RecordUserActivityAction::class);
    $cast = fn (string $at, bool $rating) => $record->waitingVoteQuietly(7, hash('sha256', 'ann'), CarbonImmutable::parse($at), rating: $rating);
    $cast('2026-11-18 11:58:00', false);
    $cast('2026-11-18 11:59:00', true);
    $cast('2026-11-18 12:00:00', false);

    expect(TrafficVisitPost::query()->sole())->visit_id->toBe($visit->id)->voted->toBeTrue()->views->toBe(0)
        ->waiting_vote_at->toEqual(CarbonImmutable::parse('2026-11-18 11:58:00'))->waiting_rating_at->toEqual(CarbonImmutable::parse('2026-11-18 11:59:00'));

    writeMoments();

    expect(momentsWritten())->toBe(['18 11:55 arrived', '18 11:58 guest_voted 7', '18 11:59 guest_rated 7']);
});

it('writes a guest’s vote that counted once they signed up the same day as one vote', function (bool $changed) {
    turnGuestVotesOn();
    recordTraffic(site: true);
    [$voted, $other] = Post::factory()->published()->count(2)->create(['published_at' => '2026-11-01'])->all();
    analyticsVisit('ann', ['network_day' => '2026-11-18', 'arrived_at' => '2026-11-18 11:30:00', 'last_seen_at' => '2026-11-18 11:58:00']);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 11:40:00'));
    $vote = makeWaitingVote(WaitingVoter::ownerOfBrowser(hash('sha256', 'ann')), $voted);
    // The visit hears of it a moment later.
    app(RecordUserActivityAction::class)->waitingVoteQuietly($voted->id, hash('sha256', 'ann'), CarbonImmutable::parse('2026-11-18 11:40:01'), rating: false);

    if ($changed) {
        $this->travelTo(CarbonImmutable::parse('2026-11-18 11:45:00'));
        $vote->touch();
    }

    $this->travelTo(CarbonImmutable::parse('2026-11-18 11:50:00'));
    $ann = memberOf('ann', '2026-11-18 11:50:00');
    expect(app(CountWaitingVotesAction::class)->handle($ann, hash('sha256', 'ann'))->counted)->toBe(1);
    // A vote of theirs since, on another post, is one of its own.
    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => $other->id, 'created_at' => '2026-11-18 11:55:00']);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00'));
    writeMoments();

    expect(PostVote::query()->where('post_id', $voted->id)->sole()->created_at->format('H:i'))->toBe($changed ? '11:45' : '11:40')
        ->and(array_values(array_filter(momentsWritten(browserKey('ann')), fn (string $moment): bool => str_contains($moment, 'voted'))))->toBe(['18 11:40 guest_voted '.$voted->id, '18 11:55 post_voted '.$other->id])
        ->and(writeMoments())->toBe(0);
})->with(['cast once' => false, 'changed before' => true]);

it('keeps what a member votes and answers after they signed in, on what they had as a guest too', function (bool $new) {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-18', 'arrived_at' => '2026-11-18 09:00:00', 'last_seen_at' => '2026-11-18 20:30:00', 'login_at' => $new ? null : '2026-11-18 10:30:00']);
    $ann = memberOf('ann', $new ? '2026-11-18 10:30:00' : '2026-11-17 09:00:00');
    $post = Post::factory()->published()->create(['published_at' => '2026-11-01']);
    analyticsVisitPost($visit, $post->id, ['waiting_vote_at' => '2026-11-18 10:00:00', 'waiting_rating_at' => '2026-11-18 10:01:00']);
    activeOn($ann, '2026-11-18', ['voted']);
    // The answers of two questions as a guest, counted as they signed in; one to a third since, and the vote taken back and cast again.
    foreach (['10:01', '10:02', '20:00'] as $at) {
        RatingVote::factory()->create(['user_id' => $ann->id, 'post_id' => $post->id, 'created_at' => "2026-11-18 {$at}:00"]);
    }

    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => $post->id, 'created_at' => '2026-11-18 20:05:00']);
    writeMoments();

    expect(array_values(array_filter(momentsWritten(browserKey('ann')), fn (string $moment): bool => preg_match('/voted|rated/', $moment) === 1)))
        ->toBe(["18 10:00 guest_voted {$post->id}", "18 10:01 guest_rated {$post->id}", "18 20:00 post_rated {$post->id}", "18 20:05 post_voted {$post->id}"]);
})->with(['signed up that day' => true, 'signed in' => false]);

it('takes a guest’s vote changed before the account was confirmed for the same one, by the earliest of theirs', function () {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-18', 'arrived_at' => '2026-11-18 09:00:00', 'last_seen_at' => '2026-11-18 11:00:00']);
    $again = analyticsVisit('ann', ['network_day' => '2026-11-18', 'arrived_at' => '2026-11-18 14:00:00', 'last_seen_at' => '2026-11-18 14:10:00']);
    $ann = memberOf('ann', '2026-11-18 10:05:00', ['confirmed_at' => '2026-11-18 10:20:00']);
    $post = Post::factory()->published()->create(['published_at' => '2026-11-01']);
    analyticsVisitPost($visit, $post->id, ['waiting_vote_at' => '2026-11-18 10:00:00']);
    // Of a guest's again, signed out: later than the vote that counted.
    analyticsVisitPost($again, $post->id, ['first_at' => '2026-11-18 14:01:00', 'waiting_vote_at' => '2026-11-18 14:02:00']);
    // Switched at 10:10, as an unconfirmed account's still waits, and counted at 10:20 by when it was changed last.
    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => $post->id, 'created_at' => '2026-11-18 10:10:00']);
    activeOn($ann, '2026-11-18', ['voted']);
    writeMoments();

    expect(array_values(array_filter(momentsWritten(browserKey('ann')), fn (string $moment): bool => str_contains($moment, 'voted'))))->toBe(["18 10:00 guest_voted {$post->id}", "18 14:02 guest_voted {$post->id}"]);
});

it('takes the member’s own vote for the one they had as a guest once the visit’s posts are past their days', function () {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-15', 'last_seen_at' => '2026-11-18 11:00:00']);
    $ann = memberOf('ann', '2026-11-18 10:30:00');
    $post = Post::factory()->published()->create(['published_at' => '2026-11-01']);
    // Of a paid click’s, days after it came.
    analyticsVisitPost($visit, $post->id, ['first_at' => '2026-11-15 10:05:00', 'waiting_vote_at' => '2026-11-18 10:00:00']);
    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => $post->id, 'created_at' => '2026-11-18 10:00:00']);
    activeOn($ann, '2026-11-18', ['voted']);
    writeMoments();
    $votes = fn (): array => array_values(array_filter(momentsWritten(browserKey('ann')), fn (string $moment): bool => str_contains($moment, 'voted')));
    expect($votes())->toBe(["18 10:00 guest_voted {$post->id}"]);

    $this->travelTo('2027-02-25 12:00:00');
    AnalyticsDirtyDay::query()->delete();
    $this->artisan('traffic:purge-expired')->assertSuccessful();
    // Beside the days the visits' own retention runs through.
    $days = AnalyticsDirtyDay::query()->where('day', '>=', '2026-11-01')->orderBy('day')->pluck('day')->all();
    expect($days)->toBe(['2026-11-15', '2026-11-18']);
    array_map(app(RefreshAnalyticsMomentsAction::class)->handle(...), $days);

    expect($votes())->toBe(["18 10:00 post_voted {$post->id}"]);
});

it('keeps a member’s vote apart from one cast as a guest later the same day', function () {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-18', 'arrived_at' => '2026-11-18 09:00:00', 'last_seen_at' => '2026-11-18 11:00:00']);
    $ann = memberOf('ann', '2026-11-17 09:00:00');
    $post = Post::factory()->published()->create(['published_at' => '2026-11-01']);
    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => $post->id, 'created_at' => '2026-11-18 09:10:00']);
    activeOn($ann, '2026-11-18', ['voted']);
    analyticsVisitPost($visit, $post->id, ['views' => 0, 'first_at' => '2026-11-18 11:00:00', 'waiting_vote_at' => '2026-11-18 11:00:00']);
    writeMoments();

    expect(array_values(array_filter(momentsWritten(), fn (string $moment): bool => str_contains($moment, 'voted'))))->toBe(['18 09:10 post_voted '.$post->id, '18 11:00 guest_voted '.$post->id]);
});

it('writes nothing of an account that never confirmed, purged while its day is read', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-15', 'last_seen_at' => '2026-11-15 10:30:00']);
    $ann = memberOf('ann', '2026-11-15 10:10:00', ['confirmed_at' => null]);
    $ann->forceFill(['email_verified_at' => null, 'email_first_verified_at' => null, 'created_at' => '2026-11-15 10:10:00'])->save();
    $purged = false;
    // At the first statement after the accounts' steps are read: before they are numbered.
    DB::beforeExecuting(function (string $sql) use (&$purged, $ann): void {
        if (! $purged && str_contains($sql, 'user_activity_days')) {
            $purged = true;
            app(PurgeUnconfirmedAccountAction::class)->handle($ann->id, now());
        }
    });

    app(RefreshAnalyticsMomentsAction::class)->ofMembers('2026-11-15');

    expect($purged)->toBeTrue()
        ->and($ann->refresh()->anonymized_at)->not->toBeNull()
        ->and(momentsWritten())->toBe([]);
});

it('goes with its visit, and past the visits’ days without one', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-14']);
    analyticsVisit('bob', ['network_day' => '2026-11-18']);
    memberOf('cid', '2026-11-14 10:10:00');
    memberOf('dan', '2026-11-17 10:10:00');
    writeMoments();
    config(['traffic.retention_days.visits' => 2]);

    $this->artisan('traffic:purge-expired')->expectsOutputToContain('Deleted 2 moments of members.')->assertSuccessful();

    expect(momentsWritten())->toBe(['17 10:10 signed_up', '17 10:10 confirmed', '18 10:00 arrived'])
        // A day read again doesn't bring them back, though the account is there.
        ->and(writeMoments())->toBe(0);

    // Nor does it leave those of a day past its time since.
    config(['traffic.retention_days.visits' => 0]);
    writeMoments();
    expect(momentsWritten())->toBe(['18 10:00 arrived']);
});

it('keeps what a visit did with a post no longer than the post itself is kept', function () {
    config(['traffic.retention_days.visit_details' => 1]);
    analyticsVisitPost(analyticsVisit('ann', ['network_day' => '2026-11-14']), 7);
    analyticsVisitPost(analyticsVisit('bob', ['network_day' => '2026-11-17']), 8);
    writeMoments();

    $this->artisan('traffic:purge-expired')->expectsOutputToContain('Deleted 1 moments of posts.')->assertSuccessful();

    expect(momentsWritten())->toBe(['14 10:00 arrived', '17 10:00 arrived', '17 10:00 post_opened 8']);

    // The day the row of a post went on is read again, and the moment goes with it.
    writeMoments();
    expect(momentsWritten())->toBe(['14 10:00 arrived', '17 10:00 arrived']);
});

it('keeps the session of what a paid click did once the posts that showed it going on are gone', function () {
    config(['traffic.retention_days.visit_details' => 2]);
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['network_day' => '2026-11-15', 'holds_until' => '2026-11-22 10:00:00', 'signup_submitted_at' => '2026-11-15 11:10:00']);
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-15 10:25:00']);
    analyticsVisitPost($click, 8, ['first_at' => '2026-11-15 10:50:00']);
    writeMoments();
    $session = $click->entry_visit_id ?? $click->id;
    expect(momentOf(AnalyticsStep::SignupSubmitted)->session_id)->toBe($session);

    $this->artisan('traffic:purge-expired')->assertSuccessful();
    writeMoments();

    expect(momentsWritten())->toBe(['15 10:00 arrived', '15 11:10 signup_submitted'])
        ->and(momentOf(AnalyticsStep::SignupSubmitted))->session_id->toBe($session)->day->toBe('2026-11-15');
});

it('forgets what an account never confirmed did, and keeps what its browser’s visits recorded', function () {
    analyticsVisit('ann');
    $ann = memberOf('ann', '2026-11-15 10:10:00', ['confirmed_at' => null]);
    $ann->forceFill(['email_verified_at' => null, 'email_first_verified_at' => null, 'created_at' => '2026-11-15 10:10:00'])->save();
    linkBrowser($ann, 'laptop', '2026-11-16 10:05:00');
    analyticsVisit('laptop', ['network_day' => '2026-11-16', 'last_seen_at' => '2026-11-16 10:30:00']);
    writeMoments();
    expect(momentsWritten(browserKey('ann')))->toBe(['15 10:00 arrived', '15 10:10 signed_up', '16 10:00 arrived']);

    app(PurgeUnconfirmedAccountAction::class)->handle($ann->id, now());

    expect(momentsWritten())->toBe(['15 10:00 arrived', '16 10:00 arrived'])
        ->and(momentsWritten(browserKey('ann')))->toBe(['15 10:00 arrived'])
        ->and(momentsWritten(browserKey('laptop')))->toBe(['16 10:00 arrived'])
        ->and(writeMoments())->toBe(0);
});

it('keeps a deleted member one person no browser leads to, written the same again', function () {
    $phone = analyticsVisit('phone', ['last_seen_at' => '2026-11-15 10:30:00']);
    $laptop = analyticsVisit('laptop', ['network_day' => '2026-11-16', 'last_seen_at' => '2026-11-16 10:30:00']);
    $ann = memberOf('phone', '2026-11-15 10:10:00');
    linkBrowser($ann, 'laptop', '2026-11-16 10:05:00');
    $onPhone = votedAt($ann, '2026-11-15 10:20:00');
    $onLaptop = votedAt($ann, '2026-11-16 10:20:00');
    writeMoments();
    expect(momentsWritten(browserKey('phone')))->toHaveCount(6)
        ->and(momentOf(AnalyticsStep::PostVoted, $onLaptop)->visit_id)->toBe($laptop->id);

    app(AnonymizeUserAccountAction::class)->execute($ann);

    $number = fn (TrafficVisit $visit): int => AnalyticsVisitRow::key($visit->fresh()->visitor_hash);

    expect([momentsWritten(browserKey('phone')), momentsWritten(browserKey('laptop')), momentsWritten(NumberMembersAction::ofAccount($ann->id))])->toBe([[], [], []])
        ->and(momentsWritten($number($phone)))->toBe(['15 10:00 arrived', '15 10:10 signed_up', '15 10:10 confirmed', "15 10:20 post_voted {$onPhone}", "16 10:20 post_voted {$onLaptop}"])
        ->and(momentsWritten($number($laptop)))->toBe(['16 10:00 arrived'])
        ->and(momentOf(AnalyticsStep::PostVoted, $onPhone)->visit_id)->toBe($phone->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $onLaptop))->visit_id->toBeNull()->session_id->toBeNull()
        ->and(writeMoments())->toBe(0);
});

it('takes a deleted member off a browser a living account shares, whichever of the two signed up in it', function (bool $first) {
    // Ann signed up in the shared browser, or on her phone and signed in there; Bob did after her, or before.
    $ann = memberOf($first ? 'shared' : 'phone', '2026-11-14 10:10:00', ['credited_visit_id' => null, 'returned_at' => $first ? '2026-11-15 10:15:00' : '2026-11-17 10:15:00']);
    $bob = memberOf($first ? 'laptop' : 'shared', '2026-11-14 11:10:00');
    linkBrowser($first ? $bob : $ann, 'shared', '2026-11-16 10:05:00');
    analyticsVisit('shared', ['network_day' => '2026-11-15', 'last_seen_at' => '2026-11-15 10:30:00']);
    $visit = analyticsVisit('shared', ['network_day' => '2026-11-17', 'last_seen_at' => '2026-11-17 10:30:00']);
    $vote = votedAt($ann, $first ? '2026-11-15 10:20:00' : '2026-11-17 10:20:00');
    writeMoments();
    expect(momentOf(AnalyticsStep::PostVoted, $vote)->visit_id)->not->toBeNull()
        ->and(momentOf(AnalyticsStep::Returned))->session_id->not->toBeNull()->visit_id->toBeNull();
    $old = AccountAttribution::query()->where('user_id', $ann->id)->sole()->person_key;

    app(AnonymizeUserAccountAction::class)->execute($ann);

    $number = AccountAttribution::query()->where('user_id', $ann->id)->sole()->person_key;
    $steps = AnalyticsMoment::query()->where('person_key', $number);

    expect($number)->not->toBe($old)->not->toBe(NumberMembersAction::ofAccount($ann->id))
        ->and((clone $steps)->pluck('step')->map->value->sort()->values()->all())->toBe(['confirmed', 'post_voted', 'returned', 'signed_up'])
        ->and((clone $steps)->where(fn ($named) => $named->whereNotNull('session_id')->orWhereNotNull('visit_id'))->exists())->toBeFalse()
        ->and(AnalyticsMoment::query()->where('person_key', $old)->whereIn('step', AnalyticsStep::ofMembers())->exists())->toBeFalse()
        ->and(AnalyticsMoment::query()->where('visit_id', $visit->id)->sole()->person_key)->toBe(AccountAttribution::query()->where('user_id', $bob->id)->sole()->person_key)
        ->and($visit->fresh()->visitor_hash)->toBe(hash('sha256', 'shared'))
        ->and(writeMoments())->toBe(0);
})->with(['she signed up in it' => true, 'he signed up in it' => false]);

it('takes the visits off what a member no sign-up is recorded of did, once they delete the account', function () {
    analyticsVisit('ann', ['network_day' => '2026-11-16', 'last_seen_at' => '2026-11-16 10:30:00']);
    $ann = User::factory()->create();
    app(LinkAccountBrowserAction::class)->handle($ann->id, hash('sha256', 'ann'), CarbonImmutable::parse('2026-11-16 10:05:00'));
    activeOn($ann, '2026-11-16', ['voted']);
    PostVote::factory()->create(['user_id' => $ann->id, 'post_id' => Post::factory()->published()->create(['published_at' => '2026-11-01'])->id, 'created_at' => '2026-11-16 10:10:00']);
    writeMoments();
    $vote = AnalyticsMoment::query()->where('step', AnalyticsStep::PostVoted);
    expect($vote->sole()->visit_id)->not->toBeNull();

    app(AnonymizeUserAccountAction::class)->execute($ann);

    expect($vote->sole())->visit_id->toBeNull()->session_id->toBeNull()->person_key->toBe(NumberMembersAction::ofAccount($ann->id))
        ->and(writeMoments())->toBe(0);
});

it('reads each step either from a visit or from what a member did, and a moment as seconds in UTC', function () {
    expect(array_intersect(AnalyticsStep::ofVisits(), AnalyticsStep::ofMembers()))->toBe([])
        ->and(count(AnalyticsStep::ofVisits()) + count(AnalyticsStep::ofMembers()))->toBe(count(AnalyticsStep::cases()))
        ->and(VisitSteps::seconds('2026-11-15 10:00:00.123'))->toBe(CarbonImmutable::parse('2026-11-15 10:00:00', 'UTC')->getTimestamp());
});
