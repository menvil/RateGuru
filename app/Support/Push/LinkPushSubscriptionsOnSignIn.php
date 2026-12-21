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
 * visitor cookie, and by the subscriptions this session has seen
 * (PushSessionSubscriptions) — a browser that doesn't let the site measure
 * has no cookie.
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
        $seen = PushSessionSubscriptions::of($this->request);

        if (($browser === null && $seen === []) || ! $event->user instanceof User) {
            return;
        }

        $event instanceof Logout
            ? $this->link->unlink($browser, $seen, $event->user)
            : $this->link->link($browser, $seen, $event->user);
    }
}
