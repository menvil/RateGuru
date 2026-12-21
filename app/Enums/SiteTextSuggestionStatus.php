<?php

namespace App\Enums;

/**
 * Where a suggested change to the site's own text stands. Open waits for an
 * administrator; Accepted waits for a release; the rest are closed: on the
 * site, once a release reads it; rejected with a reason, withdrawn by its
 * author, outdated because a release changed the line first, or superseded
 * because another suggestion for it was accepted. A question is open until
 * it is answered.
 */
enum SiteTextSuggestionStatus: string
{
    case Open = 'open';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Outdated = 'outdated';
    case Superseded = 'superseded';
    case Live = 'live';
    case Answered = 'answered';

    public function isClosed(): bool
    {
        return ! in_array($this, [self::Open, self::Accepted], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Waiting',
            self::Accepted => 'Accepted',
            self::Rejected => 'Rejected',
            self::Withdrawn => 'Withdrawn',
            self::Outdated => 'Outdated',
            self::Superseded => 'Another accepted',
            self::Live => 'On the site',
            self::Answered => 'Answered',
        };
    }
}
