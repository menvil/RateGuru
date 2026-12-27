<?php

use App\Actions\Profile\UpdateUserIdentityAction;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\EmailAddressChangedNotification;
use App\Support\Auth\RecentConfirmation;
use App\Support\Auth\SocialLinkContext;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\Mailer\Exception\TransportException;

/*
 * A session alone does not prove its holder holds the account: one left open
 * or stolen carries the account without its holder. Removing a way to sign
 * in, and moving the account of someone without a password to another
 * mailbox, ask first for proof made in the last fifteen minutes — the
 * password, or for an account without one a sign-in again with a provider
 * connected to it — and a confirmed address the account moves away from is
 * told about it.
 */

beforeEach(function () {
    config()->set('services.google.client_id', 'google-client-id');
    config()->set('services.google.client_secret', 'google-client-secret');
    config()->set('services.facebook.client_id', 'facebook-client-id');
    config()->set('services.facebook.client_secret', 'facebook-client-secret');
});

/** An account made through Google: no password, its Google identity `g-1`. */
function accountMadeThroughGoogle(): User
{
    $user = User::factory()->withoutPassword()->create(['email' => 'ivan@gmail.com', 'username' => 'ivan_g']);
    SocialAccount::factory()->for($user)->google()->create(['provider_user_id' => 'g-1', 'provider_email' => 'ivan@gmail.com']);

    return $user;
}

it('asks to confirm before a way to sign in is removed, and comes back to the card after', function () {
    $user = User::factory()->create();
    SocialAccount::factory()->for($user)->google()->create();

    $this->actingAs($user)
        ->delete(route('profile.connected-accounts.destroy', ['provider' => 'google']))
        ->assertRedirect(route('password.confirm'));

    expect($user->socialAccounts()->count())->toBe(1)
        ->and(session('url.intended'))->toBe(route('profile.edit', absolute: false).'#connected-accounts');

    $this->post(route('password.confirm'), ['password' => 'password'])
        ->assertRedirect(route('profile.edit', absolute: false).'#connected-accounts')
        ->assertSessionHas('toast.message', __('auth.confirm_identity.confirmed'));

    $this->delete(route('profile.connected-accounts.destroy', ['provider' => 'google']))
        ->assertRedirect(connectedAccountsUrl());

    expect($user->socialAccounts()->count())->toBe(0);
});

it('accepts a confirmation for fifteen minutes, and no longer', function () {
    $user = User::factory()->create();
    SocialAccount::factory()->for($user)->google()->create();
    SocialAccount::factory()->for($user)->facebook()->create();

    $this->actingAs($user)->withSession(recentlyConfirmedSession());
    $this->travel(RecentConfirmation::WINDOW_SECONDS - 1)->seconds();

    $this->delete(route('profile.connected-accounts.destroy', ['provider' => 'google']))->assertRedirect(connectedAccountsUrl());

    $this->travel(2)->seconds();

    $this->delete(route('profile.connected-accounts.destroy', ['provider' => 'facebook']))->assertRedirect(route('password.confirm'));

    expect($user->socialAccounts()->pluck('provider')->map->value->all())->toBe(['facebook']);
});

it('asks to confirm before a way to sign in is added, so a session cannot connect its own and confirm with it', function () {
    $user = accountMadeThroughGoogle();

    // Whoever holds the session presses Connect for a Facebook account of their own…
    $this->actingAs($user)
        ->post(route('profile.connected-accounts.store', ['provider' => 'facebook']))
        ->assertRedirect(route('password.confirm'));

    expect(session()->has(SocialLinkContext::SESSION_KEY))->toBeFalse()
        ->and(session('url.intended'))->toBe(route('profile.edit', absolute: false).'#connected-accounts');

    // …and can confirm only with the Google account already connected, which is the holder's.
    $this->post(route('password.confirm.provider', ['provider' => 'facebook']))
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors('provider');

    expect($user->socialAccounts()->pluck('provider')->map->value->all())->toBe(['google'])
        ->and(session()->has(RecentConfirmation::SESSION_KEY))->toBeFalse();
});

it('asks the provider to make its holder prove themselves again', function (string $provider, string $parameter) {
    $user = User::factory()->withoutPassword()->create();
    SocialAccount::factory()->for($user)->{$provider}()->create();

    $location = (string) $this->actingAs($user)
        ->post(route('password.confirm.provider', ['provider' => $provider]))
        ->headers->get('Location');

    expect($location)->toContain($parameter);
})->with([
    'Google shows its account chooser' => ['google', 'prompt=select_account'],
    'Facebook asks for the password again' => ['facebook', 'auth_type=reauthenticate'],
]);

