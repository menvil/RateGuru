<?php

use App\Actions\Profile\UpdateUserIdentityAction;
use App\Enums\UserStatus;
use App\Exceptions\Profile\ProfileEmailChangedMeanwhileException;
use App\Models\User;
use App\Notifications\EmailAddressChangedNotification;
use App\Support\Auth\RecentConfirmation;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'username' => 'test_user',
            'email' => 'test@example.com',
            'current_password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test_user', $user->username);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
});

test('changing the email takes the account\'s password, and only the email does', function () {
    $user = User::factory()->create(['email' => 'kept@example.com', 'username' => 'kept_user']);

    // A session left open somewhere cannot move the account to another mailbox.
    foreach ([[], ['current_password' => 'not-the-password']] as $given) {
        $this->actingAs($user)
            ->patch('/profile', ['name' => 'Kept', 'username' => 'kept_user', 'email' => 'taken-over@example.com', ...$given])
            ->assertSessionHasErrors('current_password');

        expect($user->fresh()->email)->toBe('kept@example.com');
    }

    // The name and the username alone need no password.
    $this->actingAs($user)
        ->patch('/profile', ['name' => 'Renamed', 'username' => 'kept_user', 'email' => 'kept@example.com'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->name)->toBe('Renamed');
});

test('an account with no password yet changes its email without one, once it has confirmed it holds the account', function () {
    $user = User::factory()->create(['email' => 'social@example.com', 'username' => 'social_user', 'password' => null]);

    $this->actingAs($user)
        ->withSession(recentlyConfirmedSession())
        ->patch('/profile', ['name' => 'Social', 'username' => 'social_user', 'email' => 'moved@example.com'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('moved@example.com');
});

test('an account with no password is sent to confirm it holds the account before its email changes, and back after', function () {
    $user = User::factory()->create(['email' => 'social@example.com', 'username' => 'social_user', 'password' => null]);

    $this->actingAs($user)
        ->patch('/profile', ['name' => 'Social', 'username' => 'social_user', 'email' => 'moved@example.com'])
        ->assertRedirect(route('password.confirm'));

    expect($user->fresh()->email)->toBe('social@example.com')
        ->and(session('url.intended'))->toBe(route('profile.edit', absolute: false));
});

test('an account with no password changes its name without confirming anything', function () {
    $user = User::factory()->create(['email' => 'social@example.com', 'username' => 'social_user', 'password' => null]);

    $this->actingAs($user)
        ->patch('/profile', ['name' => 'Renamed', 'username' => 'social_user', 'email' => 'social@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    expect($user->fresh()->name)->toBe('Renamed');
});

test('a confirmation older than fifteen minutes no longer moves the email', function () {
    $user = User::factory()->create(['email' => 'social@example.com', 'username' => 'social_user', 'password' => null]);

    $this->actingAs($user)
        ->withSession(recentlyConfirmedSession())
        ->travel(15)->minutes();

    $this->patch('/profile', ['name' => 'Social', 'username' => 'social_user', 'email' => 'moved@example.com'])
        ->assertRedirect(route('password.confirm'));

    expect($user->fresh()->email)->toBe('social@example.com');
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create([
        'username' => 'test_user',
    ]);

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'username' => $user->username,
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
});

it('requires a canonical lowercase username', function (string $username) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'username' => $username,
            'email' => $user->email,
        ])
        ->assertSessionHasErrors('username');
})->with([
    'uppercase characters' => 'Test_User',
    'hyphens' => 'test-user',
]);

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete('/profile', [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest();

    // Account deletion tombstones the row instead of deleting it: the user
    // is anonymized and permanently disabled, never physically removed.
    $fresh = $user->fresh();
    expect($fresh)->not->toBeNull();
    expect($fresh->status)->toBe(UserStatus::Deleted);
    expect($fresh->anonymized_at)->not->toBeNull();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->delete('/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/profile');

    // The rejected attempt leaves the account fully alive — not merely
    // present, but in its original lifecycle state with no tombstone marks.
    $fresh = $user->fresh();
    expect($fresh)->not->toBeNull();
    expect($fresh->status)->toBe(UserStatus::Active);
    expect($fresh->anonymized_at)->toBeNull();
});

test('limits how often one account can try to delete itself in a minute', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $n) {
        $this->actingAs($user)->from('/profile')->delete('/profile', ['password' => "wrong-password-{$n}"]);
    }

    $this->actingAs($user)
        ->from('/profile')
        ->delete('/profile', ['password' => 'password'])
        ->assertTooManyRequests();

    expect($user->fresh()->status)->toBe(UserStatus::Active);
});

