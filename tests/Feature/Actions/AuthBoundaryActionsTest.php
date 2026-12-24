<?php

use App\Actions\Auth\AuthenticateUserAction;
use App\Actions\Auth\ConfirmPasswordAction;
use App\Actions\Auth\LogoutUserAction;
use App\Actions\Auth\RegisterUserAction;
use App\Actions\Auth\ResetPasswordAction;
use App\Actions\Auth\SendEmailVerificationNotificationAction;
use App\Actions\Auth\SendPasswordResetLinkAction;
use App\Actions\Auth\UpdatePasswordAction;
use App\Actions\Auth\VerifyEmailAction;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

it('registers and authenticates a user through the registration action', function () {
    Event::fake([Registered::class]);

    $user = app(RegisterUserAction::class)->execute([
        'name' => 'Action User',
        'email' => 'action-user@example.com',
        'password' => 'password',
    ]);

    expect($user->username)->toBe('action_user')
        ->and(Hash::check('password', $user->password))->toBeTrue();
    $this->assertAuthenticatedAs($user);
    Event::assertDispatched(Registered::class, fn (Registered $event): bool => $event->user->is($user));
});

it('authenticates validated credentials and rejects an invalid password', function () {
    $user = User::factory()->create();
    $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);

    app(AuthenticateUserAction::class)->execute([
        'email' => $user->email,
        'password' => 'password',
        'remember' => true,
    ], $request);

    $this->assertAuthenticatedAs($user);

    Auth::logout();

    expect(fn () => app(AuthenticateUserAction::class)->execute([
        'email' => $user->email,
        'password' => 'wrong-password',
        'remember' => false,
    ], $request))->toThrow(ValidationException::class);
});

it('confirms the current user password through the confirmation action', function () {
    $user = User::factory()->create();

    app(ConfirmPasswordAction::class)->execute($user, 'password');

    expect(fn () => app(ConfirmPasswordAction::class)->execute($user, 'wrong-password'))
        ->toThrow(ValidationException::class);
});

it('sends password reset links through the reset link action', function () {
    Notification::fake();
    $user = User::factory()->create();

    // Sent now; asked for again within the minute, the minutes until another can be.
    expect(app(SendPasswordResetLinkAction::class)->execute($user->email))->toBeNull()
        ->and(app(SendPasswordResetLinkAction::class)->execute($user->email))->toBe(1)
        ->and(fn () => app(SendPasswordResetLinkAction::class)->execute('nobody@example.com'))->toThrow(ValidationException::class);
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('resets passwords and dispatches the framework event through the reset action', function () {
    Event::fake([PasswordReset::class]);
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    $status = app(ResetPasswordAction::class)->execute([
        'token' => $token,
        'email' => $user->email,
        'password' => 'new-password',
    ]);

    expect($status)->toBe(Password::PASSWORD_RESET)
        ->and(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
    Event::assertDispatched(PasswordReset::class);
});

it('updates passwords and logs users out through auth actions', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    app(UpdatePasswordAction::class)->execute($user, 'new-password');

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();

    app(LogoutUserAction::class)->execute();

    $this->assertGuest();
});

it('sends and completes email verification through auth actions', function () {
    Notification::fake();
    Event::fake([Verified::class]);
    $user = User::factory()->unverified()->create();

    expect(app(SendEmailVerificationNotificationAction::class)->execute($user))->toBeTrue();
    Notification::assertSentTo($user, VerifyEmail::class);

    app(VerifyEmailAction::class)->execute($user, sha1($user->getEmailForVerification()));

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Event::assertDispatched(Verified::class);
});

it('tells a registration that lost its address to another one meanwhile that the address is taken', function () {
    // The form checked the address before this; another registration took
    // it in between, as a double submission does.
    User::factory()->create(['email' => 'raced@example.com']);

    try {
        app(RegisterUserAction::class)->execute(['name' => 'Second Try', 'email' => 'raced@example.com', 'password' => 'password']);
        $this->fail('The registration was not refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('email');
    }

    expect(User::query()->where('email', 'raced@example.com')->count())->toBe(1);
    $this->assertGuest();
});
