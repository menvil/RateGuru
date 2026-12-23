<?php

use App\Actions\Engagement\ClaimEngagementMomentAction;
use App\Livewire\Notifications\NotificationBell;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Queries\Notifications\BellNoticesQuery;
use App\Support\Auth\SessionGeneration;
use App\Support\LiveUpdates\LiveUpdateKeys;
use App\Support\LiveUpdates\LiveUpdates;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/*
 * Live updates, the site's side (docs/architecture/live-updates.md): a notice in a member's list is told to the pages
 * they have open, as a bare count and to nobody else, and a service in trouble is never in anyone's way.
 */

final class LiveTestNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['message' => 'Words that stay on the site', 'url' => '/'];
    }
}

/** What waits for the end of the work in hand, as the end of a request, a job or a command runs it. */
function workIsOver(): void
{
    app(DeferredCallbackCollection::class)->invoke();
}

/** @return list<array{channels: list<string>, name: string, data: array<string, mixed>}> */
function toldToPages(ArrayObject $sent): array
{
    return array_map(function (array $exchange): array {
        $body = json_decode((string) $exchange['request']->getBody(), true);

        return ['channels' => $body['channels'] ?? [$body['channel']], 'name' => $body['name'], 'data' => json_decode($body['data'], true)];
    }, $sent->getArrayCopy());
}

beforeEach(function () {
    $this->freezeSecond();
    allowLiveUpdates();
    $this->sent = new ArrayObject;
    $this->member = User::factory()->create();
});

it('tells a member’s pages the new count once the work is over, and nothing of what the notice says', function () {
    liveServiceAnswers($this->sent, new Response(200, body: '{}'));

    $this->member->notify(new LiveTestNotification);
    $this->member->notify(new LiveTestNotification);
    expect($this->sent)->toHaveCount(0);

    workIsOver();

    // Two notices of one piece of work are one message.
    expect(toldToPages($this->sent))->toBe([
        ['channels' => ['private-'.app(LiveUpdates::class)->channelOf($this->member)], 'name' => 'unread-notices', 'data' => ['unread' => 2, 'at' => (int) now()->getPreciseTimestamp(), 'newest' => BellNoticesQuery::stampOfAll(app(BellNoticesQuery::class)->newestUnread($this->member))]],
    ]);

    // To the host's own service, signed with this site's keys.
    $request = $this->sent[0]['request'];
    $keys = LiveUpdateKeys::of(config('app.key'));
    parse_str($request->getUri()->getQuery(), $query);
    expect($request->getUri()->getHost())->toBe('127.0.0.1')
        ->and($request->getUri()->getPort())->toBe(18090)
        ->and($request->getUri()->getPath())->toBe("/apps/{$keys->key}/events")
        ->and($query['auth_key'])->toBe($keys->key)
        ->and($this->sent[0]['options']['timeout'])->toBe(1)
        ->and($this->sent[0]['options']['allow_redirects'])->toBeFalse();
});

it('counts what a transaction kept, not what it took back', function () {
    liveServiceAnswers($this->sent, new Response(200, body: '{}'));

    try {
        DB::transaction(function (): void {
            $this->member->notify(new LiveTestNotification);
            throw new RuntimeException('taken back');
        });
    } catch (RuntimeException) {
    }

    workIsOver();

    expect(toldToPages($this->sent)[0]['data']['unread'])->toBe(0);
});

it('dates a count before it counts, so of two the later one holds whatever happened', function () {
    // Somebody else's notice is written while this one counts.
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'count(*)') && str_contains($query->sql, 'notifications')) {
            $this->travel(5)->seconds();
        }
    });

    $counted = app(BellNoticesQuery::class)->unreadNow($this->member);
    expect($counted['at'])->toBe((int) now()->subSeconds(5)->getPreciseTimestamp());
});

