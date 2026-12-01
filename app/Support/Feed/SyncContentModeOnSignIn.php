<?php

namespace App\Support\Feed;

use App\Enums\FeedContentMode;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Throwable;

/**
 * When somebody signs in — by hand, or by the remember-me cookie once their
 * session has ended — this browser follows the mode their account chose; an
 * account that has chosen none takes the one this browser has.
 * Runs inside the sign-in response: whatever goes wrong is reported, never
 * allowed to stop anybody signing in.
 */
final class SyncContentModeOnSignIn
{
    public function __construct(
        private readonly Request $request,
        private readonly ContentModePreference $preference,
    ) {}

    public function handle(Registered|Login $event): void
    {
        if (($event instanceof Login && $event->guard !== 'web') || ! $event->user instanceof User) {
            return;
        }

        try {
            $account = FeedContentMode::tryFromInput($event->user->content_mode);
            $browser = FeedContentMode::tryFromInput($this->request->cookie(ContentModePreference::COOKIE));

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
