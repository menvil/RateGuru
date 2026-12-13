<?php

namespace App\Queries\Engagement;

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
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

    /** How long a challenge's effect is held: judging it reads each member's facts. */
    private const int HELD_FOR = 600;

    /**
     * @return array{shown: int, control: int, joined: int, doing: int, completed: int, expired: int, review: int, approved: int, rejected: int, missed: int, seats: int|null, seated: int, finishing: float|null, overbooking: int|null}
     */
    public function figures(EngagementChallenge $challenge): array
    {
        $entries = fn () => EngagementChallengeEntry::query()->where('challenge_id', $challenge->id);
        $prize = fn (string $state): int => $entries()->whereNotNull('completed_at')->where('prize', $state)->count();
        $completed = $entries()->whereNotNull('completed_at')->count();
        $expired = $entries()->whereNotNull('expired_at')->whereNull('completed_at')->count();
        // Of the members whose time is up, the share who did its tasks: what fills its prizes, entries overbooked.
        $finishing = $completed + $expired > 0 ? $completed / ($completed + $expired) : null;

        return [
            'shown' => $entries()->where('group', EngagementChallengeEntry::SHOWN)->count(),
            'control' => $entries()->where('group', EngagementChallengeEntry::CONTROL)->count(),
            'joined' => $entries()->whereNotNull('joined_at')->count(),
            'doing' => $entries()->inPlay()->count(),
            'completed' => $completed,
            'expired' => $expired,
            'review' => $prize(EngagementChallengeEntry::IN_REVIEW),
            'approved' => $prize(EngagementChallengeEntry::APPROVED),
            'rejected' => $prize(EngagementChallengeEntry::REJECTED),
            'missed' => $prize(EngagementChallengeEntry::MISSED),
            'seats' => $challenge->seats(),
            'seated' => $entries()->seated()->count(),
            'finishing' => $finishing,
            'overbooking' => $finishing === null || $finishing <= 0 || $challenge->prizes === 0 ? null
                : (int) min(EngagementChallenge::MOST_OVERBOOKING, max(0, floor((1 / $finishing - 1) * 100))),
        ];
    }

    /**
     * Its effect: of the latest members of each group whose days from being shown it — or kept out — are over, the
     * share who did its tasks in those days. Null for a group with none yet.
     *
     * @return array{shown: float|null, control: float|null, sample: int}
     */
    public function effect(EngagementChallenge $challenge, CarbonImmutable $now): array
    {
        // Held by the challenge alone: what it is judged on stays once members were entered, so a save changes nothing.
        return Cache::remember("engagement.challenge_effect.{$challenge->id}", self::HELD_FOR, function () use ($challenge, $now): array {
            try {
                $tasks = $challenge->parsedTasks();
            } catch (InvalidArgumentException) {
                return ['shown' => null, 'control' => null, 'sample' => self::SAMPLE];
            }

            $share = function (string $group) use ($challenge, $tasks, $now): ?float {
                $entries = EngagementChallengeEntry::query()->with('user')->where('challenge_id', $challenge->id)->where('group', $group)
                    ->where('seen_at', '<=', $now->subDays($challenge->days)->utc())->orderByDesc('seen_at')->orderByDesc('id')->limit(self::SAMPLE)->get()
                    ->filter(fn (EngagementChallengeEntry $entry): bool => $entry->user instanceof User);

                if ($entries->isEmpty()) {
                    return null;
                }

                $did = $entries->filter(function (EngagementChallengeEntry $entry) use ($challenge, $tasks): bool {
                    $due = $entry->seen_at->addDays($challenge->days);

                    return app(EngagementConditionQuery::class)->met($entry->user, $tasks, $due, [$entry->seen_at, $due]);
                })->count();

                return $did / $entries->count();
            };

            return ['shown' => $share(EngagementChallengeEntry::SHOWN), 'control' => $share(EngagementChallengeEntry::CONTROL), 'sample' => self::SAMPLE];
        });
    }
}
