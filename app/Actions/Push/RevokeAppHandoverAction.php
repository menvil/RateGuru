<?php

namespace App\Actions\Push;

use App\Models\AppHandover;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Takes back the hand-over code this session made (docs/architecture/push.md,
 * "Installing the app"), once the browser's cookie choices change: the
 * choices the code carries are no longer the browser's. A Home Screen app
 * added with it meanwhile starts as a browser of its own.
 */
final class RevokeAppHandoverAction
{
    public function handle(Session $session, CarbonImmutable $now): void
    {
        $code = AppHandoverCode::current($session, $now);

        if ($code === null) {
            return;
        }

        AppHandover::query()->where('code_hash', AppHandoverCode::hash($code))->delete();
        AppHandoverCode::forget($session);
    }
}
