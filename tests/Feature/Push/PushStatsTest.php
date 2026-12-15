<?php

use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\TrafficChannel;
use App\Filament\Pages\PushNotificationsPage;
use App\Http\Controllers\Push\OpenPushController;
use App\Models\AppOpen;
use App\Models\GameAttempt;
use App\Models\ProjectSettings;
use App\Models\PushAsk;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\User;
use App\Queries\Push\PushStatsQuery;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * What notifications and the installed app bring (docs/architecture/push.md,
 * "Statistics"): their visits as channels of their own, and Growth →
 * Notifications → Stats.
 */

const STATS_BROWSER = 'statsbrowser0000000000000000000000000001';

/** The arrival a site page hands its script, read back. */
function arrivalOn(string $address): ?array
{
    return printedArrival(test()->withCookie((string) config('games.visitor_cookie.name'), STATS_BROWSER)->get($address)->assertOk(), STATS_BROWSER);
}

it('counts the installed app\'s start, and the page a notification opened, as channels of their own', function () {
    recordTraffic(site: true);

    // The app starts on the feed; its page prints the arrival like any other.
    expect(arrivalOn('/?source=app')['channel'] ?? null)->toBe('app');

    session()->put(OpenPushController::SESSION_KEY, ['delivery' => 1, 'kind' => 'rematch', 'at' => now()->getTimestamp()]);

    expect(arrivalOn('/about'))->toMatchArray(['channel' => 'push', 'origin' => 'rematch'])
        // Once: the next page of the visit is the site's own.
        ->and(arrivalOn('/about')['channel'] ?? null)->not->toBe('push');

    session()->put(OpenPushController::SESSION_KEY, ['delivery' => 2, 'kind' => 'come_back', 'at' => now()->subMinutes(5)->getTimestamp()]);

    expect(arrivalOn('/about')['channel'] ?? null)->not->toBe('push');

    // A notification opened in the installed app, on the app's own start page: the notification is what brought them.
    session()->put(OpenPushController::SESSION_KEY, ['delivery' => 3, 'kind' => 'new_duel', 'at' => now()->getTimestamp()]);

    expect(arrivalOn('/?source=app'))->toMatchArray(['channel' => 'push', 'origin' => 'new_duel']);
});

it('keeps a notification\'s mark through a redirect for the page after, and reads the app only on the feed', function () {
    recordTraffic(site: true);
    $settings = ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'allow_guest_viewing' => false]])->save();
    app(ProjectSettingsManager::class)->flush();
    session()->put(OpenPushController::SESSION_KEY, ['delivery' => 1, 'kind' => 'votes_waiting', 'at' => now()->getTimestamp()]);

    $this->get('/')->assertRedirect(route('login'));

    expect(arrivalOn('/about'))->toMatchArray(['channel' => 'push', 'origin' => 'votes_waiting'])
        ->and(arrivalOn('/about?source=app')['channel'] ?? null)->not->toBe('app');
});

it('gives a notification\'s mark ten minutes more when its rematch link asks a member to sign in, never a mark left over', function () {
    // The mark's time is read against the clock: one that moved on a second during the request would miss it.
    $this->freezeTime();
    $attempt = GameAttempt::factory()->create(['user_id' => User::factory()->create()->id, 'visitor_hash' => null]);
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);

    session()->put(OpenPushController::SESSION_KEY, ['delivery' => 1, 'kind' => 'rematch', 'at' => now()->getTimestamp()]);
    $this->get($link)->assertRedirect('/login');

    expect(session(OpenPushController::SESSION_KEY)['at'])->toBe(now()->getTimestamp() + 600);

    // A mark an earlier open left unspent, out of time by now, stays out of time.
    $stale = ['delivery' => 2, 'kind' => 'come_back', 'at' => now()->subMinutes(5)->getTimestamp()];
    session()->put(OpenPushController::SESSION_KEY, $stale);
    $this->get($link)->assertRedirect('/login');

    expect(session(OpenPushController::SESSION_KEY))->toBe($stale);
});

it('names the two channels as sources of their own in Analytics', function () {
    expect(AnalyticsSource::keyFor(TrafficChannel::Push, null, null))->toBe('push')
        ->and(AnalyticsSource::keyFor(TrafficChannel::App, null, 'example.com'))->toBe('app')
        ->and(AnalyticsSource::label('push'))->toBe('Notifications')
        ->and(AnalyticsSource::label('app'))->toBe('Installed app')
        ->and(AnalyticsSource::medium('push'))->toBe('push')
        ->and(AnalyticsSource::group('app'))->toBe('Installed app')
        ->and(AnalyticsSource::read('push'))->toBe('push')
        ->and(AnalyticsSource::networkType('app'))->toBeNull();
});

