<?php

use App\Models\User;
use App\Support\LiveUpdates\LiveUpdateKeys;
use App\Support\LiveUpdates\LiveUpdatesProbe;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

use function Pest\Laravel\actingAs;

/*
 * The bell told of a notice as it happens (docs/architecture/live-updates.md), by the host's own service: Laravel
 * Reverb as infrastructure/live-updates installs it, started here with this site as its only one.
 */

const LIVE_BADGE = '[data-testid="notification-unread-count"]';

final class NoticeWhileThePageIsOpen extends Notification
{
    public function __construct(private readonly string $says) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['message' => $this->says, 'url' => '/'];
    }
}

/** A notice of this member's, and the end of the work that sent it. */
function noticeArrives(User $member, string $says): void
{
    $member->notify(new NoticeWhileThePageIsOpen($says));
    app(DeferredCallbackCollection::class)->invoke();
}

function startLiveService(int $port, string $scratch, int $connections = 10): Process
{
    $keys = LiveUpdateKeys::of(config('app.key'));
    File::ensureDirectoryExists("{$scratch}/state/cache");
    file_put_contents("{$scratch}/sites.json", json_encode(['port' => $port, 'sites' => [
        ['id' => $keys->key, 'key' => $keys->key, 'secret' => $keys->secret, 'hostnames' => ['127.0.0.1', 'localhost'], 'connections' => $connections],
    ]]));

    $service = new Process([PHP_BINARY, '-d', 'pcre.jit=0', 'artisan', 'reverb:start'], base_path('infrastructure/live-updates'), [
        'LIVE_UPDATES_SITES' => "{$scratch}/sites.json",
        'LIVE_UPDATES_STATE' => "{$scratch}/state",
    ], timeout: null);
    $service->start();

    eventually(function () use ($service, $port): void {
        $answers = @fsockopen('127.0.0.1', $port, timeout: 0.2);
        expect(is_resource($answers))->toBeTrue('the live-updates service did not start: '.$service->getOutput().$service->getErrorOutput());
        fclose($answers);
    }, 15.0);

    return $service;
}

/** A page of the member's, open, its bell showing this many. */
function openPageWithBell(string $url, int $unread = 0): mixed
{
    $page = visit($url);
    waitForScript($page, "document.querySelector('".LIVE_BADGE."')?.textContent", (string) $unread);

    return $page;
}

/**
 * Counts, from now on, the page's own questions for the count, as each is asked: the browser lists a request once it is
 * answered, which may be long after. The expression that reads the number.
 */
function countChecks(mixed $page): string
{
    $page->script(<<<'JS'
        () => {
            const send = window.fetch;
            window.checksAsked = 0;
            window.fetch = (address, ...rest) => {
                window.checksAsked += String(address).endsWith('/live/unread') ? 1 : 0;

                return send(address, ...rest);
            };
        }
        JS);

    return 'window.checksAsked';
}

/** Counts, from now on, what the page opens or sends that starts with this. The expression that reads the number. */
function countOf(mixed $page, string $what, string $address): string
{
    $page->script("() => {
        const real = window.{$what};
        window.counted = { ...window.counted, {$what}: 0 };
        window.{$what} = new Proxy(real, {
            construct: (target, args) => (window.counted.{$what} += String(args[0]).includes('{$address}') ? 1 : 0, new target(...args)),
            apply: (target, self, args) => (window.counted.{$what} += String(args[0]?.url ?? args[0]).includes('{$address}') ? 1 : 0, target.apply(window, args)),
        });
    }");

    return "window.counted.{$what}";
}

/** Waits until this many of the site's pages are connected, by the service's own count. */
function waitForConnections(int $connections): void
{
    eventually(fn () => expect(app(LiveUpdatesProbe::class)->read()->connections)->toBe($connections), 20.0);
}

/**
 * Waits until the page is told of notices: let into its channel, and answered about what happened until then. The
 * service counts it as connected a moment before the page hears of it and asks, so its count alone is too early for
 * whoever counts what the page asks.
 */
function waitUntilTold(mixed $page): void
{
    waitForScript($page, <<<'JS'
        (() => {
            const answered = performance.getEntriesByType('resource');
            const letIn = answered.findLast((entry) => entry.name.endsWith('/live/authorize'));

            return letIn !== undefined && answered.some((entry) => entry.name.endsWith('/live/unread') && entry.startTime >= letIn.responseEnd);
        })()
        JS, timeoutSeconds: 20.0);
}