it('keeps an account with a password on its password', function () {
    $user = User::factory()->create();
    SocialAccount::factory()->for($user)->google()->create();

    $this->actingAs($user)
        ->post(route('password.confirm.provider', ['provider' => 'google']))
        ->assertRedirect(route('password.confirm'));

    expect(session()->has(SocialLinkContext::SESSION_KEY))->toBeFalse();
});

it('offers an account without a password its connected providers to confirm with', function () {
    $user = accountMadeThroughGoogle();

    $this->actingAs($user)->get(route('password.confirm'))
        ->assertOk()
        ->assertSee(__('auth.confirm_identity.intro'))
        ->assertSee('data-testid="confirm-identity-google"', false)
        ->assertDontSee('data-testid="confirm-identity-facebook"', false)
        ->assertDontSee('name="password"', false);
});

it('offers an account without a password and without a working provider a password instead', function () {
    $user = accountMadeThroughGoogle();
    switchSignInProviders(['google' => false]);

    $this->actingAs($user)->get(route('password.confirm'))
        ->assertOk()
        ->assertSee('data-testid="confirm-identity-no-method"', false)
        ->assertSee(route('password.set-link'), false);

    // Pressed twice: one link, said to be sent, and when another can be.
    $this->from(route('password.confirm'))->post(route('password.set-link'));
    $this->from(route('password.confirm'))->post(route('password.set-link'))->assertRedirect(route('password.confirm'));

    $this->get(route('password.confirm'))
        ->assertSee('data-testid="confirm-identity-set-password-sent"', false)
        ->assertSee(__('auth.verify_email.throttled', ['minutes' => 1]));
});

it('confirms an account without a password by a sign-in again with its own Google account', function () {
    $user = accountMadeThroughGoogle();

    $this->actingAs($user)
        ->withSession(['url.intended' => route('profile.edit', absolute: false)])
        ->post(route('password.confirm.provider', ['provider' => 'google']))
        ->assertRedirect();

    expect(session(SocialLinkContext::SESSION_KEY))->toMatchArray(['user_id' => $user->id, 'provider' => 'google', 'purpose' => 'confirm']);

    Socialite::fake('google', fakeSocialiteUser(['id' => 'g-1', 'email' => 'ivan@gmail.com']));

    $this->get(socialCallbackUrl('google'))
        ->assertRedirect(route('profile.edit', absolute: false))
        ->assertSessionHas('toast.message', __('auth.confirm_identity.confirmed'));

    expect(RecentConfirmation::isFresh(session()->driver(), now()->getTimestamp()))->toBeTrue()
        ->and($user->socialAccounts()->count())->toBe(1);
    $this->assertAuthenticatedAs($user);
});

it('never confirms an account by a sign-in with another account of the same provider', function () {
    $user = accountMadeThroughGoogle();

    $this->actingAs($user)->post(route('password.confirm.provider', ['provider' => 'google']));
    Socialite::fake('google', fakeSocialiteUser(['id' => 'g-someone-else', 'email' => 'someone@gmail.com']));

    $this->get(socialCallbackUrl('google'))
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors(['provider' => __('auth.confirm_identity.mismatch', ['provider' => 'Google'])]);

    expect(session()->has(RecentConfirmation::SESSION_KEY))->toBeFalse()
        ->and(SocialAccount::query()->where('provider_user_id', 'g-someone-else')->exists())->toBeFalse();
    $this->assertAuthenticatedAs($user);
});

it('never starts a confirmation with a provider the account has not connected', function () {
    $user = accountMadeThroughGoogle();

    $this->actingAs($user)
        ->post(route('password.confirm.provider', ['provider' => 'facebook']))
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors('provider');

    expect(session()->has(SocialLinkContext::SESSION_KEY))->toBeFalse();
});

it('confirms nothing with a confirmation that expired before the provider answered', function () {
    $user = accountMadeThroughGoogle();

    $this->actingAs($user)->post(route('password.confirm.provider', ['provider' => 'google']));
    $this->travel(SocialLinkContext::LIFETIME_MINUTES + 1)->minutes();
    Socialite::fake('google', fakeSocialiteUser(['id' => 'g-1', 'email' => 'ivan@gmail.com']));

    $this->get(socialCallbackUrl('google'))
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors('provider');

    expect(session()->has(RecentConfirmation::SESSION_KEY))->toBeFalse();
});

