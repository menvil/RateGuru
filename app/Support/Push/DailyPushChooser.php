<?php

namespace App\Support\Push;

use App\Enums\PushKind;
use Carbon\CarbonImmutable;

/**
 * Which push a person gets today, if any (docs/architecture/push.md, "The
 * daily push"): the first kind that is due for them, in the order of the
 * kinds' priority. Pure: the facts are given.
 *
 * - Overtaken: a member someone passed on a leaderboard, not told yet.
 * - New duel: a campaign running that may tell them (the facts say so).
 * - Rematch: a fight lost the day before, its rival still there to beat.
 * - Votes waiting: a guest's votes still wait for an account, the newest a
 *   day old at least, and nobody has told them since it was cast.
 * - Come back: not seen for 3 days — once; then once more at 7, 4 days after
 *   the first at the earliest; never after 30, when both have had their day.
 * - Top of the day: every day it is switched on.
 */
final class DailyPushChooser
{
    public const int COME_BACK_FIRST_DAYS = 3;

    public const int COME_BACK_LAST_DAYS = 7;

    /** Away longer, nobody is asked again: the come-backs since they were last seen all lie inside the history read. */
    public const int COME_BACK_UNTIL_DAYS = 30;

    /**
     * @param  list<PushKind>  $offered  the kinds switched on, that some device of the person still wants
     * @param  array{overtaken?: bool, newDuel?: bool, rematch?: bool, newestWaitingVote: ?CarbonImmutable, lastVotesWaiting: ?CarbonImmutable, lastSeen: ?CarbonImmutable, comeBacksSinceSeen: int, lastComeBack: ?CarbonImmutable}  $facts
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

    /** @param  array{overtaken?: bool, newDuel?: bool, rematch?: bool, newestWaitingVote: ?CarbonImmutable, lastVotesWaiting: ?CarbonImmutable, lastSeen: ?CarbonImmutable, comeBacksSinceSeen: int, lastComeBack: ?CarbonImmutable}  $facts */
    private static function due(PushKind $kind, array $facts, CarbonImmutable $now): bool
    {
        return match ($kind) {
            PushKind::Overtaken => $facts['overtaken'] ?? false,
            PushKind::NewDuel => $facts['newDuel'] ?? false,
            PushKind::Rematch => $facts['rematch'] ?? false,
            PushKind::VotesWaiting => $facts['newestWaitingVote'] !== null
                && $facts['newestWaitingVote']->lessThanOrEqualTo($now->subDay())
                && ($facts['lastVotesWaiting'] === null || $facts['lastVotesWaiting']->lessThan($facts['newestWaitingVote'])),
            PushKind::ComeBack => $facts['lastSeen'] !== null && $facts['lastSeen']->greaterThan($now->subDays(self::COME_BACK_UNTIL_DAYS)) && match ($facts['comeBacksSinceSeen']) {
                0 => $facts['lastSeen']->lessThanOrEqualTo($now->subDays(self::COME_BACK_FIRST_DAYS)),
                // Someone already a week away when the first went still gets the second four evenings later, never the
                // day after: counted in evenings, as planning starts an hour before the push and goes on after it.
                1 => $facts['lastSeen']->lessThanOrEqualTo($now->subDays(self::COME_BACK_LAST_DAYS))
                    && ($facts['lastComeBack'] === null || $facts['lastComeBack']->lessThanOrEqualTo($now->subDays(self::COME_BACK_LAST_DAYS - self::COME_BACK_FIRST_DAYS)->addHours(12))),
                default => false,
            },
            PushKind::TopOfDay => true,
            default => false,
        };
    }
}