beforeEach(function () {
    if (! is_file(base_path('infrastructure/live-updates/vendor/autoload.php'))) {
        expect(getenv('CI'))->toBeFalse('CI installs infrastructure/live-updates before the Browser suite');
        $this->markTestSkipped('composer install --working-dir=infrastructure/live-updates first');
    }

    $free = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) Str::afterLast(stream_socket_get_name($free, false), ':');
    fclose($free);

    $this->scratch = sys_get_temp_dir().'/live-bell-'.Str::random(8);
    config([
        'live_updates.port' => $this->port,
        'live_updates.address' => "http://127.0.0.1:{$this->port}",
        'live_updates.pause_after_failure' => 1,
        'live_updates.page' => ['late_after' => 1, 'check_every' => 1, 'look_every' => 600, 'answer_within' => 10, 'leave_after' => 1, 'spread' => 1, 'again_after' => 600],
    ]);
    allowLiveUpdates();
    $this->member = User::factory()->create();
    actingAs($this->member);
});

afterEach(function () {
    ($this->service ?? null)?->stop(1);
    File::deleteDirectory($this->scratch ?? '/nonexistent');
});

it('shows a new notice on the bell, and in its open list, on every page the member has open', function () {
    $this->service = startLiveService($this->port, $this->scratch);
    $one = openPageWithBell(route('feed'));
    $two = openPageWithBell(route('profile.edit'));
    waitForConnections(2);
    $one->assertScript("document.querySelector('".LIVE_BADGE."').checkVisibility()", false);

    noticeArrives($this->member, 'Somebody liked it');
    foreach ([$one, $two] as $page) {
        waitForScript($page, "document.querySelector('".LIVE_BADGE."').checkVisibility() && document.querySelector('".LIVE_BADGE."').textContent", '1');
    }

    // The list, while it is read, follows by itself.
    $one->click('[data-testid="notification-bell"] > button');
    waitForScript($one, "document.querySelectorAll('[data-testid=\"notification-item\"]').length", 1);
    noticeArrives($this->member, 'Somebody wrote back');
    waitForScript($one, "document.querySelector('[data-testid=\"notifications-dropdown\"]').innerText.includes('Somebody wrote back')");

    // Read on one page, it is read on the other.
    $one->click('[data-testid="notification-item"]:first-child [data-testid="mark-notification-read"]');
    foreach ([$one, $two] as $page) {
        waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');
    }

    $two->assertNoJavaScriptErrors();
});

it('keeps its one connection from page to page, and lets it go once nobody looks', function () {
    $this->service = startLiveService($this->port, $this->scratch);
    $page = openPageWithBell(route('feed'));
    waitForConnections(1);
    $opened = countOf($page, 'WebSocket', '/app/');

    $page->script("Livewire.navigate('".route('profile.edit')."')");
    waitForScript($page, "location.pathname === '".parse_url(route('profile.edit'), PHP_URL_PATH)."' && document.querySelector('".LIVE_BADGE."') !== null");
    waitForConnections(1);
    noticeArrives($this->member, 'On the second page');
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');
    $page->assertScript($opened, 0);

    // Back: the page as it was left, with the count of now.
    $page->script('history.back()');
    waitForScript($page, "location.pathname === '/' && document.querySelector('".LIVE_BADGE."')?.checkVisibility() && document.querySelector('".LIVE_BADGE."').textContent", '1');

    $look = fn (bool $away) => $page->script("Object.defineProperty(document, 'hidden', { configurable: true, get: () => ".($away ? 'true' : 'false').' }); document.dispatchEvent(new Event(\'visibilitychange\'))');
    $look(away: true);
    waitForConnections(0);
    noticeArrives($this->member, 'While nobody looked');
    $page->assertScript("document.querySelector('".LIVE_BADGE."').textContent", '1');

    $look(away: false);
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '2');
    waitForConnections(1);
});

