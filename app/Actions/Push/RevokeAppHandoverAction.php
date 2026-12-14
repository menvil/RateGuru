<?php

namespace App\Actions\Push;

use App\Models\AppHandover;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;

/**
 * Takes back the hand-over codes made for this browser
 * (docs/architecture/push.md, "Installing the app") once its measurement
 * switch changes: the choice they carry is no longer the browser's. Every
 * code carrying its visitor token goes, whichever session asked for it, and
 * every code this session asked for. A Home Screen app added with one
 * meanwhile starts as a browser of its own.
 */
final class RevokeAppHandoverAction
{
    /**
     * How long the switch's choice is noted: longer than a request already on its way can take, and short, since a
     * note a browser never got the answer to — or one made in the Home Screen app sharing the token — refuses its
     * codes meanwhile.
     */
    public const int NOTE_SECONDS = 120;

    public function handle(Session $session, ?string $browserHash, bool $measuring, CarbonImmutable $now): void
    {
        if ($browserHash !== null) {
            // Noted before the codes go: a code asked for with the old choice, on its way meanwhile, finds the new one
            // once it is made and goes too (IssueAppHandoverAction).
            Cache::put(AppHandoverCode::choiceKey($browserHash), $measuring ? 'on' : 'off', $now->addSeconds(self::NOTE_SECONDS));
            AppHandover::query()->where('browser_hash', $browserHash)->delete();
        }

        $codes = AppHandoverCode::fresh($session, $now);

        if ($codes !== []) {
            AppHandover::query()->whereIn('code_hash', array_map(AppHandoverCode::hash(...), $codes))->delete();
        }

        AppHandoverCode::forget($session);
    }
}