it('tells nothing more to who listened before the account’s sessions were ended', function () {
    liveServiceAnswers($this->sent, new Response(200, body: '{}'), new Response(200, body: '{}'));
    $this->member->notify(new LiveTestNotification);
    workIsOver();

    $this->member->forceFill(['session_generation' => SessionGeneration::next()])->save();
    $this->member->notify(new LiveTestNotification);
    workIsOver();

    [[$before], [$after]] = array_column(toldToPages($this->sent), 'channels');
    expect($after)->not->toBe($before)->toStartWith("private-members.{$this->member->id}.")
        ->not->toContain($this->member->session_generation);
});

it('tells nothing while live updates are off, nor of a notice the site’s bell does not show', function () {
    // Answers for what must not be asked: without one, a message sent would leave no trace here.
    liveServiceAnswers($this->sent, new Response(200, body: '{}'), new Response(200, body: '{}'), new Response(200, body: '{}'));

    $this->member->notify(new class extends Notification
    {
        public function via(object $notifiable): array
        {
            return ['mail'];
        }

        public function toMail(object $notifiable): MailMessage
        {
            return (new MailMessage)->line('A letter is not a notice.');
        }
    });
    event(new NotificationSent($this->member, (new ReflectionClass(SiteTextReviewNotice::class))->newInstanceWithoutConstructor(), 'database'));
    workIsOver();
    expect($this->sent)->toHaveCount(0);

    // Switched off, whether before the notice or while it waited for the end of the work.
    $this->member->notify(new LiveTestNotification);
    allowLiveUpdates(false);
    workIsOver();
    $this->member->notify(new LiveTestNotification);
    workIsOver();
    expect($this->sent)->toHaveCount(0);
});

it('tells the member’s other pages when a notice is read', function () {
    liveServiceAnswers($this->sent, new Response(200, body: '{}'), new Response(200, body: '{}'));
    $this->member->notify(new LiveTestNotification);
    workIsOver();

    Livewire::actingAs($this->member)->test(NotificationBell::class)
        ->assertSet('unread', 1)
        ->call('markAsRead', (string) $this->member->notifications()->sole()->id)
        ->assertSet('unread', 0);
    workIsOver();

    expect(array_column(array_column(toldToPages($this->sent), 'data'), 'unread'))->toBe([1, 0]);

    // A moment that reads its notices says so too; one that had none does not.
    app(ClaimEngagementMomentAction::class)->handle($this->member);
    workIsOver();
    expect($this->sent)->toHaveCount(2);
});

it('lets nothing wait for a service in trouble: one failure, one line of the log, and then a pause', function (mixed $trouble) {
    liveServiceAnswers($this->sent, $trouble, new Response(200, body: '{}'));
    $said = [];
    Log::listen(function ($line) use (&$said): void {
        if ($line->message === 'live_updates.publish_failed') {
            $said[] = $line->context;
        }
    });

    $this->member->notify(new LiveTestNotification);
    workIsOver();
    $this->member->notify(new LiveTestNotification);
    workIsOver();

    expect($this->sent)->toHaveCount(1)->and($said)->toHaveCount(1)
        // The address signs the request in its query, and names the site's key.
        ->and(json_encode($said))->not->toContain('auth_signature')->not->toContain(LiveUpdateKeys::of(config('app.key'))->key)
        ->and($this->member->unreadNotifications()->count())->toBe(2);

    $this->travel(31)->seconds();
    $this->member->notify(new LiveTestNotification);
    workIsOver();
    expect($this->sent)->toHaveCount(2)->and(toldToPages($this->sent)[1]['data']['unread'])->toBe(3);
})->with([
    'nobody answers' => fn () => new ConnectException('cURL error 7: Failed to connect to 127.0.0.1 port 18090 for http://127.0.0.1:18090/apps/'.LiveUpdateKeys::of(config('app.key'))->key.'/events?auth_signature=abc', new Request('POST', '/')),
    'the keys are not the service’s' => fn () => new Response(401, body: 'Authentication signature invalid.'),
]);