it('knows a notice that came while the next page was on its way', function () {
    $this->service = startLiveService($this->port, $this->scratch);
    $page = openPageWithBell(route('feed'));
    waitForConnections(1);
    $path = parse_url(route('profile.edit'), PHP_URL_PATH);

    // The next page is drawn, its count with it, and held back on its way.
    $page->script("() => {
        const send = window.fetch;
        window.fetch = async (address, ...rest) => {
            const answer = await send(address, ...rest);
            if (String(address?.url ?? address).endsWith('{$path}')) {
                await new Promise((arrive) => { window.pageArrives = arrive; });
            }

            return answer;
        };
        Livewire.navigate('".route('profile.edit')."');
    }");
    waitForScript($page, "typeof window.pageArrives === 'function'");
    noticeArrives($this->member, 'Meanwhile');
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');

    $page->script('window.pageArrives()');
    waitForScript($page, "location.pathname === '{$path}' && document.querySelector('".LIVE_BADGE."')?.textContent", '1');
});

it('lists what is new on a page brought back as it was left, though the number is the same', function () {
    $this->service = startLiveService($this->port, $this->scratch);
    noticeArrives($this->member, 'The first one');
    $page = openPageWithBell(route('feed'), unread: 1);
    waitForConnections(1);
    $listed = "document.querySelector('[data-testid=\"notifications-dropdown\"]').innerText";
    $page->click('[data-testid="notification-bell"] > button');
    waitForScript($page, "{$listed}.includes('The first one')");

    $page->script("Livewire.navigate('".route('profile.edit')."')");
    waitForScript($page, "location.pathname === '".parse_url(route('profile.edit'), PHP_URL_PATH)."' && document.querySelector('".LIVE_BADGE."') !== null");

    // Read elsewhere, and another one arrived.
    $this->member->unreadNotifications()->update(['read_at' => now()]);
    noticeArrives($this->member, 'The other one');
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');

    $page->script('history.back()');
    waitForScript($page, "location.pathname === '/' && document.querySelector('".LIVE_BADGE."')?.checkVisibility() && {$listed} !== undefined");
    $page->script("Alpine.\$data(document.querySelector('[data-testid=\"notification-bell\"]')).open || document.querySelector('[data-testid=\"notification-bell\"] > button').click()");
    waitForScript($page, "{$listed}.includes('The other one')");
});

it('asks at a time of its own after a service that stopped left every page at once', function () {
    config(['live_updates.page.spread' => 600]);
    $this->service = startLiveService($this->port, $this->scratch);
    $page = openPageWithBell(route('feed'));
    waitUntilTold($page);
    $asked = countChecks($page);
    $page->script('Math.random = () => 0.5');

    $this->service->stop(1);
    proveNothingHappensFor($page, 2.5, 'a check of the count as soon as the service is given up, a second after it stopped');
    $page->assertScript($asked, 0);
});

it('asks the site by itself while the service is down, and is told again once it is back', function () {
    $page = openPageWithBell(route('feed'));
    $asked = countChecks($page);

    noticeArrives($this->member, 'With no service at all');
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');

    $this->service = startLiveService($this->port, $this->scratch);
    waitUntilTold($page);
    noticeArrives($this->member, 'Told as it happens');
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '2');

    // Connected, it asks nothing more: twice the time between two of its checks would show one.
    $before = $page->script($asked);
    expect($before)->toBeGreaterThan(0);
    proveNothingHappensFor($page, 2.0, 'a connected page checking the count by itself');
    expect($page->script($asked))->toBe($before);

    // The service restarts under an open page.
    $this->service->stop(1);
    noticeArrives($this->member, 'Between the two');
    $this->service = startLiveService($this->port, $this->scratch);
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '3');
    waitForConnections(1);
});

it('makes sure now and then of what it was not told, though it is connected', function () {
    config(['live_updates.page.look_every' => 1]);
    $this->service = startLiveService($this->port, $this->scratch);
    $page = openPageWithBell(route('feed'));
    waitForConnections(1);

    $page->click('[data-testid="notification-bell"] > button');
    waitForScript($page, "document.querySelector('[data-testid=\"notifications-loading\"]') === null");
    $page->click('[data-testid="notification-bell"] > button');

    // Nothing is told of it, as after a message that did not go.
    $this->member->notify(new NoticeWhileThePageIsOpen('Told to nobody'));
    waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');

    // One read elsewhere and another arrived: the same number, and another list when it is opened next.
    $this->member->unreadNotifications()->update(['read_at' => now()]);
    $this->member->notify(new NoticeWhileThePageIsOpen('The other one'));
    $asked = countChecks($page);
    $before = $page->script($asked);
    waitForScript($page, "{$asked} > {$before} + 1");
    $page->click('[data-testid="notification-bell"] > button');
    waitForScript($page, "document.querySelector('[data-testid=\"notifications-dropdown\"]').innerText.includes('The other one')");

    // The same while the list is being read.
    $this->member->unreadNotifications()->update(['read_at' => now()]);
    $this->member->notify(new NoticeWhileThePageIsOpen('And one more'));
    waitForScript($page, "document.querySelector('[data-testid=\"notifications-dropdown\"]').innerText.includes('And one more')");
    $page->assertScript("document.querySelector('".LIVE_BADGE."').textContent", '1');

    // Without news the open list is let be, whoever has left it open: drawing it would count as their visit.
    $drawn = countOf($page, 'fetch', '/update');
    $before = $page->script($asked);
    waitForScript($page, "{$asked} > {$before} + 2");
    $page->assertScript($drawn, 0);
    expect(app(LiveUpdatesProbe::class)->read()->connections)->toBe(1);
});

