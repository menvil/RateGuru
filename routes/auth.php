<?php

use App\Enums\SocialProvider;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailSignInController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\PasswordSetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Support\Locale\LanguagePrefix;
use Illuminate\Support\Facades\Route;

// The sign-in pages and their forms take a language prefix like the pages they
// are opened from (routes/web.php), and so does the start of a provider's round
// trip, which remembers the edition for the way back (ProviderRoundTripLanguage);
// the provider's callback and the signed link a mail carries do not.
$languagePrefix = [LanguagePrefix::ROUTE_ACTION => true];

Route::group($languagePrefix, function (): void {
    Route::middleware('guest')->group(function () {
        Route::get('register', [RegisteredUserController::class, 'create'])
            ->name('register');

        // Limited per client, as every other credential form here: each one
        // creates an account and sends a mail, or sends a reset link. Named, so
        // its count is its own: an unnamed limit shares one per client.
        Route::post('register', [RegisteredUserController::class, 'store'])
            ->middleware('throttle:6,1,register');

        Route::get('login', [AuthenticatedSessionController::class, 'create'])
            ->name('login');

        Route::post('login', [AuthenticatedSessionController::class, 'store']);

        // The sign-in screen's first question: what comes after this email. It
        // says whether the address has an account, so it is limited per client
        // like the forms that would tell the same.
        Route::post('sign-in/email', EmailSignInController::class)
            ->middleware('throttle:10,1,email-sign-in')
            ->name('auth.email');

        Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
            ->name('password.request');

        Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
            ->middleware('throttle:6,1,password-email')
            ->name('password.email');
    });

    // Outside the guest group on purpose: an account created through Google or
    // Facebook sets its first password through this emailed link while it is
    // signed in. Only a valid token for the address proves anything here.
    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('password.store');
});

// Social sign-in is deliberately outside the `guest` group: connecting a
// provider from the profile (profile.connected-accounts.store) comes back
// through the very same callback while signed in, and the guest middleware
// would bounce it to the dashboard. What a callback may do is decided by the
// server-side SocialLinkContext that connection recorded, never by the
// session being signed in: a round trip started here is always a sign-in.
// The closed provider list is enforced twice — here, so an unknown provider
// never reaches a controller, and again by the enum binding in the
// controller signature.
Route::group($languagePrefix, function (): void {
    // Started from a page, so its way back leads into the page's edition.
    Route::get('auth/{provider}', [SocialAuthController::class, 'redirect'])
        ->whereIn('provider', SocialProvider::values())
        ->name('auth.social.redirect');

    // Google's own sign-in button hands the page an ID token; the page posts it
    // here (GoogleSignInButton). Outside the `guest` group for the same reason as
    // the callback, and refusing a signed-in session itself.
    Route::post('auth/google/one-tap', [SocialAuthController::class, 'oneTap'])
        ->middleware('throttle:20,1')
        ->name('auth.google.one-tap');
});

// The provider sends the person back to this address, as registered with it: plain, whichever edition they left from.
Route::get('auth/{provider}/callback', [SocialAuthController::class, 'callback'])
    ->whereIn('provider', SocialProvider::values())
    ->middleware('throttle:20,1')
    ->name('auth.social.callback');

Route::middleware('auth')->group(function () use ($languagePrefix) {
    // The signed link a mail carries: its signature names the plain address.
    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1,verification-link'])
        ->name('verification.verify');

    Route::group($languagePrefix, function (): void {
        // The same confirmation for an account without a password: a sign-in
        // with a provider connected to it, finished by the provider callback.
        Route::post('confirm-password/{provider}', [ConfirmablePasswordController::class, 'provider'])
            ->whereIn('provider', SocialProvider::values())
            ->middleware('throttle:6,1,password-confirm-provider')
            ->name('password.confirm.provider');

        Route::get('verify-email', EmailVerificationPromptController::class)
            ->name('verification.notice');

        // Limited per account by SendEmailVerificationNotificationAction, which
        // lets the page say how long to wait.
        Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
            ->name('verification.send');

        Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
            ->name('password.confirm');

        // Both check the account's current password: limited, so a signed-in
        // session cannot guess it without end.
        Route::post('confirm-password', [ConfirmablePasswordController::class, 'store'])
            ->middleware('throttle:6,1,password-confirm');

        Route::put('password', [PasswordController::class, 'update'])
            ->middleware('throttle:6,1,password-update')
            ->name('password.update');

        Route::post('password/set-link', [PasswordSetLinkController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('password.set-link');

        Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
            ->name('logout');
    });
});
