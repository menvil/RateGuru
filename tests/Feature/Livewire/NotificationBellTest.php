<?php

use App\Livewire\Notifications\NotificationBell;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Queries\Notifications\BellNoticesQuery;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('can render notification bell for authenticated user', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertStatus(200)
        ->assertSee('data-testid="notification-bell"', false)
        ->assertSee('aria-label="Notifications"', false)
        ->assertSee('data-testid="notification-bell-icon"', false)
        ->assertSee('close-header-user-menu', false)
        ->assertSee('cursor-pointer', false);
});

it('does not render notification bell for guest', function () {
    Livewire::test(NotificationBell::class)
        ->assertDontSee('data-testid="notification-bell"', false);
});

it('shows unread notification count for authenticated user', function () {
    $user = User::factory()->create();

    $user->notify(new TestDatabaseNotification(['message' => 'Unread 1']));
    $user->notify(new TestDatabaseNotification(['message' => 'Unread 2']));

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('data-testid="notification-unread-count"', false)
        ->assertSee('2');
});

it('does not count read notifications', function () {
    $user = User::factory()->create();

    $user->notify(new TestDatabaseNotification(['message' => 'Unread']));
    $user->notify(new TestDatabaseNotification(['message' => 'Read']));

    $user->notifications()->latest()->first()->markAsRead();

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('data-testid="notification-unread-count"', false)
        ->assertSee('1');
});

it('does not count other users notifications', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    $user->notify(new TestDatabaseNotification(['message' => 'Own unread']));
    $otherUser->notify(new TestDatabaseNotification(['message' => 'Other unread']));

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('data-testid="notification-unread-count"', false)
        ->assertSee('1');
});

it('hides unread count when user has no unread notifications', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSet('unread', 0)
        // There for a live update to fill, and not shown until then.
        ->assertSeeHtmlInOrder(['data-testid="notification-unread-count"', 'style="display: none;"', '>0</span>']);
});

it('renders notifications dropdown with notification messages', function () {
    $user = User::factory()->create();

    $user->notify(new TestDatabaseNotification([
        'message' => 'Your post was approved',
        'url' => '/posts/1',
    ]));

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('data-testid="notifications-dropdown"', false)
        ->assertSee('Your post was approved');
});

it('renders notifications empty state', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('No notifications yet');
});

it('renders only latest notifications in dropdown', function () {
    $user = User::factory()->create();

    foreach (range(1, 11) as $index) {
        $user->notify(new TestDatabaseNotification([
            'message' => $index === 1 ? 'Old notification' : 'Notification '.$index,
            'url' => '/posts/'.$index,
        ]));
    }

    $user->notifications()->get()->each(function ($notification): void {
        $index = $notification->data['message'] === 'Old notification'
            ? 1
            : (int) str_replace('Notification ', '', $notification->data['message']);

        $notification->forceFill(['created_at' => now()->addSeconds($index)])->save();
    });

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('Notification 11')
        ->assertDontSee('Old notification');
});

it('marks notification as read', function () {
    $user = User::factory()->create();

    $user->notify(new TestDatabaseNotification([
        'message' => 'Unread notification',
    ]));

    $notification = $user->notifications()->first();

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSee('data-testid="mark-notification-read"', false)
        ->assertSee('cursor-pointer', false)
        ->assertDontSeeHtml('style="display: none;"')
        ->call('markAsRead', $notification->id)
        ->assertSet('unread', 0)
        ->assertSeeHtml('style="display: none;"');

    expect($notification->fresh()->read_at)->not->toBeNull();
});

it('does not mark another users notification as read', function () {
    $owner = User::factory()->create();
    $attacker = User::factory()->create();

    $owner->notify(new TestDatabaseNotification([
        'message' => 'Private notification',
    ]));

    $notification = $owner->notifications()->first();

    Livewire::actingAs($attacker)
        ->test(NotificationBell::class)
        ->call('markAsRead', $notification->id);

    expect($notification->fresh()->read_at)->toBeNull();
});

it('ignores missing notification id when marking as read', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->call('markAsRead', 'missing-notification-id')
        ->assertStatus(200);
});

it('lists every unread notification before read ones, so each the badge counts can be marked read', function () {
    $user = User::factory()->create();

    foreach (range(1, 12) as $i) {
        $user->notify(new TestDatabaseNotification(['message' => "Unread {$i}"]));
    }

    // Newer than all of the unread ones, and already read.
    $this->travel(1)->minutes();
    foreach (range(1, 3) as $i) {
        $user->notify(new TestDatabaseNotification(['message' => "Read {$i}"]));
    }
    $user->notifications()->where('data->message', 'like', 'Read %')->update(['read_at' => now()]);

    $bell = Livewire::actingAs($user)->test(NotificationBell::class);

    while ($bell->get('unread') > 0) {
        $listed = $bell->get('notifications')->whereNull('read_at');
        expect($listed)->not->toBeEmpty('an unread notification the badge counts is out of reach');

        foreach ($listed as $notification) {
            $bell->call('markAsRead', $notification->id);
        }

        $bell = Livewire::actingAs($user)->test(NotificationBell::class);
    }

    expect($user->unreadNotifications()->count())->toBe(0);
});

it('shows the same notifications on every render when many share a moment', function () {
    $this->freezeTime();
    $user = User::factory()->create();

    foreach (range(1, 12) as $i) {
        $user->notify(new TestDatabaseNotification(['message' => "Unread {$i}"]));
    }

    $shown = Livewire::actingAs($user)->test(NotificationBell::class)->get('notifications')->pluck('id')->all();

    // The ten with the highest ids, highest first: the tie in time broken by id.
    expect($shown)->toBe($user->notifications()->reorder()->orderByDesc('id')->limit(10)->pluck('id')->all());
});

