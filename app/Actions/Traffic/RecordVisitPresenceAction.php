<?php

namespace App\Actions\Traffic;

use App\Models\TrafficSetting;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitDetail;
use App\Queries\Traffic\VisitorVisitQuery;
use App\Support\Traffic\Capture\ArrivalToken;
use App\Support\Traffic\Capture\BotSignals;
use App\Support\Traffic\Capture\PresenceChecks;
use App\Support\Traffic\Capture\PresenceFacts;
use App\Support\Traffic\Capture\VisitorSignals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a landing page's script measured of its visitor (PresenceFacts), put on
 * the visit the page arrived on — marked measured at its first report, seen
 * or not — the paid click its token names, else the
 * browser's visit seen last within half an hour, and not before the page's
 * token was made (VisitorVisitQuery::lastSeen()) — a game page's, whose
 * player took the token, or a site page's — never an older paid click that
 * only still holds the browser. When the page
 * was first on screen and first touched, clicked, typed or scrolled are marked
 * once, at the first report that says so; what contradicts what the browser
 * says it is (PresenceChecks) is added to the visit's quality flags — scripted
 * input dropped again once the visitor's own comes; and the facts are kept on
 * its details, a later report of the same page merged over
 * the first (PresenceFacts::over()). Only while landing pages may measure
 * (TrafficSetting::captureFlags()['presence']); a crawler's report is no one's.
 */
final readonly class RecordVisitPresenceAction
{
    /** How long after its last request a visit still takes its page's report. */
    private const int CURRENT_MINUTES = 30;

    public function __construct(private VisitorVisitQuery $visits) {}

    public function handle(?string $token, string $browserHash, PresenceFacts $presence, VisitorSignals $signals, ?string $userAgent, CarbonImmutable $now): void
    {
        if (! TrafficSetting::captureFlags()['presence'] || BotSignals::isCrawler($signals->botFlags)) {
            return;
        }

        $arrival = ArrivalToken::read($token, $browserHash, $now->getTimestamp());
        $visit = isset($arrival['visit'])
            ? TrafficVisit::query()->whereKey((int) $arrival['visit'])->where('visitor_hash', $browserHash)->first()
            : $this->visits->lastSeen($browserHash, $this->since($token, $browserHash, $now));

        if ($visit === null) {
            return;
        }

        $flags = PresenceChecks::flags($presence, $signals->location->countryCode, $visit->device, $userAgent);

        DB::transaction(function () use ($visit, $browserHash, $presence, $flags, $now): void {
            // Still this browser's: an unopened paid click goes to another browser that comes with its click ID (RecordPaidClickAction).
            $locked = TrafficVisit::query()->whereKey($visit->id)->where('visitor_hash', $browserHash)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $detail = TrafficVisitDetail::query()->find($locked->id);
            $merged = $presence->over($detail->presence ?? []);
            $flags |= $locked->quality_flags;

            // Scripted input is only a page nobody but a script touched: once the visitor's own input comes, it is none.
            if ((int) ($merged['inputs'] ?? 0) > 0) {
                $flags &= ~PresenceChecks::SCRIPTED_INPUT;
            }

            $locked->forceFill(array_filter([
                'measured_at' => $locked->measured_at ?? $now,
                'seen_at' => $locked->seen_at ?? ($presence->seen() ? $now : null),
                'engaged_at' => $locked->engaged_at ?? ($presence->engaged() ? $now : null),
            ]) + ['quality_flags' => $flags])->save();

            $detail?->forceFill(['presence' => $merged])->save();
        });
    }

    /**
     * How long ago the visit seen last may have been seen: half an hour, and
     * never before the page's own token was made — a report that comes before
     * its page's opening made or touched the page's visit, as one sent when a
     * page is left at once can, is dropped rather than put on an earlier visit
     * of the browser. A game page's report has no token: its player took it.
     */
    private function since(?string $token, string $browserHash, CarbonImmutable $now): CarbonImmutable
    {
        $since = $now->subMinutes(self::CURRENT_MINUTES);
        $issued = ArrivalToken::issuedAt($token, $browserHash, $now->getTimestamp());

        return $issued === null ? $since : $since->max($now->setTimestamp($issued));
    }
}
