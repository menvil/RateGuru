<?php

namespace App\Support\Push;

use Illuminate\Http\Request;

/**
 * The subscriptions this session has seen — made, said seen, or named on
 * the Notifications page — so signing in and out moves them with the
 * person even where the browser keeps no visitor cookie. A handful at
 * most: a browser has one, an installed app perhaps another.
 */
final class PushSessionSubscriptions
{
    private const string KEY = 'push.subscriptions';

    private const int MAX = 5;

    /** @return list<int> */
    public static function of(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $ids = $request->session()->get(self::KEY, []);

        return is_array($ids) ? array_values(array_filter(array_map(intval(...), $ids), fn (int $id): bool => $id > 0)) : [];
    }

    public static function remember(Request $request, int $subscriptionId): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $ids = array_values(array_unique([$subscriptionId, ...self::of($request)]));
        $request->session()->put(self::KEY, array_slice($ids, 0, self::MAX));
    }
}
