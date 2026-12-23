<?php

use App\Enums\TrafficDevice;
use App\Queries\Analytics\RegistrationFunnelQuery;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\FunnelLanding;
use App\Support\Traffic\Capture\BotSignals;
use Carbon\CarbonImmutable;

/**
 * The registration funnel of a period's new visitors: the people with a
 * visit the filters and the landing admit, and what each did over the
 * period's visits — a step counting only the people of the steps before it,
 * Google or Facebook counted whether or not the registration form was seen —
 * with what opened the dialog, every reason a sign-up was refused, the people
 * of each step who viewed a post, and everyone who signed up by any way.
 * Every read is read from Analytics' own rows and, where the cells of each
 * day's people are kept, again with the funnel allowed to read them: from the
 * cells where they hold the read, from the rows where they don't — the same
 * either way.
 */
beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-18 12:00:00');

    // The way through by email, from the header's Sign up, a post viewed on the way.
    $ann = analyticsVisit('ann', ['landing_key' => 'feed', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'header_signup', 'register_form_at' => '2026-11-15 10:01:00', 'signup_submitted_at' => '2026-11-15 10:02:00', 'signup_at' => '2026-11-15 10:02:00', 'account_at' => '2026-11-15 11:00:00', 'activated_at' => '2026-11-16 09:00:00']);
    analyticsVisitPost($ann, 7, ['views' => 1]);
    // From a vote on the post landed on: the address was taken.
    analyticsVisit('bob', ['landing_key' => 'posts.show', 'landing_post_id' => 42, 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'vote', 'register_form_at' => '2026-11-15 10:01:00', 'signup_submitted_at' => '2026-11-15 10:02:00', 'signup_refused_at' => '2026-11-15 10:02:00', 'signup_refusals' => 1]);
    // Google from the sign-in form: no registration form seen, an account at once.
    analyticsVisit('cat', ['landing_key' => 'feed', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'header_login', 'social_started_at' => '2026-11-15 10:01:30', 'social_provider' => 'google', 'signup_at' => '2026-11-15 10:02:00', 'account_at' => '2026-11-15 10:02:00']);
    // Landed and left.
    analyticsVisit('dan', ['landing_key' => 'feed']);
    // A member: no new visitor.
    analyticsVisit('eve', ['landing_key' => 'feed', 'known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'header_login']);
    // Landed on the post, signed up the next day on a game's own form.
    analyticsVisit('fay', ['landing_key' => 'posts.show', 'landing_post_id' => 42]);
    analyticsVisit('fay', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'games.play:3', 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'game_form', 'register_form_at' => '2026-11-16 10:01:00', 'signup_submitted_at' => '2026-11-16 10:02:00', 'signup_at' => '2026-11-16 10:02:00']);

    fillAnalyticsRollup();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('counts each step among the people of the steps before it, Google or Facebook whether or not the registration form was seen', function () {
    $funnel = readRowsAndCells(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any());

    expect($funnel->people())->toBe([
        'landed' => 5, 'opened' => 4, 'register_form' => 3, 'started' => 4, 'sent_email' => 3, 'started_social' => 1,
        'signed_up' => 3, 'confirmed' => 2, 'activated' => 1,
    ])
        ->and($funnel->viewedPost())->toBe(['landed' => 1, 'opened' => 1, 'register_form' => 1, 'started' => 1, 'signed_up' => 1, 'confirmed' => 1, 'activated' => 1])
        ->and($funnel->signedUpAnyWay)->toBe(3)
        ->and($funnel->triggers)->toBe(['game_form' => 1, 'header_login' => 1, 'header_signup' => 1, 'vote' => 1])
        ->and($funnel->refusals)->toBe(['email_taken' => 1]);
});

it('takes the people who landed where asked, and what they did on any visit of the period', function (FunnelLanding $landing, array $people) {
    $funnel = readRowsAndCells(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), $landing);

    expect(array_intersect_key($funnel->people(), $people))->toBe($people);
})->with([
    'the home feed' => [fn () => FunnelLanding::feed(), ['landed' => 3, 'opened' => 2, 'signed_up' => 2]],
    'any post' => [fn () => FunnelLanding::anyPost(), ['landed' => 2, 'opened' => 2, 'register_form' => 2, 'started' => 2, 'signed_up' => 1, 'confirmed' => 0]],
    'that post' => [fn () => FunnelLanding::post(42), ['landed' => 2, 'signed_up' => 1]],
    'another post' => [fn () => FunnelLanding::post(43), ['landed' => 0, 'opened' => 0]],
    // fay's second session landed on the game's page.
    'any other page' => [fn () => FunnelLanding::other(), ['landed' => 1, 'opened' => 1, 'signed_up' => 1]],
]);

