<?php

namespace App\Enums;

/**
 * Whether the site records a signal's facts yet (EngagementSignal::status()).
 * A signal is listed before it is recorded, so the conditions can be planned
 * with it; it says Recorded once the action it comes from writes its facts.
 */
enum EngagementSignalStatus: string
{
    case Recorded = 'recorded';
    case NotYetRecorded = 'not_yet_recorded';
    case WithFriendDuels = 'with_friend_duels';
    case WithReferrals = 'with_referrals';

    public function label(): string
    {
        return match ($this) {
            self::Recorded => 'Recorded',
            self::NotYetRecorded => 'Not recorded yet',
            self::WithFriendDuels => 'Arrives with duels against friends',
            self::WithReferrals => 'Not planned · no referrals',
        };
    }

    public function isRecorded(): bool
    {
        return $this === self::Recorded;
    }
}
