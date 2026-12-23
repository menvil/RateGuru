<?php

use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Queries\Notifications\BellNoticesQuery;
use App\Support\Auth\SessionGeneration;
use App\Support\LiveUpdates\LiveUpdateKeys;
use App\Support\LiveUpdates\LiveUpdates;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * What a page connects with (docs/architecture/live-updates.md): the settings it names, who may listen to what, and
 * the keys the site and the host's installer each derive by themselves.
 */

/** The settings the page names, or null where it names none. */
function liveSettingsOf(string $html): ?array
{
    return preg_match('/<meta name="rg-live-updates" content="([^"]*)">/', $html, $found) === 1
        ? json_decode(html_entity_decode($found[1]), true, flags: JSON_THROW_ON_ERROR)
        : null;
}

it('derives the same keys as the installer of the service', function (string $appKey) {
    $installer = new Process([PHP_BINARY, base_path('infrastructure/live-updates/host/render-sites.php'), '18090']);
    $installer->setInput("850\texample.test\t{$appKey}\n");
    $installer->mustRun();
    $site = json_decode($installer->getOutput(), true)['sites'][0];

    $keys = LiveUpdateKeys::of($appKey);
    expect([$keys->key, $keys->key, $keys->secret])->toBe([$site['id'], $site['key'], $site['secret']])
        ->and($keys->secret)->not->toContain($keys->key);
})->with(['base64:MTIzNDU2Nzg5MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTI=', 'a key as plain words']);

it('publishes where the host keeps the service', function () {
    $service = json_decode((string) file_get_contents(base_path('infrastructure/config/live-updates.json')), true);

    expect(config('live_updates.port'))->toBe($service['port'])
        ->and((string) file_get_contents(base_path('infrastructure/config/nginx/rateguru-staging')))->toContain('location ^~ '.config('live_updates.path').'/app/');
});

it('gives a signed-in member’s page what it connects with, only while live updates are on', function () {
    $member = User::factory()->create();

    expect(liveSettingsOf(actingAs($member)->get(route('feed'))->getContent()))->toBeNull();

    allowLiveUpdates();
    $settings = liveSettingsOf(actingAs($member)->get(route('feed'))->getContent());
    expect($settings)->toBe([
        'key' => LiveUpdateKeys::of(config('app.key'))->key,
        'path' => '/live',
        'address' => null,
        'channel' => app(LiveUpdates::class)->channelOf($member),
        'authorize' => '/live/authorize',
        'unread' => '/live/unread',
        'late_after' => 10,
        'check_every' => 30,
        'look_every' => 300,
        'answer_within' => 10,
        'leave_after' => 300,
        'spread' => 15,
        'again_after' => 300,
    ]);

    auth()->logout();
    expect(liveSettingsOf(get(route('feed'))->getContent()))->toBeNull();
});

it('lets a member listen to their own channel and no other, and tells them the count', function () {
    $this->freezeSecond();
    allowLiveUpdates();
    $member = User::factory()->create();
    $other = User::factory()->create();
    $member->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'told', 'data' => ['message' => 'Hello']]);
    // The administration's own work is never the site's bell's.
    $member->notifications()->create(['id' => (string) Str::uuid(), 'type' => SiteTextReviewNotice::class, 'data' => []]);

    $ask = fn (string $channel, string $socket = '1234.5678') => postJson('/live/authorize', ['channel_name' => $channel, 'socket_id' => $socket]);
    $channel = app(LiveUpdates::class)->channelOf(...);
    $own = 'private-'.$channel($member);

    $ask($own)->assertUnauthorized();

    actingAs($member);
    $keys = LiveUpdateKeys::of(config('app.key'));
    $ask($own)->assertOk()->assertExactJson([
        'auth' => $keys->key.':'.hash_hmac('sha256', "1234.5678:{$own}", $keys->secret),
    ]);

    $ask('private-'.$channel($other))->assertForbidden();
    $ask('private-members.'.$member->id)->assertForbidden();
    $ask($own.'0')->assertForbidden();
    $ask('private-elsewhere')->assertForbidden();
    // Only a private channel asks, by its own name, for the connection it has.
    $ask($channel($member))->assertUnprocessable();
    $ask('presence-'.$channel($member))->assertUnprocessable();
    $ask($own, 'not a socket')->assertUnprocessable();

    // Whose count it is, too: another account may have signed in since the page was opened.
    getJson('/live/unread')->assertOk()->assertExactJson(['unread' => 1, 'newest' => BellNoticesQuery::stampOfAll($member->notifications()->where('type', 'told')->get()), 'at' => (int) now()->getPreciseTimestamp(), 'channel' => $channel($member)]);

    // Once the account's earlier sessions are ended, the channel they knew is nobody's.
    $member->forceFill(['session_generation' => SessionGeneration::next()])->save();
    expect($channel($member))->not->toBe(Str::after($own, 'private-'));
    actingAs($member->refresh())->withSession([SessionGeneration::SESSION_KEY => $member->session_generation]);
    $ask($own)->assertForbidden();
});

it('answers nobody while live updates are off, nor someone signed out', function () {
    $member = User::factory()->create();
    getJson('/live/unread')->assertUnauthorized();

    actingAs($member);
    getJson('/live/unread')->assertNotFound();
    postJson('/live/authorize', ['channel_name' => 'private-members.'.$member->id, 'socket_id' => '1.2'])->assertNotFound();
});

it('counts a page’s own questions for no visit of the member, nor for their coming back', function () {
    allowLiveUpdates();
    $member = User::factory()->create(['last_seen_at' => null]);

    actingAs($member);
    getJson('/live/unread')->assertOk()->assertSessionMissing('traffic.return_checked_on');
    postJson('/live/authorize', ['channel_name' => 'private-'.app(LiveUpdates::class)->channelOf($member), 'socket_id' => '1.2'])
        ->assertOk()->assertSessionMissing('traffic.return_checked_on');
    expect($member->refresh()->last_seen_at)->toBeNull();

    get(route('feed'))->assertOk()->assertSessionHas('traffic.return_checked_on');
    expect($member->refresh()->last_seen_at)->not->toBeNull();
});
