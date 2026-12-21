<?php

namespace App\Actions\Privacy;

use App\Actions\Push\ForgetPushBrowserAction;
use App\Actions\Push\RevokeAppHandoverAction;
use App\Support\Privacy\MeasurementSwitchNote;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * What a turn of the Cookies page's measurement switch does on the server
 * (docs/architecture/push.md, "Subscriptions"), in its one order: the choice
 * is noted under the browser's hash first, then — turned off — no push
 * subscription or app open leads back to the browser any more, and either
 * way the Home Screen app hand-over codes made for it are taken back. All of
 * it under the browser's switch lock, which a request that wrote the
 * browser down with the cookies from before takes too, to look at the note
 * (ForgetPushBrowserAction::ifTurnedOff). The cookies are the controller's.
 */
final class SwitchMeasurementAction
{
    public function __construct(
        private readonly ForgetPushBrowserAction $forget,
        private readonly RevokeAppHandoverAction $revoke,
    ) {}

    public function handle(?string $browserHash, bool $measuring, Session $session, CarbonImmutable $now): void
    {
        if ($browserHash === null) {
            $this->revoke->handle($session, null, $now);

            return;
        }

        MeasurementSwitchNote::holding($browserHash, function () use ($browserHash, $measuring, $session, $now): void {
            MeasurementSwitchNote::note($browserHash, $measuring);

            if (! $measuring) {
                $this->forget->handle($browserHash);
            }

            $this->revoke->handle($session, $browserHash, $now);
        });
    }
}