it('never takes a connection round trip for a confirmation', function () {
    $user = accountMadeThroughGoogle();
    Socialite::fake('facebook', fakeSocialiteUser(['id' => 'f-1', 'email' => 'ivan@gmail.com']));

    startConnectingProvider($user, 'facebook');
    $confirmedAt = session(RecentConfirmation::SESSION_KEY);
    $this->travel(5)->minutes();

    $this->get(socialCallbackUrl('facebook'))->assertSessionHasNoErrors();

    expect(session(RecentConfirmation::SESSION_KEY))->toBe($confirmedAt, 'a connection must not renew the confirmation')
        ->and($user->socialAccounts()->count())->toBe(2);
});

it('moves the account of someone without a password to another mailbox once they confirmed with Google', function () {
    Notification::fake();
    $user = accountMadeThroughGoogle();

    $this->actingAs($user)->post(route('password.confirm.provider', ['provider' => 'google']));
    Socialite::fake('google', fakeSocialiteUser(['id' => 'g-1', 'email' => 'ivan@gmail.com']));
    $this->get(socialCallbackUrl('google'));

    $this->patch('/profile', ['name' => $user->name, 'username' => 'ivan_g', 'email' => 'ivan.new@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    expect($user->fresh()->email)->toBe('ivan.new@example.com');
});

it('tells the confirmed address an account moved away from, in the holder\'s language, hinting at the new one', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ivan@example.com', 'username' => 'ivan_m', 'locale' => 'ru']);

    $this->actingAs($user)
        ->patch('/profile', ['name' => $user->name, 'username' => 'ivan_m', 'email' => 'ivan.new@example.com', 'current_password' => 'password'])
        ->assertSessionHasNoErrors();

    Notification::assertSentOnDemand(
        EmailAddressChangedNotification::class,
        function (EmailAddressChangedNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
            $mail = $notification->toMail($notifiable);

            return $notifiable->routes['mail'] === 'ivan@example.com'
                && $notification->newEmail === 'ivan.new@example.com'
                && $notification->locale === 'ru'
                && str_contains(implode(' ', $mail->introLines), 'iv•••@example.com')
                && ! str_contains(implode(' ', $mail->introLines), 'ivan.new');
        },
    );
});

it('writes nothing to an address the account never confirmed, or when the address stays', function () {
    Notification::fake();
    $unconfirmed = User::factory()->unverified()->create(['email' => 'typed@example.com', 'username' => 'typed_user']);
    $kept = User::factory()->create(['email' => 'kept@example.com', 'username' => 'kept_user']);

    $this->actingAs($unconfirmed)
        ->patch('/profile', ['name' => 'Typed', 'username' => 'typed_user', 'email' => 'other@example.com', 'current_password' => 'password'])
        ->assertSessionHasNoErrors();
    $this->actingAs($kept)
        ->patch('/profile', ['name' => 'Renamed', 'username' => 'kept_user', 'email' => 'kept@example.com'])
        ->assertSessionHasNoErrors();

    Notification::assertNothingSentTo(new AnonymousNotifiable);
    Notification::assertSentOnDemandTimes(EmailAddressChangedNotification::class, 0);
});

it('renders the notice with the new address masked, a way back and the contact page', function () {
    $mail = (new EmailAddressChangedNotification('ivan.new@example.com'))->toMail(new AnonymousNotifiable);
    $text = implode(' ', array_merge($mail->introLines, $mail->outroLines));

    expect($mail->subject)->not->toBe('')
        ->and($text)->toContain('iv•••@example.com')
        ->and($text)->not->toContain('ivan.new')
        ->and($text)->toContain(route('pages.contact'))
        ->and($mail->actionUrl)->toBe(route('profile.edit'));
});

it('moves the address even when the notice to the old one cannot be sent', function () {
    Exceptions::fake();
    useFailingMailServer();
    $user = User::factory()->create(['email' => 'ivan@example.com', 'username' => 'ivan_m']);

    app(UpdateUserIdentityAction::class)->execute($user, ['name' => $user->name, 'username' => 'ivan_m', 'email' => 'ivan.new@example.com']);

    expect($user->fresh()->email)->toBe('ivan.new@example.com');
    Exceptions::assertReported(TransportException::class);
});
