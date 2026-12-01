<?php

use App\Actions\Auth\LinkSocialAccountAction;
use App\Actions\Auth\ResetPasswordAction;
use App\Data\Auth\PendingSocialLink;
use App\Data\Auth\SocialIdentity;
use App\Enums\SocialProvider;
use App\Exceptions\Auth\SocialAuthenticationException;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

/*
 * An account registered with a password whose address was never confirmed
 * may have been registered by someone other than the mailbox's owner. It
 * gains no Google or Facebook sign-in that does not prove that address — a
 * link of the registrant's would count the account as confirmed, keep it
 * from the purge of unconfirmed accounts, and outlive the owner taking it
 * back — and the owner taking it back through the password-reset link
 * confirms the address and revokes every sign-in that cannot prove it.
 */

beforeEach(function () {
    config()->set('services.google.client_id', 'google-client-id');
    config()->set('services.google.client_secret', 'google-client-secret');
    config()->set('services.facebook.client_id', 'facebook-client-id');
    config()->set('services.facebook.client_secret', 'facebook-client-secret');
});

/** Resets the account's password through a valid reset link, as whoever reads its mailbox. */
function resetThroughMailedLink(User $user, ?User $signedIn = null): void
{
    app(ResetPasswordAction::class)->execute([
        'token' => Password::broker()->createToken($user),
        'email' => (string) $user->email,
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ], $signedIn);
}

it('connects nothing to an unconfirmed account, and says why before leaving for the provider', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->post(route('profile.connected-accounts.store', ['provider' => 'google']))
        ->assertRedirect(connectedAccountsUrl())
        ->assertSessionHasErrors(['social' => __('auth.social.address_unconfirmed', ['provider' => 'Google'])], null, 'connectedAccounts');

    expect(session()->has('auth.social_link_context'))->toBeFalse()
        ->and(SocialAccount::count())->toBe(0);
});

it('refuses the callback too, when the address became unconfirmed after Connect was pressed', function () {
    $user = User::factory()->create(['email' => 'ivan@example.com']);
    startConnectingProvider($user, 'google');
    $user->forceFill(['email_verified_at' => null])->save();

    Socialite::fake('google', fakeSocialiteUser(['id' => 'g-1', 'email' => 'someone.else@gmail.com']));

    $this->get(socialCallbackUrl('google'))
        ->assertRedirect(connectedAccountsUrl())
        ->assertSessionHasErrors(['social' => __('auth.social.address_unconfirmed', ['provider' => 'Google'])], null, 'connectedAccounts');

    expect(SocialAccount::count())->toBe(0);
});

it('shows the card of an unconfirmed account with its Connect buttons off and the way to confirm', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get('/profile')
        ->assertOk()
        ->assertSee('data-testid="connected-accounts-confirm-first"', false)
        ->assertSee(__('profile.connected.confirm_email_first'))
        ->assertSee('data-testid="connected-accounts-resend"', false)
        ->assertDontSee(route('profile.connected-accounts.store', ['provider' => 'google']), false);
});

it('offers Connect as before once the address is confirmed', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/profile')
        ->assertOk()
        ->assertDontSee('data-testid="connected-accounts-confirm-first"', false)
        ->assertSee(route('profile.connected-accounts.store', ['provider' => 'google']), false);
});

it('lets an account made through a provider connect the other one, whatever its address', function () {
    $user = User::factory()->unverified()->withoutPassword()->create(['email' => 'me@outlook.example']);
    SocialAccount::factory()->for($user)->google()->create(['provider_user_id' => 'g-1']);

    startConnectingProvider($user, 'facebook');
    Socialite::fake('facebook', fakeSocialiteUser(['id' => 'f-1', 'email' => 'me@outlook.example']));

    $this->get(socialCallbackUrl('facebook'))->assertSessionHasNoErrors();

    expect($user->socialAccounts()->count())->toBe(2);
});

it('completes no parked link into an unconfirmed account at its next sign-in', function () {
    $user = User::factory()->unverified()->create(['email' => 'ivan@example.com']);

    // Not a Gmail or Workspace address: Google does not vouch for it, so the
    // identity is parked until the account's holder signs in.
    Socialite::fake('google', fakeSocialiteUser(['id' => 'g-1', 'email' => 'ivan@example.com', 'email_verified' => true]));
    $this->get(socialCallbackUrl('google'));
    expect(session()->has(PendingSocialLink::SESSION_KEY))->toBeTrue();

    $this->post('/login', ['email' => 'ivan@example.com', 'password' => 'password'])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(SocialAccount::count())->toBe(0);
});

