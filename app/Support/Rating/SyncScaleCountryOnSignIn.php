<?php

namespace App\Support\Rating;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Throwable;

/**
 * When somebody signs in — by hand, or by the remember-me cookie once their
 * session has ended — this browser follows the Sizes and units their account
 * chose; an account that has chosen none takes the country this browser has.
 * Runs inside the sign-in response: whatever goes wrong is reported, never
 * allowed to stop anybody signing in.
 */
final class SyncScaleCountryOnSignIn
{
    public function __construct(
        private readonly Request $request,
        private readonly ScaleCountryPreference $preference,
    ) {}

    public function handle(Registered|Login $event): void
    {
        if (($event instanceof Login && $event->guard !== 'web') || ! $event->user instanceof User) {
            return;
        }

        try {
            $account = ScaleCountryPreference::known($event->user->scale_country);
            $browser = ScaleCountryPreference::known($this->request->cookie(ScaleCountryPreference::COOKIE));

            if ($account !== null) {
                $this->preference->rememberInBrowser($account);
            } elseif ($browser !== null) {
                $this->preference->choose($browser, $event->user);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
