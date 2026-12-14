<?php

namespace App\Actions\Push;

use App\Models\AppHandover;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Takes back the hand-over codes made for this browser
 * (docs/architecture/push.md, "Installing the app") once its measurement
 * switch changes: the choice they carry is no longer the browser's. Every
 * code carrying its visitor token goes, whichever session asked for it, and
 * every code this session asked for. A Home Screen app added with one
 * meanwhile starts as a browser of its own. The switch notes its choice
 * first (MeasurementSwitchNote), so a code asked for with the old one, on
 * its way meanwhile, goes once it is made (IssueAppHandoverAction).
 */
final class RevokeAppHandoverAction
{
    public function handle(Session $session, ?string $browserHash, CarbonImmutable $now): void
    {
        if ($browserHash !== null) {
            AppHandover::query()->where('browser_hash', $browserHash)->delete();
        }

        $codes = AppHandoverCode::fresh($session, $now);

        if ($codes !== []) {
            AppHandover::query()->whereIn('code_hash', array_map(AppHandoverCode::hash(...), $codes))->delete();
        }

        AppHandoverCode::forget($session);
    }
}
