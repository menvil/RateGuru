<?php

namespace App\Support\Analytics\Funnels;

/**
 * Some of the people of a funnel (FunnelPeopleQuery): those who stopped after
 * a step — did it, and not the next in the time the funnel gave, now over —
 * or those who got to it; all of them, or those of one source, device,
 * country or kind of page landed on, by the visit their attempt began on, and
 * of one day (UTC) of the last step they did — in any order, of the first
 * step, as the funnel is dated by it. Pure.
 */
final readonly class FunnelCrowd
{
    /** What a source, a device or a country not known is chosen by: an attempt can begin on no visit. */
    public const string UNKNOWN = '?';

    /**
     * @param  int  $step  the step's place, the first one 1
     * @param  bool  $stopped  those who went no further; else everyone who got to it
     * @param  string|null  $device  a TrafficDevice's value
     * @param  string|null  $landing  one of FunnelAudience::LANDINGS
     */
    public function __construct(
        public int $step,
        public bool $stopped = true,
        public ?string $source = null,
        public ?string $device = null,
        public ?string $country = null,
        public ?string $landing = null,
        public ?string $day = null,
    ) {}
}