test('a sanctioned account that may not edit its profile is told why, not shown an error page', function () {
    $user = User::factory()->limited()->create(['name' => 'Original', 'username' => 'original_name']);

    $this->actingAs($user)
        ->patch('/profile', [
            'name' => 'Changed',
            'username' => $user->username,
            'email' => $user->email,
        ])
        ->assertRedirect('/profile')
        ->assertSessionHasErrors(['name' => __('ui.account_restriction.limited')]);

    expect($user->fresh()->name)->toBe('Original');
});

test('bounds the password an email change takes, as the other password checks are', function () {
    $user = User::factory()->create(['email' => 'kept@example.com', 'username' => 'kept_user']);

    $this->actingAs($user)
        ->patch('/profile', ['name' => 'Kept', 'username' => 'kept_user', 'email' => 'moved@example.com', 'current_password' => str_repeat('a', 256)])
        ->assertSessionHasErrors(['current_password' => __('validation.max.string', ['attribute' => 'current password', 'max' => 255])]);

    expect($user->fresh()->email)->toBe('kept@example.com');
});

test('limits how often one account can update its profile in a minute', function () {
    $user = User::factory()->create(['username' => 'kept_user']);

    foreach (range(1, 6) as $n) {
        $this->actingAs($user)->patch('/profile', ['name' => "Name {$n}", 'username' => 'kept_user', 'email' => $user->email]);
    }

    $this->actingAs($user)
        ->patch('/profile', ['name' => 'Name 7', 'username' => 'kept_user', 'email' => $user->email])
        ->assertTooManyRequests();
});

test('a profile form drawn before the address moved in another tab is refused as such, and puts nothing back', function (bool $hasPassword) {
    $user = User::factory()->create(['email' => 'first@example.com', 'username' => 'kept_user', 'name' => 'Kept', ...($hasPassword ? [] : ['password' => null])]);
    // The form is drawn now, with the address it shows.
    $this->actingAs($user)->get('/profile')->assertOk()->assertSee('name="drawn_email" value="first@example.com"', false);
    // Another tab moves the address, confirming it is them.
    $user->forceFill(['email' => 'moved@example.com'])->save();

    // The old tab renames the account, its address field still showing the old address.
    $this->actingAs($user->fresh())
        ->withSession([RecentConfirmation::SESSION_KEY => now()->getTimestamp()])
        ->from('/profile')
        ->patch('/profile', ['name' => 'Renamed', 'username' => 'kept_user', 'email' => 'first@example.com', 'drawn_email' => 'first@example.com'])
        ->assertRedirect('/profile')
        ->assertSessionHasErrors(['email' => __('profile.information.email_changed_meanwhile')])
        ->assertSessionDoesntHaveErrors('current_password');

    expect($user->fresh())->email->toBe('moved@example.com')->name->toBe('Kept');
})->with(['an account with a password' => true, 'an account without one' => false]);

test('tells the replaced address of the change even when the new address\'s confirmation link fails to go', function () {
    $user = User::factory()->create(['email' => 'first@example.com', 'username' => 'kept_user', 'password' => null]);
    $told = [];
    Event::listen(NotificationSending::class, function (NotificationSending $event): void {
        if (! $event->notification instanceof EmailAddressChangedNotification) {
            throw new RuntimeException('The queue is down.');
        }
    });
    Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$told): void {
        $told[] = $event->notification::class;
    });

    expect(fn () => app(UpdateUserIdentityAction::class)->execute($user, ['name' => 'Kept', 'username' => 'kept_user', 'email' => 'second@example.com']))
        ->toThrow(RuntimeException::class, 'The queue is down.');

    expect($told)->toBe([EmailAddressChangedNotification::class])
        ->and($user->fresh()->email)->toBe('second@example.com');
});

test('a form drawn before the address moved in another session puts nothing back, and says so', function () {
    $user = User::factory()->create(['email' => 'first@example.com', 'username' => 'kept_user', 'password' => null]);
    $stale = $user->fresh();
    // Another session moves the address after this form was drawn.
    $user->forceFill(['email' => 'moved@example.com'])->save();

    expect(fn () => app(UpdateUserIdentityAction::class)->execute($stale, ['name' => 'Renamed', 'username' => 'kept_user', 'email' => 'first@example.com'], drawnFromEmail: 'first@example.com'))
        ->toThrow(ProfileEmailChangedMeanwhileException::class);

    expect($user->fresh())->email->toBe('moved@example.com')->name->not->toBe('Renamed');
});
