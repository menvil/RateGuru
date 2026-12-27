<?php

namespace App\Support\LiveUpdates;

/** How the live-updates service was at one moment, as this site sees it (LiveUpdatesProbe). */
final readonly class LiveUpdatesReading
{
    /**
     * @param  bool  $on  whether live updates are switched on; off, the service was not asked and the rest says nothing
     * @param  int|null  $connections  the pages of this site connected, null when the service did not say
     * @param  int  $milliseconds  how long it took to answer, or to find that it does not
     * @param  LiveUpdatesTrouble|null  $trouble  why it did not say, null when it did
     */
    public function __construct(
        public bool $on,
        public ?int $connections = null,
        public int $milliseconds = 0,
        public ?LiveUpdatesTrouble $trouble = null,
    ) {}

    public function answered(): bool
    {
        return $this->connections !== null;
    }
}