it('confirms the address of an unconfirmed account its owner resets, and revokes the sign-ins that cannot prove it', function () {
    Event::fake([Verified::class]);
    $user = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    $stranger = SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'stranger@gmail.com', 'provider_email_verified' => true]);
    $owners = SocialAccount::factory()->for($user)->facebook()->create(['provider_email' => 'ivan@example.com', 'provider_email_verified' => true]);

    resetThroughMailedLink($user);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and(SocialAccount::query()->whereKey($stranger->id)->exists())->toBeFalse('a sign-in that proves another address goes with the old password')
        ->and(SocialAccount::query()->whereKey($owners->id)->exists())->toBeTrue('a sign-in that proves this very address is the owner\'s own');

    Event::assertDispatched(Verified::class, fn (Verified $event): bool => $event->user->is($user));
});

it('revokes a sign-in its provider never vouched for, even on the same address', function () {
    $user = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'ivan@example.com', 'provider_email_verified' => false]);

    resetThroughMailedLink($user);

    expect($user->socialAccounts()->count())->toBe(0);
});

it('keeps the sign-in of an account whose holder finishes the reset signed in to it — how a provider account sets its first password', function () {
    // Registered with a password and never confirmed: only the signed-in finish keeps its link.
    $user = User::factory()->unverified()->create(['email' => 'me@outlook.example']);
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'me@outlook.example', 'provider_email_verified' => false]);

    resetThroughMailedLink($user, signedIn: $user);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($user->socialAccounts()->count())->toBe(1);
});

it('keeps the sign-in of an account made through a provider, reset signed out', function () {
    $user = User::factory()->unverified()->withoutPassword()->create(['email' => 'me@outlook.example']);
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'me@outlook.example', 'provider_email_verified' => false]);

    resetThroughMailedLink($user);

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($user->socialAccounts()->count())->toBe(1);
});

it('keeps the sign-in of an account that confirmed an address before and moved to another', function () {
    // A password, so only the earlier confirmation keeps its link.
    $user = User::factory()->create(['email' => 'ivan@gmail.com']);
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'ivan@gmail.com', 'provider_email_verified' => true]);
    $user->forceFill(['email' => 'ivan@work.example', 'email_verified_at' => null])->save();

    resetThroughMailedLink($user->fresh());

    expect($user->fresh()->email_verified_at)->not->toBeNull()
        ->and($user->socialAccounts()->count())->toBe(1);
});

it('refuses a reset whose account moved to another address after the link found it, confirming nothing', function () {
    $user = User::factory()->unverified()->create(['email' => 'ivan@example.com', 'password' => 'the-old-password']);
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'ivan@outlook.example', 'provider_email_verified' => false]);
    $token = Password::broker()->createToken($user);
    $foundAs = null;
    // The address moves between the broker finding the account by the mailed address and the reset locking it.
    User::retrieved(function (User $retrieved) use (&$foundAs): void {
        if ($foundAs === null) {
            $foundAs = $retrieved->email;
            User::query()->whereKey($retrieved->id)->update(['email' => 'someone.else@example.com']);
        }
    });

    expect(fn () => app(ResetPasswordAction::class)->execute([
        'token' => $token, 'email' => 'ivan@example.com', 'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
    ]))->toThrow(ValidationException::class);

    $fresh = $user->fresh();
    expect($foundAs)->toBe('ivan@example.com')
        ->and($fresh->email)->toBe('someone.else@example.com')
        ->and($fresh->email_verified_at)->toBeNull()
        ->and(Hash::check('the-old-password', (string) $fresh->password))->toBeTrue()
        ->and($fresh->socialAccounts()->pluck('provider_email_verified')->all())->toBe([false]);
});

it('connects nothing more to a password account whose address nobody proved, whatever sign-in it carries already', function () {
    $user = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'stranger@gmail.com', 'provider_email_verified' => true]);

    expect(fn () => app(LinkSocialAccountAction::class)->execute($user, new SocialIdentity(SocialProvider::Facebook, 'f-1', 'stranger@example.com', 'Stranger', null, true)))
        ->toThrow(SocialAuthenticationException::class);

    $this->actingAs($user)
        ->post(route('profile.connected-accounts.store', ['provider' => 'facebook']))
        ->assertSessionHasErrors(['social' => __('auth.social.address_unconfirmed', ['provider' => 'Facebook'])], null, 'connectedAccounts');

    expect($user->socialAccounts()->count())->toBe(1);
});

it('leaves the sign-ins and the confirmation of an already confirmed account alone', function () {
    Event::fake([Verified::class]);
    $user = User::factory()->create(['email' => 'ivan@example.com']);
    $verifiedAt = $user->email_verified_at;
    SocialAccount::factory()->for($user)->google()->create(['provider_email' => 'ivan.personal@gmail.com', 'provider_email_verified' => true]);

    resetThroughMailedLink($user);

    expect($user->socialAccounts()->count())->toBe(1)
        ->and($user->fresh()->email_verified_at->equalTo($verifiedAt))->toBeTrue();

    Event::assertNotDispatched(Verified::class);
});
