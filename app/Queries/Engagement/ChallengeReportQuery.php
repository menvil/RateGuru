<?php

namespace App\Queries\Engagement;

use App\Actions\Engagement\CompleteChallengesAction;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A challenge's report (docs/admin/engagement.md, "Challenges"): who it was
 * shown to and who was kept out, who joined, did its tasks or ran out of time,
 * its prizes given, waiting, refused or missed, its seats, the share of
 * members who did its tasks once their time was up — and the overbooking that
 * share leaves room for — and its effect: the share of members shown it who
 * did its tasks in its days, against the share of those kept out who did the
 * same things anyway.
 */
final class ChallengeReportQuery
{
    /** How many members of each group its effect is judged on, the latest whose days are over. */
    public const int SAMPLE = 200;

    /**
     * @return array{shown: int, control: int, joined: int, doing: int, completed: int, expired: int, review: int, approved: int, rejected: int, missed: int, seats: int|null, seated: int, finishing: float|null, overbooking: int|null}
     */
    public function figures(EngagementChallenge $challenge): array
    {
        $entries = fn () => EngagementChallengeEntry::query()->where('challenge_id', $challenge->id);
        $prize = fn (string $state): int => $entries()->whereNotNull('completed_at')->where('prize', $state)->count();
        $completed = $entries()->whereNotNull('completed_at')->count();
        $expired = $entries()->whereNotNull('expired_at')->whereNull('completed_at')->count();
        // Of the members whose time is up — settled, their days over — the share who did its tasks: what fills its
        // prizes, entries overbooked. One who did them early is counted once their time is up too, as one still at it
        // may yet run out of it.
        $settledBy = CarbonImmutable::now()->subMinutes(CompleteChallengesAction::LATE_MINUTES)->utc();
        $doneInTime = $entries()->whereNotNull('completed_at')->where('due_at', '<=', $settledBy)->count();
        $finishing = $doneInTime + $expired > 0 ? $doneInTime / ($doneInTime + $expired) : null;

        return [
            'shown' => $entries()->where('group', EngagementChallengeEntry::SHOWN)->count(),
            'control' => $entries()->where('group', EngagementChallengeEntry::CONTROL)->count(),
            'joined' => $entries()->whereNotNull('joined_at')->count(),
            'doing' => $entries()->inPlay()->count(),
            'completed' => $completed,
            'expired' => $expired,
            'review' => $prize(EngagementChallengeEntry::IN_REVIEW),
            // Given — to an account since deleted too, its code kept as given.
            'approved' => $prize(EngagementChallengeEntry::APPROVED) + $challenge->codes()->givenAway()->count(),
            'rejected' => $prize(EngagementChallengeEntry::REJECTED),
            'missed' => $prize(EngagementChallengeEntry::MISSED),
            'seats' => $challenge->seats(),
            'seated' => $entries()->seated()->count(),
            'finishing' => $finishing,
            // 1 / finishing − 1 is those whose time ran out for each who did it: counted whole, never a float's 19.99… for 20.
            'overbooking' => $doneInTime === 0 || $challenge->prizes === 0 ? null
                : (int) min(EngagementChallenge::MOST_OVERBOOKING, intdiv(100 * $expired, $doneInTime)),
        ];
    }

    /**
     * Its effect, measured now: of the latest members of each group whose days from being shown it — or kept out — are
     * over, the share who did its tasks in those days. Null for a group with none yet. It reads each sampled member's
     * facts, so it is measured in the background (MeasureChallengeEffectJob), never as an editor is drawn.
     *
     * @return array{shown: float|null, control: float|null, measured: array{shown: int, control: int}}
     */
    public function measureEffect(EngagementChallenge $challenge, CarbonImmutable $now): array
    {
        try {
            $tasks = $challenge->parsedTasks();
        } catch (InvalidArgumentException) {
            return ['shown' => null, 'control' => null, 'measured' => ['shown' => 0, 'control' => 0]];
        }

        $conditions = app(EngagementConditionQuery::class);
        $measured = ['shown' => 0, 'control' => 0];
        $share = function (string $group) use ($challenge, $tasks, $now, $conditions, &$measured): ?float {
            $entries = EngagementChallengeEntry::query()->with('user')->where('challenge_id', $challenge->id)->where('group', $group)
                ->where('seen_at', '<=', $now->subDays($challenge->days)->utc())->orderByDesc('seen_at')->orderByDesc('id')->limit(self::SAMPLE)->get();

            $measured[$group === EngagementChallengeEntry::SHOWN ? 'shown' : 'control'] = $entries->count();

            if ($entries->isEmpty()) {
                return null;
            }

            $did = $entries->filter(function (EngagementChallengeEntry $entry) use ($challenge, $tasks, $conditions): bool {
                $due = $entry->seen_at->addDays($challenge->days);

                return $conditions->met($entry->user, $tasks, $due, [$entry->seen_at, $due]);
            })->count();

            return $did / $entries->count();
        };

        $shown = $share(EngagementChallengeEntry::SHOWN);
        $control = $share(EngagementChallengeEntry::CONTROL);

        // How many were measured in each group: the latest SAMPLE at most.
        return ['shown' => $shown, 'control' => $control, 'measured' => $measured];
    }
}
