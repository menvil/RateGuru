<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Auth\AuthSurfaceContext;
use App\Support\Auth\SessionGeneration;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

test('reset password link screen can be rendered', function () {
    $response = $this->get('/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('a reset link reaches the account whatever case the address is typed in', function () {
    Notification::fake();

    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->post('/forgot-password', ['email' => 'ADA@example.com']);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get('/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('the reset password page lends its address, token and all, to nothing it loads', function () {
    $user = User::factory()->create();

    $this->get('/reset-password/a-reset-token?email='.urlencode($user->email))
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer');
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', trans('passwords.reset'));

        return true;
    });
});

test('a password reset ends every session of the account', function () {
    Notification::fake();

    $user = User::factory()->create(['session_generation' => 'before-the-reset']);

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertSessionHasNoErrors();

        return true;
    });

    expect($user->fresh()->session_generation)->not->toBe('before-the-reset');

    $this->actingAs($user->fresh())
        ->withSession([SessionGeneration::SESSION_KEY => 'before-the-reset'])
        ->get(route('feed'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

test('the PasswordReset event carries the credentials the reset actually wrote', function () {
    Notification::fake();

    $user = User::factory()->create(['password' => Hash::make('the-old-password')]);
    $originalRememberToken = $user->remember_token;

    $token = Password::broker()->createToken($user);

    $captured = null;
    Event::listen(function (PasswordReset $event) use (&$captured): void {
        $captured = $event->user;
    });

    $this->post('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ])->assertSessionHasNoErrors();

    expect($captured)->not->toBeNull();

    // The row that was written, not the instance the broker handed over: a
    // listener reading the password or remember_token off this event must not be
    // reading the credentials the reset just replaced.
    expect(Hash::check('a-brand-new-password', (string) $captured->password))->toBeTrue()
        ->and(Hash::check('the-old-password', (string) $captured->password))->toBeFalse()
        ->and($captured->remember_token)->not->toBe($originalRememberToken)
        ->and($captured->getKey())->toBe($user->getKey());
});

/*
 * A Persona has no password and gets none: a reset link request answers as
 * it does for anyone and sends nothing, and a reset token — however it came
 * to exist — writes nothing.
 */
test('a reset link request for a persona sends nothing and answers as for anyone', function () {
    Notification::fake();

    $persona = User::factory()->persona()->create();
    $member = User::factory()->create();

    $this->post('/forgot-password', ['email' => $persona->email])
        ->assertSessionHasNoErrors()
        ->assertSessionHas(AuthSurfaceContext::RESET_LINK_SENT_TO, $persona->email);

    $this->post('/forgot-password', ['email' => $member->email])
        ->assertSessionHasNoErrors()
        ->assertSessionHas(AuthSurfaceContext::RESET_LINK_SENT_TO, $member->email);

    Notification::assertNothingSentTo($persona);
    Notification::assertSentTo($member, ResetPassword::class);
});

test('a valid reset token never sets a persona password', function () {
    Event::fake([PasswordReset::class]);

    $persona = User::factory()->persona()->create();
    $token = Password::broker()->createToken($persona);

    $this->post('/reset-password', [
        'token' => $token,
        'email' => $persona->email,
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ])->assertSessionHasErrors(['email' => __(Password::INVALID_USER)]);

    $this->assertGuest();
    expect($persona->fresh()->password)->toBeNull();
    Event::assertNotDispatched(PasswordReset::class);
});

test('a reset link sent before the account was made a persona sets nothing either', function () {
    $user = User::factory()->create();
    $before = $user->password;
    $token = Password::broker()->createToken($user);
    User::query()->whereKey($user->id)->update(['role' => UserRole::Persona->value]);

    $this->post('/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ])->assertSessionHasErrors(['email' => __(Password::INVALID_USER)]);

    expect($user->fresh()->password)->toBe($before);
});

test('limits how many reset links one client can ask for in a minute, whatever the addresses', function () {
    foreach (range(1, 6) as $n) {
        $this->post('/forgot-password', ['email' => "someone{$n}@example.test"]);
    }

    $this->post('/forgot-password', ['email' => 'someone7@example.test'])->assertTooManyRequests();
});

test('counts reset-link requests on their own, so they do not use up setting the new password', function () {
    Notification::fake();
    $user = User::factory()->create();

    foreach (range(1, 6) as $request) {
        $this->post('/forgot-password', ['email' => "someone{$request}@example.test"]);
    }

    $this->post('/reset-password', [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'a-new-long-password',
        'password_confirmation' => 'a-new-long-password',
    ])->assertRedirect(route('login'))->assertSessionHasNoErrors();
});
