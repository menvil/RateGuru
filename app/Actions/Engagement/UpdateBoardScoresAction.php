<?php

namespace App\Actions\Engagement;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardScore;
use App\Models\User;
use App\Queries\Engagement\BoardScoreQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A member's scores on the active leaderboards' running periods, as their facts
 * stand (docs/architecture/engagement.md, "Leaderboards"), after their XP,
 * medals and quests: each board of their country, its score read again where
 * something it counts came since, and kept — the period just over too, while
 * it is not closed, for a fact of its last moments. A score that rose records who the member passed — every member whose
 * score was at or above their old one and is below the new, the nearest first,
 * a pair once a day — for the "overtaken" push (OvertakesQuery).
 */
final class UpdateBoardScoresAction
{
    /** The most members one rise records passing: the nearest, on a board of many. */
    public const int MOST_PASSED = 1000;

    public function __construct(private readonly BoardScoreQuery $scores) {}

    public function handle(User $user, CarbonImmutable $now): void
    {
        // An active member's: a sanctioned or deleted account holds no place.
        if ($user->role !== UserRole::User || $user->anonymized_at !== null || $user->status !== UserStatus::Active) {
            return;
        }

        $country = $user->signup_country ?? $user->visit_country;

        foreach (EngagementBoard::query()->active()->get() as $board) {
            // Not of its countries — or no longer, their country read again since — a member holds no score on it.
            if ($board->countries !== null && $board->countries !== [] && ! in_array($country, $board->countries, true)) {
                EngagementBoardScore::query()->where('board_id', $board->id)->where('user_id', $user->id)
                    ->whereIn('period', array_values(array_filter([$board->currentPeriod($now), $board->closingPeriod($now)])))->delete();

                continue;
            }

            // The running period, and the one just over while it may still take a fact of its last moments.
            foreach (array_filter([$board->currentPeriod($now), $board->closingPeriod($now)]) as $period) {
                $this->keep($board, (int) $user->id, $period, $now);
            }
        }
    }

    private function keep(EngagementBoard $board, int $userId, string $period, CarbonImmutable $now): void
    {
        $known = EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->where('user_id', $userId)->first();

        // Nothing the board counts came since the score was kept: no aggregate read, no lock.
        if ($known !== null && ! $this->scores->changedSince($board, $userId, $known->updated_at)) {
            return;
        }

        // The score read under the row's lock, as of a moment before the read: two runs for one member keep the later
        // count, and a fact written after that moment is read again next time.
        $readAt = CarbonImmutable::now()->utc();
        // Who was passed, on the running period alone: the push reads no other.
        $tellPassed = $period === $board->currentPeriod($now);

        DB::transaction(function () use ($board, $userId, $period, $now, $readAt, $tellPassed): void {
            // The member as they are now, held while the score is kept: an account deleted meanwhile, its scores gone
            // with it, is given none again.
            $holder = User::query()->whereKey($userId)->sharedLock()->first();

            if ($holder === null || $holder->role !== UserRole::User || $holder->anonymized_at !== null || $holder->status !== UserStatus::Active) {
                return;
            }

            $row = EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->where('user_id', $userId)->lockForUpdate()->first();

            if ($row === null) {
                $score = $this->scores->score($board, $userId, $period);

                // Made once, whichever of two runs gets there first; the other reads it then.
                if ($score === null || EngagementBoardScore::query()->insertOrIgnore(['board_id' => $board->id, 'period' => $period, 'user_id' => $userId, 'score' => $score, 'created_at' => $readAt, 'updated_at' => $readAt]) === 1) {
                    $score === null || ! $tellPassed || $this->passes($board, $userId, $period, null, $score, $now);

                    return;
                }

                $row = EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            }

            $score = $this->scores->score($board, $userId, $period);
            $old = (int) $row->score;

            if ($score === null) {
                $row->delete();

                return;
            }

            // A member's own: a row kept while they were a Persona filling the board is theirs from now.
            $row->forceFill(['score' => $score, 'persona' => false, 'updated_at' => $readAt])->save();

            if ($tellPassed && $score > $old) {
                $this->passes($board, $userId, $period, $old, $score, $now);
            }
        });
    }

    /**
     * The members a rise passed: at or above the old score and below the new, the nearest first. Members only: a Persona
     * filling the board has nobody to tell.
     */
    private function passes(EngagementBoard $board, int $userId, string $period, ?int $old, int $score, CarbonImmutable $now): void
    {
        $passed = EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->where('user_id', '!=', $userId)
            ->where('persona', false)
            ->where('score', '<', $score)
            ->when($old !== null, fn ($query) => $query->where('score', '>=', $old))
            ->orderByDesc('score')->limit(self::MOST_PASSED)->pluck('user_id');

        foreach ($passed->chunk(500) as $chunk) {
            EngagementBoardOvertake::query()->insertOrIgnore($chunk->map(fn (int $passedId): array => [
                'board_id' => $board->id,
                'period' => $period,
                'user_id' => $passedId,
                'by_user_id' => $userId,
                'day' => $now->utc()->format('Y-m-d'),
                'at' => $now->utc(),
            ])->values()->all());
        }
    }
}