it('narrows the people by the page’s filters together with the landing, from the cells where a level holds both', function (array $filter, FunnelLanding $landing, bool $fromCells, array $people) {
    $funnel = readRowsAndCells(RegistrationFunnelQuery::class, $fromCells)->read(analyticsFilter('7d', ...$filter), $landing);

    expect(array_intersect_key($funnel->people(), $people))->toBe($people);
})->with([
    'a device, anywhere' => [[TrafficDevice::Mobile], fn () => FunnelLanding::any(), true, ['landed' => 5, 'signed_up' => 3]],
    'another device' => [[TrafficDevice::Desktop], fn () => FunnelLanding::any(), true, ['landed' => 0, 'signed_up' => 0]],
    'a device and the home feed' => [[TrafficDevice::Mobile], fn () => FunnelLanding::feed(), true, ['landed' => 3, 'signed_up' => 2]],
    'a device and that post' => [[TrafficDevice::Mobile], fn () => FunnelLanding::post(42), true, ['landed' => 2, 'signed_up' => 1]],
    // No level holds a source with a landing, nor the cells of the posts landed on a source.
    'a source and the home feed' => [[null, AnalyticsSource::DIRECT], fn () => FunnelLanding::feed(), false, ['landed' => 3, 'confirmed' => 2]],
    'a source and that post' => [[null, AnalyticsSource::DIRECT], fn () => FunnelLanding::post(42), false, ['landed' => 2, 'register_form' => 2]],
    'a source, a device and any post' => [[TrafficDevice::Mobile, AnalyticsSource::DIRECT], fn () => FunnelLanding::anyPost(), false, ['landed' => 2, 'started' => 2]],
]);

it('narrows the people by the page’s filters, and counts what they did on a later visit from anywhere', function () {
    // Came from Reddit, signed up the next day on a visit of no source; someone else came from Google.
    analyticsVisit('gus', ['source_key' => 'reddit:organic', 'landing_key' => 'feed']);
    analyticsVisit('gus', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'feed', 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'header_signup', 'register_form_at' => '2026-11-16 10:01:00', 'signup_submitted_at' => '2026-11-16 10:02:00', 'signup_at' => '2026-11-16 10:02:00']);
    analyticsVisit('hal', ['source_key' => 'google:organic', 'landing_key' => 'feed', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'vote']);

    $funnel = readRowsAndCells(RegistrationFunnelQuery::class)->read(analyticsFilter('7d', source: 'reddit:organic'), FunnelLanding::any());

    expect(array_intersect_key($funnel->people(), array_flip(['landed', 'opened', 'signed_up'])))->toBe(['landed' => 1, 'opened' => 1, 'signed_up' => 1])
        ->and($funnel->triggers)->toBe(['header_signup' => 1]);
});