it('counts subscribers, asks, pushes and the app\'s opens for the days chosen', function () {
    $now = CarbonImmutable::now();
    $member = User::factory()->create();
    $phone = PushSubscription::factory()->create(['platform' => 'android', 'locale' => 'ru', 'installed_app' => true]);
    PushSubscription::factory()->create(['platform' => 'ios', 'locale' => 'en', 'user_id' => $member->id]);
    PushSubscription::factory()->create(['platform' => 'ios', 'locale' => 'en', 'gone_at' => $now]);
    foreach ([['push', 'result', 'shown'], ['push', 'result', 'shown'], ['push', 'result', 'accepted'], ['push', 'result', 'allowed'], ['install', 'visit', 'shown'], ['install', 'visit', 'how_to'], ['push', 'votes', 'shown']] as [$offer, $moment, $step]) {
        PushAsk::query()->create(['occurred_at' => $now->subDay(), 'offer' => $offer, 'moment' => $moment, 'step' => $step, 'platform' => 'android', 'browser' => 'chrome']);
    }
    PushAsk::query()->create(['occurred_at' => $now->subDays(40), 'offer' => 'push', 'moment' => 'result', 'step' => 'shown', 'platform' => 'android', 'browser' => 'chrome']);
    PushDelivery::factory()->create(['subscription_id' => $phone->id, 'kind' => PushKind::Rematch, 'status' => PushDeliveryStatus::Sent, 'shown_at' => $now, 'opened_at' => $now]);
    PushDelivery::factory()->create(['subscription_id' => $phone->id, 'kind' => PushKind::Rematch, 'status' => PushDeliveryStatus::Sent, 'shown_at' => $now]);
    PushDelivery::factory()->create(['subscription_id' => $phone->id, 'kind' => PushKind::Rematch, 'status' => PushDeliveryStatus::Cancelled]);
    // Opened before its sending was written back: counted as opened, outside the open rate until it is Sent.
    PushDelivery::factory()->create(['subscription_id' => $phone->id, 'kind' => PushKind::Rematch, 'status' => PushDeliveryStatus::Sending, 'shown_at' => $now, 'opened_at' => $now]);
    PushDelivery::factory()->create(['subscription_id' => $phone->id, 'kind' => PushKind::Test, 'status' => PushDeliveryStatus::Sent]);
    AppOpen::query()->insert([
        ['day' => $now->toDateString(), 'owner_key' => 'b:one', 'platform' => 'ios', 'created_at' => $now],
        ['day' => $now->subDay()->toDateString(), 'owner_key' => 'b:one', 'platform' => 'ios', 'created_at' => $now],
    ]);
    $stats = app(PushStatsQuery::class);
    $since = $now->subDays(30);

    expect($stats->subscribers())->toMatchArray(['total' => 2, 'members' => 1, 'inApp' => 1, 'platforms' => ['android' => 1, 'ios' => 1]])
        ->and($stats->asks($since)['push']['result'])->toEqualCanonicalizing(['accepted' => 1, 'allowed' => 1, 'shown' => 2])
        ->and($stats->asks($since)['install']['visit']['shown'])->toBe(1)
        ->and($stats->pushes($since))->toBe(['rematch' => ['queued' => 4, 'waiting' => 1, 'sent' => 2, 'shown' => 3, 'opened' => 2, 'openedSent' => 1, 'dropped' => 1]])
        ->and($stats->appOpens($since))->toBe(['ios' => ['opens' => 2, 'people' => 1]])
        // The last day is today's alone: an open is kept by its day.
        ->and($stats->appOpens($now->subDay()))->toBe(['ios' => ['opens' => 1, 'people' => 1]]);

    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(PushNotificationsPage::class, ['tab' => 'stats'])
        ->assertSeeHtml('data-testid="push-stats"')
        ->assertSee('33% of those shown said yes')
        ->assertSee('100% of Notify me then allowed by the browser')
        // Safari's yes is Show me how.
        ->assertSeeInOrder(['data-testid="push-stats-install"', '100% of those shown said yes'], false)
        ->assertDontSee('quiet mode')
        // One of the two Sent rematches opened: 50%, never the 100% the opened Sending one would make.
        ->assertSeeInOrder(['data-testid="push-stats-pushes"', '50%'], false)
        ->assertSeeHtml('data-testid="push-stats-pushes"')
        ->set('statsDays', 7)
        ->assertSee('The last 7 days')
        ->set('statsDays', 12)
        ->assertSee('The last 30 days');
});