it('draws the open list again though the first try failed', function () {
    config(['live_updates.page.look_every' => 1]);
    $this->service = startLiveService($this->port, $this->scratch);
    $this->member->notify(new NoticeWhileThePageIsOpen('The older one'));
    $older = $this->member->notifications()->sole();
    $older->forceFill(['created_at' => now()->subHour()])->save();
    $this->member->notify(new NoticeWhileThePageIsOpen('The newer one'));
    $page = openPageWithBell(route('feed'), unread: 2);
    // Watched from before the list is first drawn: a drawing already on its way when the notice is read is lost too, or
    // it would show the reading and leave nothing to draw again.
    $page->script(<<<'JS'
        () => {
            const send = window.fetch;
            window.fetch = async (address, ...rest) => {
                const answer = await send(address, ...rest);
                const asked = String(rest[0]?.body);
                if (window.loses && asked.includes('notification-bell')) {
                    // The last one lost is the first the reading brought about: it says the number of now.
                    window.loses = ! asked.includes('"updates":{"unread":1}');
                    throw new TypeError('Failed to fetch');
                }

                return answer;
            };
        }
        JS);
    $unread = "[...document.querySelectorAll('[data-testid=\"notifications-dropdown\"] *')].filter((element) => element.hasAttribute('wire:click.prevent')).length";
    $page->click('[data-testid="notification-bell"] > button');
    waitForScript($page, $unread, 2);

    $page->script('window.loses = true');
    // Read elsewhere.
    $older->markAsRead();
    waitForScript($page, 'window.loses === false');
    waitForScript($page, $unread, 1);
});

it('asks for nothing more once somebody else has signed in on the browser', function () {
    $page = openPageWithBell(route('feed'));
    $asked = countChecks($page);
    waitForScript($page, "{$asked} > 0");

    $other = User::factory()->create();
    noticeArrives($other, 'Of somebody else');
    actingAs($other);
    proveNothingHappensFor($page, 2.5, 'their count on the page of the one before');
    $page->assertScript("document.querySelector('".LIVE_BADGE."').textContent", '0');

    $before = $page->script($asked);
    proveNothingHappensFor($page, 2.0, 'another check, twice as long as between two of them');
    expect($page->script($asked))->toBe($before);
});

it('goes on by its own checks where the service has no room, and connects once it has', function () {
    // Later than its own check is due, as on the site: each new try puts that check off.
    config(['live_updates.page.again_after' => 3]);
    $this->service = startLiveService($this->port, $this->scratch, connections: 1);
    $connected = openPageWithBell(route('feed'));
    waitForConnections(1);

    $turnedAway = openPageWithBell(route('profile.edit'));
    noticeArrives($this->member, 'Told to one, found by the other');
    foreach ([$connected, $turnedAway] as $page) {
        waitForScript($page, "document.querySelector('".LIVE_BADGE."').textContent", '1');
    }
    expect($turnedAway->script("performance.getEntriesByType('resource').some((entry) => entry.name.endsWith('/live/authorize'))"))->toBeFalse()
        ->and(app(LiveUpdatesProbe::class)->read()->connections)->toBe(1);

    // Room is made.
    $connected->script('window.dispatchEvent(new Event("pagehide"))');
    waitForScript($turnedAway, "performance.getEntriesByType('resource').some((entry) => entry.name.endsWith('/live/authorize'))");
    waitForConnections(1);
});