it('counts what a person did on any visit of the period that no crawler made: a known one, one whose page never ran, one of a day before the landing', function () {
    // Landed from Reddit; the day before, a paid click whose page never ran sent the email form and signed up; the day after, back
    // as a known browser, opened the dialog and saw the form; a crawler on the same browser confirmed and activated.
    analyticsVisit('gus', ['network_day' => '2026-11-14', 'arrived_at' => '2026-11-14 10:00:00', 'opened_at' => null, 'source_key' => 'google:organic', 'signup_submitted_at' => '2026-11-14 10:02:00', 'signup_at' => '2026-11-14 10:02:00']);
    analyticsVisit('gus', ['source_key' => 'reddit:organic', 'landing_key' => 'feed']);
    analyticsVisit('gus', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'header_signup', 'register_form_at' => '2026-11-16 10:01:00']);
    analyticsVisit('gus', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 10:00:00', 'bot_flags' => BotSignals::CRAWLER, 'account_at' => '2026-11-17 10:05:00', 'activated_at' => '2026-11-17 11:00:00', 'votes' => 1]);
    // A crawler from Reddit, and a member from Reddit: neither landed.
    analyticsVisit('hal', ['source_key' => 'reddit:organic', 'landing_key' => 'feed', 'bot_flags' => BotSignals::CRAWLER, 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'vote']);
    analyticsVisit('ivy', ['source_key' => 'reddit:organic', 'landing_key' => 'feed', 'known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'header_login', 'signup_at' => '2026-11-15 10:02:00']);

    $funnel = readRowsAndCells(RegistrationFunnelQuery::class)->read(analyticsFilter('7d', source: 'reddit:organic'), FunnelLanding::any());

    expect($funnel->people())->toBe([
        'landed' => 1, 'opened' => 1, 'register_form' => 1, 'started' => 1, 'sent_email' => 1, 'started_social' => 0,
        'signed_up' => 1, 'confirmed' => 0, 'activated' => 0,
    ])
        ->and($funnel->signedUpAnyWay)->toBe(1)
        ->and($funnel->voted)->toBe(0)
        ->and($funnel->triggers)->toBe(['header_signup' => 1])
        ->and($funnel->refusals)->toBe([]);
});

it('leaves out the steps and the landings of the days just before and just after the period', function () {
    // zed landed in the period. The day before its first day, back as a known browser, it opened the dialog for an upload, sent the
    // form and was refused as screened; the day after its last — a source a day ahead — it confirmed, activated, voted, opened the
    // dialog for a rating and was held back by a limit.
    analyticsVisit('zed', ['landing_key' => 'feed']);
    analyticsVisit('zed', ['network_day' => '2026-11-11', 'arrived_at' => '2026-11-11 10:00:00', 'known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-11 10:01:00', 'auth_trigger' => 'upload', 'register_form_at' => '2026-11-11 10:01:00', 'signup_submitted_at' => '2026-11-11 10:02:00', 'signup_at' => '2026-11-11 10:02:00', 'signup_refused_at' => '2026-11-11 10:02:00', 'signup_refusals' => 8]);
    analyticsVisit('zed', ['network_day' => '2026-11-19', 'arrived_at' => '2026-11-18 11:00:00', 'known' => true, 'known_reason' => 'browser', 'account_at' => '2026-11-18 11:05:00', 'activated_at' => '2026-11-18 11:30:00', 'votes' => 2, 'auth_opened_at' => '2026-11-18 11:01:00', 'auth_trigger' => 'rating', 'signup_refused_at' => '2026-11-18 11:02:00', 'signup_refusals' => 16]);
    // Landed only on those days, on posts of their own, having taken steps.
    analyticsVisit('yan', ['network_day' => '2026-11-11', 'arrived_at' => '2026-11-11 10:00:00', 'landing_key' => 'posts.show', 'landing_post_id' => 46, 'auth_opened_at' => '2026-11-11 10:01:00', 'auth_trigger' => 'page', 'register_form_at' => '2026-11-11 10:01:00']);
    analyticsVisit('xia', ['network_day' => '2026-11-19', 'arrived_at' => '2026-11-18 11:30:00', 'landing_key' => 'posts.show', 'landing_post_id' => 47, 'social_started_at' => '2026-11-18 11:31:00', 'signup_at' => '2026-11-18 11:32:00']);

    $week = readRowsAndCells(RegistrationFunnelQuery::class);
    $funnel = $week->read(analyticsFilter('7d'), FunnelLanding::any());

    expect($funnel->people())->toBe([
        'landed' => 6, 'opened' => 4, 'register_form' => 3, 'started' => 4, 'sent_email' => 3, 'started_social' => 1,
        'signed_up' => 3, 'confirmed' => 2, 'activated' => 1,
    ])
        ->and($funnel->voted)->toBe(0)
        ->and($funnel->triggers)->toBe(['game_form' => 1, 'header_login' => 1, 'header_signup' => 1, 'vote' => 1])
        ->and($funnel->refusals)->toBe(['email_taken' => 1])
        ->and($week->landingPosts(analyticsFilter('7d'), 12))->toBe([42 => 2])
        ->and($week->read(analyticsFilter('7d'), FunnelLanding::post(46))->people()['landed'])->toBe(0)
        ->and($week->read(analyticsFilter('7d'), FunnelLanding::post(47))->people()['landed'])->toBe(0);
});

it('counts a step taken on a visit whose page never ran: the day before the landing, a day of nobody else’s before it, and one after it', function () {
    // uma: the day before her page first ran, a visit of hers whose page never did opened the dialog from the header, showed the
    // registration form, sent it and was refused as screened.
    analyticsVisit('uma', ['network_day' => '2026-11-14', 'arrived_at' => '2026-11-14 10:00:00', 'opened_at' => null, 'auth_opened_at' => '2026-11-14 10:01:00', 'auth_trigger' => 'header_signup', 'register_form_at' => '2026-11-14 10:01:00', 'signup_submitted_at' => '2026-11-14 10:02:00', 'signup_refused_at' => '2026-11-14 10:02:00', 'signup_refusals' => 8]);
    analyticsVisit('uma', ['source_key' => 'news:organic', 'landing_key' => 'feed']);
    // vic: on the period's first day, which no other visit has, such a visit opened the dialog from a vote, went on to Google and signed up.
    analyticsVisit('vic', ['network_day' => '2026-11-12', 'arrived_at' => '2026-11-12 10:00:00', 'opened_at' => null, 'auth_opened_at' => '2026-11-12 10:01:00', 'auth_trigger' => 'vote', 'social_started_at' => '2026-11-12 10:01:30', 'social_provider' => 'google', 'signup_at' => '2026-11-12 10:02:00']);
    analyticsVisit('vic', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'source_key' => 'news:organic', 'landing_key' => 'feed']);
    // wyn: two days after landing, on a day of no other visit, the whole way by email, then confirmed.
    analyticsVisit('wyn', ['source_key' => 'news:organic', 'landing_key' => 'feed']);
    analyticsVisit('wyn', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 10:00:00', 'opened_at' => null, 'auth_opened_at' => '2026-11-17 10:01:00', 'auth_trigger' => 'page', 'register_form_at' => '2026-11-17 10:01:00', 'signup_submitted_at' => '2026-11-17 10:02:00', 'signup_at' => '2026-11-17 10:02:00', 'account_at' => '2026-11-17 10:20:00']);

    $funnel = readRowsAndCells(RegistrationFunnelQuery::class)->read(analyticsFilter('7d', source: 'news:organic'), FunnelLanding::any());

    expect($funnel->people())->toBe([
        'landed' => 3, 'opened' => 3, 'register_form' => 2, 'started' => 3, 'sent_email' => 2, 'started_social' => 1,
        'signed_up' => 2, 'confirmed' => 1, 'activated' => 0,
    ])
        ->and($funnel->triggers)->toBe(['header_signup' => 1, 'page' => 1, 'vote' => 1])
        ->and($funnel->refusals)->toBe(['screened' => 1]);
});

it('counts the openers and the reasons of the people who landed only, each person under every one their visits met', function () {
    // Opened by a vote and refused for two reasons at once; back as a known browser, opened from the header and refused by the challenge.
    analyticsVisit('kim', ['landing_key' => 'feed', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'vote', 'register_form_at' => '2026-11-15 10:01:00', 'signup_submitted_at' => '2026-11-15 10:02:00', 'signup_refused_at' => '2026-11-15 10:02:00', 'signup_refusals' => 3]);
    analyticsVisit('kim', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'header_signup', 'signup_refused_at' => '2026-11-16 10:02:00', 'signup_refusals' => 4]);
    // A member, and a crawler: what opened their dialogs and why they were refused counts for no one.
    analyticsVisit('leo', ['known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'upload', 'signup_refused_at' => '2026-11-15 10:02:00', 'signup_refusals' => 16]);
    analyticsVisit('max', ['bot_flags' => BotSignals::CRAWLER, 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'rating', 'signup_refused_at' => '2026-11-15 10:02:00', 'signup_refusals' => 32]);

    $funnel = readRowsAndCells(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any());

    expect($funnel->triggers)->toBe(['game_form' => 1, 'header_login' => 1, 'header_signup' => 2, 'vote' => 2])
        ->and($funnel->refusals)->toBe(['email_taken' => 2, 'invalid' => 1, 'captcha' => 1])
        ->and(array_intersect_key($funnel->people(), array_flip(['landed', 'opened', 'sent_email', 'signed_up'])))->toBe(['landed' => 6, 'opened' => 5, 'sent_email' => 4, 'signed_up' => 3]);
});

it('offers the posts new visitors landed on most, by people, the most first, then by the post, narrowed by the page’s filters', function () {
    analyticsVisit('nia', ['landing_key' => 'posts.show', 'landing_post_id' => 43, 'device' => 'desktop']);
    analyticsVisit('oli', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'posts.show', 'landing_post_id' => 43]);
    analyticsVisit('pam', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'posts.show', 'landing_post_id' => 44]);
    // A member, a crawler and a page that only names a post: none landed on a post's page.
    analyticsVisit('quinn', ['landing_key' => 'posts.show', 'landing_post_id' => 44, 'known' => true, 'known_reason' => 'browser']);
    analyticsVisit('rob', ['landing_key' => 'posts.show', 'landing_post_id' => 44, 'bot_flags' => BotSignals::CRAWLER]);
    analyticsVisit('sam', ['landing_key' => 'feed', 'landing_post_id' => 45]);

    $posts = readRowsAndCells(RegistrationFunnelQuery::class);

    expect($posts->landingPosts(analyticsFilter('7d'), 12))->toBe([42 => 2, 43 => 2, 44 => 1])
        ->and($posts->landingPosts(analyticsFilter('7d'), 2))->toBe([42 => 2, 43 => 2])
        ->and($posts->landingPosts(analyticsFilter('7d', TrafficDevice::Desktop), 12))->toBe([43 => 1])
        // The cells of the posts landed on aren't split by source.
        ->and(readRowsAndCells(RegistrationFunnelQuery::class, fromCells: false)->landingPosts(analyticsFilter('7d', TrafficDevice::Mobile, AnalyticsSource::DIRECT), 12))->toBe([42 => 2, 43 => 1, 44 => 1])
        // The funnel of the post a page only names is that page's.
        ->and($posts->read(analyticsFilter('7d'), FunnelLanding::post(45))->people()['landed'])->toBe(1);
});

it('reads the funnel only from Analytics’ own rows, and says so while they aren’t ready', function () {
    config(['analytics.rollup.read' => false]);
    app()->forgetScopedInstances();

    expect(app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any()))->toBeNull()
        ->and(app(RegistrationFunnelQuery::class)->landingPosts(analyticsFilter('7d'), 12))->toBe([]);
});
