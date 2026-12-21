<?php

namespace App\Enums;

/**
 * The part of the site a signal comes from (EngagementSignal), the headings
 * Engagement → Signals lists them under.
 */
enum EngagementSignalGroup: string
{
    case Account = 'account';
    case Content = 'content';
    case Recognition = 'recognition';
    case Games = 'games';
    case Duels = 'duels';
    case Invites = 'invites';
    case Engine = 'engine';

    public function label(): string
    {
        return match ($this) {
            self::Account => 'Account',
            self::Content => 'Content',
            self::Recognition => 'Recognition',
            self::Games => 'Games',
            self::Duels => 'Duels',
            self::Invites => 'Invites',
            self::Engine => 'Engine',
        };
    }

    /** What the group's signals are about, for the reference list. */
    public function description(): string
    {
        return match ($this) {
            self::Account => 'The member’s own account: signing up, confirming, coming back.',
            self::Content => 'What the member does with posts and comments.',
            self::Recognition => 'What other people do with the member’s posts and comments.',
            self::Games => 'Playing the games.',
            self::Duels => 'Duels inside a game.',
            self::Invites => 'Friends the member brings. There are no referrals yet.',
            self::Engine => 'Facts Engagement records about itself.',
        };
    }
}
