<?php

namespace App\Enums;

/** What became of the postback of a click that brought a goal of Analytics → Funnels. */
enum GoalPostbackOutcome: string
{
    case Sent = 'sent';
    case Waiting = 'waiting';
    case Late = 'late';
    case NotSent = 'not_sent';
    case Forgotten = 'forgotten';

    /**
     * By why its conversion sent none, or how far the one there is got;
     * neither, where none was queued — or of one from so long ago that its
     * postback is no longer kept (traffic:purge-expired), which can't be told
     * from it.
     */
    public static function of(?TrafficPostbackSkip $skip, ?TrafficPostbackStatus $status, bool $longAgo): self
    {
        return match (true) {
            $longAgo && $skip === null && $status === null => self::Forgotten,
            $skip === TrafficPostbackSkip::WindowClosed, $skip === TrafficPostbackSkip::ClickIdExpired => self::Late,
            $skip !== null => self::NotSent,
            default => match ($status) {
                TrafficPostbackStatus::Delivered => self::Sent,
                TrafficPostbackStatus::Pending, TrafficPostbackStatus::Sending => self::Waiting,
                TrafficPostbackStatus::Expired => self::Late,
                TrafficPostbackStatus::Failed, TrafficPostbackStatus::Cancelled, null => self::NotSent,
            },
        };
    }

    /** Why, in the words of the logs; nothing to add of one sent, on its way or no longer kept. */
    public static function why(?TrafficPostbackSkip $skip, ?TrafficPostbackStatus $status, bool $longAgo): ?string
    {
        return match (true) {
            $skip !== null => $skip->label(),
            $status === null => $longAgo ? null : 'Postbacks were switched off then',
            $status === TrafficPostbackStatus::Failed => 'The network didn’t take it',
            $status === TrafficPostbackStatus::Expired => 'The network didn’t take it in time',
            $status === TrafficPostbackStatus::Cancelled => 'Cancelled',
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Sent',
            self::Waiting => 'On its way',
            self::Late => 'Too late',
            self::NotSent => 'Not sent',
            self::Forgotten => 'No longer kept',
        };
    }

    /** The badge's. */
    public function tone(): string
    {
        return match ($this) {
            self::Sent => 'success',
            self::Waiting => 'info',
            self::Late => 'warning',
            self::NotSent, self::Forgotten => 'neutral',
        };
    }
}
