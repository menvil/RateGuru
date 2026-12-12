<?php

namespace App\Support\Push;

use App\Enums\PushKind;
use Carbon\CarbonImmutable;

/**
 * Which push a person gets today, if any (docs/architecture/push.md, "The
 * daily push"): the first kind that is due for them, in the order of the
 * kinds' priority. Pure: the facts are given.
 *
 * - Votes waiting: a guest's votes still wait for an account, the newest a
 *   day old at least, and nobody has told them since it was cast.
 * - Come back: not seen for 3 days — once; then once more at 7.
 * - Top of the day: every day it is switched on.
 *
 * A new duel and a rematch come with the duel pushes.
 */
final class DailyPushChooser
{
    public const int COME_BACK_FIRST_DAYS = 3;

    public const int COME_BACK_LAST_DAYS = 7;

    /**
     * @param  list<PushKind>  $offered  the kinds switched on, that some device of the person still wants
     * @param  array{newestWaitingVote: ?CarbonImmutable, lastVotesWaiting: ?CarbonImmutable, lastSeen: ?CarbonImmutable, comeBacksSinceSeen: int}  $facts
     */
    public static function choose(array $offered, array $facts, CarbonImmutable $now): ?PushKind
    {
        foreach (PushKind::messages() as $kind) {
            if (in_array($kind, $offered, true) && self::due($kind, $facts, $now)) {
                return $kind;
            }
        }

        return null;
    }

    /** @param  array{newestWaitingVote: ?CarbonImmutable, lastVotesWaiting: ?CarbonImmutable, lastSeen: ?CarbonImmutable, comeBacksSinceSeen: int}  $facts */
    private static function due(PushKind $kind, array $facts, CarbonImmutable $now): bool
    {
        return match ($kind) {
            PushKind::VotesWaiting => $facts['newestWaitingVote'] !== null
                && $facts['newestWaitingVote']->lessThanOrEqualTo($now->subDay())
                && ($facts['lastVotesWaiting'] === null || $facts['lastVotesWaiting']->lessThan($facts['newestWaitingVote'])),
            PushKind::ComeBack => $facts['lastSeen'] !== null && match ($facts['comeBacksSinceSeen']) {
                0 => $facts['lastSeen']->lessThanOrEqualTo($now->subDays(self::COME_BACK_FIRST_DAYS)),
                1 => $facts['lastSeen']->lessThanOrEqualTo($now->subDays(self::COME_BACK_LAST_DAYS)),
                default => false,
            },
            PushKind::TopOfDay => true,
            default => false,
        };
    }
}
