<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\ClaimGuestEngagementFactsAction;
use App\Models\User;
use App\Support\Games\Play\GameVisitorResolver;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Throwable;

/**
 * When somebody signs up or signs in, the facts their browser gathered as a
 * guest become their account's (ClaimGuestEngagementFactsAction), whenever
 * they were gathered while the browser kept them. It runs inside the sign-up
 * and sign-in responses: whatever goes wrong here is reported, never allowed
 * to stop anybody signing in, and the facts wait for the next sign-in.
 */
final class ClaimGuestEngagementFactsOnSignIn
{
    public function __construct(
        private readonly GameVisitorResolver $visitors,
        private readonly ClaimGuestEngagementFactsAction $claim,
    ) {}

    public function handle(Registered|Login $event): void
    {
        if (($event instanceof Login && $event->guard !== 'web') || ! $event->user instanceof User) {
            return;
        }

        try {
            $browser = $this->visitors->browserHash();

            if ($browser !== null) {
                $this->claim->handle($event->user, $browser);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