it('marks every unread notification as read at once, those past the listed ones among them, and nobody else\'s', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, 12) as $i) {
        $user->notify(new TestDatabaseNotification(['message' => "Unread {$i}"]));
    }

    $other->notify(new TestDatabaseNotification(['message' => 'Not theirs']));
    // A notice about the administration's own work is read in the admin panel alone.
    $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => SiteTextReviewNotice::class, 'data' => []]);

    Livewire::actingAs($user)
        ->test(NotificationBell::class)
        ->assertSeeHtml('data-testid="mark-all-notifications-read"')
        ->call('markAllAsRead')
        ->assertSet('unread', 0)
        ->assertDontSeeHtml('data-testid="mark-notification-read"');

    expect($user->unreadNotifications()->pluck('type')->all())->toBe([SiteTextReviewNotice::class])
        ->and($other->unreadNotifications()->count())->toBe(1);
});

it('offers to read all of them only while there is something unread', function () {
    $user = User::factory()->create();
    $user->notify(new TestDatabaseNotification(['message' => 'Read']));
    $user->unreadNotifications->markAsRead();

    $button = function () use ($user): string {
        preg_match('/<button[^>]*data-testid="mark-all-notifications-read"[^>]*>/', str_replace('$wire.unread > 0', '$wire.unread', Livewire::actingAs($user)->test(NotificationBell::class)->html()), $found);

        return $found[0];
    };

    expect($button())->toContain('x-show="$wire.unread"')->toContain('display: none');

    $user->notify(new TestDatabaseNotification(['message' => 'New']));

    expect($button())->toContain('x-show="$wire.unread"')->not->toContain('display: none');
});

it('leaves a notification unread that says more by now than the page showed, and shows what it says', function () {
    $user = User::factory()->create();
    $user->notify(new TestDatabaseNotification(['message' => 'Ann commented']));
    $notice = $user->notifications()->sole();
    $shown = BellNoticesQuery::stamp($notice);
    $bell = Livewire::actingAs($user)->test(NotificationBell::class)
        ->assertSeeHtml("markAsRead('{$notice->id}', '{$shown}')");

    $notice->forceFill(['data' => ['message' => 'Bob and 1 other commented']])->save();

    $bell->call('markAsRead', $notice->id, $shown)->assertSee('Bob and 1 other commented');
    expect($notice->fresh()->read_at)->toBeNull();

    $bell->call('markAsRead', $notice->id, BellNoticesQuery::stamp($notice->fresh()));
    expect($notice->fresh()->read_at)->not->toBeNull();
});

it('reads a notification by opening it, and leads on to where it goes', function () {
    $user = User::factory()->create();
    $user->notify(new TestDatabaseNotification(['message' => 'Look here', 'url' => url('/posts/1').'#comment-7']));
    $notice = $user->notifications()->sole();

    Livewire::actingAs($user)->test(NotificationBell::class)->assertSeeHtml('href="'.route('notifications.open', $notice->id).'"');

    $this->actingAs($user)->get(route('notifications.open', $notice->id))->assertRedirect(url('/posts/1').'#comment-7');
    expect($notice->fresh()->read_at)->not->toBeNull();

    // Read, it leads there by itself.
    Livewire::actingAs($user)->test(NotificationBell::class)->assertSeeHtml('href="'.url('/posts/1').'#comment-7"');
});

it('opens no notification of somebody else, and leads home from one that is gone or leads nowhere', function (Closure $notice) {
    $user = User::factory()->create();
    $id = $notice($user);

    $this->actingAs($user)->get(route('notifications.open', $id))->assertRedirect(route('feed'));
})->with([
    'somebody else\'s' => [function (User $user): string {
        $owner = User::factory()->create();
        $owner->notify(new TestDatabaseNotification(['message' => 'Private', 'url' => url('/posts/1')]));

        return $owner->notifications()->sole()->id;
    }],
    'gone' => [fn (User $user): string => (string) Str::uuid()],
    'leading nowhere' => [function (User $user): string {
        $user->notify(new TestDatabaseNotification(['message' => 'Your video could not be processed', 'url' => '#']));

        return $user->notifications()->sole()->id;
    }],
]);

it('leaves somebody else\'s notification unread when it is opened, and asks a guest to sign in', function () {
    $owner = User::factory()->create();
    $owner->notify(new TestDatabaseNotification(['message' => 'Private', 'url' => url('/posts/1')]));
    $address = route('notifications.open', $owner->notifications()->sole()->id);

    $this->get($address)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get($address);

    expect($owner->unreadNotifications()->count())->toBe(1);
});

it('says "just now" of a notification that has only just come, in the reader\'s language', function (string $locale, string $expected) {
    $this->freezeSecond();
    app()->setLocale($locale);
    $user = User::factory()->create(['locale' => $locale]);
    $user->notify(new TestDatabaseNotification(['message' => 'Your video is ready']));

    Livewire::actingAs($user)->test(NotificationBell::class)->assertSee($expected);
})->with([['en', 'just now'], ['ru', 'только что'], ['cnr', 'upravo sada']]);

it('draws a notification that leads nowhere as words, with no link', function () {
    $user = User::factory()->create();
    $user->notify(new TestDatabaseNotification(['message' => 'Your video could not be processed', 'url' => '#']));

    Livewire::actingAs($user)->test(NotificationBell::class)
        ->assertSee('Your video could not be processed')
        ->assertDontSeeHtml('data-testid="notification-link"');
});

final class TestDatabaseNotification extends Notification
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(private readonly array $data) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
