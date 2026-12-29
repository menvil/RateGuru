<?php

namespace App\Support\Votes;

use App\Support\Locale\LocalNumber;

/**
 * What CountWaitingVotesAction did with the votes that waited: how many
 * counted, and how many it let go — the member had one there already, or the
 * vote was no longer possible.
 */
final readonly class WaitingVotesCounted
{
    public function __construct(
        public int $counted,
        public int $skipped,
    ) {}

    public function any(): bool
    {
        return $this->counted + $this->skipped > 0;
    }

    /** What the member is told of it, in their language; null when no vote waited. */
    public function message(): ?string
    {
        if (! $this->any()) {
            return null;
        }

        if ($this->skipped === 0) {
            return trans_choice('ui.waiting_votes.counted', $this->counted, ['count' => LocalNumber::format($this->counted)]);
        }

        if ($this->counted === 0) {
            return __('ui.waiting_votes.none_counted');
        }

        return __('ui.waiting_votes.some_counted', ['counted' => LocalNumber::format($this->counted), 'total' => LocalNumber::format($this->counted + $this->skipped)]);
    }
}
