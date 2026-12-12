<?php

namespace App\Support\Push;

use App\Actions\Push\LinkPushSubscriptionsToAccountAction;
use App\Models\User;
use App\Support\Games\Play\GameVisitorResolver;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;

/**
 * A browser's subscriptions follow who is signed in on it: tied to the
 * account on sign-up and sign-in, untied on sign-out. Known by the browser's
 * visitor cookie, so a browser that doesn't let the site measure is tied by
 * the settings page instead, when its person opens it signed in.
 */
final class LinkPushSubscriptionsOnSignIn
{
    public function __construct(
        private readonly Request $request,
        private readonly LinkPushSubscriptionsToAccountAction $link,
    ) {}

    public function handle(Registered|Login|Logout $event): void
    {
        $browser = (new GameVisitorResolver($this->request))->browserHash();

        if ($browser === null || ! $event->user instanceof User) {
            return;
        }

        $event instanceof Logout
            ? $this->link->unlink($browser, $event->user)
            : $this->link->link($browser, $event->user);
    }
}
