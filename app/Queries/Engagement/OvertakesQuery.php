<?php

namespace App\Queries\Engagement;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardScore;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

/**
 * Who passed members on the leaderboards since a moment (docs/architecture/
 * engagement.md, "Leaderboards") — what the "overtaken" push tells. Only what
 * still holds: on an active board, in its running period, by someone still
 * ahead; and only between active members, so a sanctioned or deleted account
 * is never named. A handful of queries a batch, however many members it has.
 */
final class OvertakesQuery
{
    /**
     * @param  list<int>  $userIds
     *                              Keyed by the member passed; each item: board_id, board_key, name, name_translations, by_user_id, by_username,
     *                              by_name, place (the member's now), at (the latest overtake by that passer), url (the board's page, or null).
     * @return array<int, list<array<string, mixed>>>
     */
    public function since(array $userIds, CarbonImmutable $since): array
    {
        $now = CarbonImmutable::now();
        $boards = EngagementBoard::query()->active()->get()
            ->mapWithKeys(fn (EngagementBoard $board): array => [$board->id => ['board' => $board, 'period' => $board->currentPeriod($now)]])
            ->filter(fn (array $entry): bool => $entry['period'] !== null);

        if ($userIds === [] || $boards->isEmpty()) {
            return [];
        }

        // The latest of each member's overtakes by each passer on each board's running period.
        $overtakes = EngagementBoardOvertake::query()->whereIn('user_id', $userIds)->where('at', '>', $since)->whereIn('board_id', $boards->keys())->get()
            ->filter(fn (EngagementBoardOvertake $row): bool => $row->period === $boards[$row->board_id]['period'])
            ->groupBy(fn (EngagementBoardOvertake $row): string => $row->user_id.'|'.$row->board_id.'|'.$row->by_user_id)
            ->map(fn ($rows) => $rows->sortByDesc('at')->first())
            ->filter()
            ->values();

        if ($overtakes->isEmpty()) {
            return [];
        }

        $people = $overtakes->pluck('user_id')->merge($overtakes->pluck('by_user_id'))->unique()->values();
        $members = User::query()->whereKey($people)->where('role', UserRole::User->value)->whereNull('anonymized_at')->where('status', UserStatus::Active->value)
            ->get(['id', 'username', 'display_name', 'name'])->keyBy('id');
        $scores = EngagementBoardScore::query()->whereIn('board_id', $boards->keys())->whereIn('user_id', $people)->get(['board_id', 'period', 'user_id', 'score'])
            ->filter(fn (EngagementBoardScore $row): bool => $row->period === $boards[$row->board_id]['period'])
            ->mapWithKeys(fn (EngagementBoardScore $row): array => [$row->board_id.'|'.$row->user_id => (int) $row->score]);
        $standing = $overtakes->filter(fn (EngagementBoardOvertake $row): bool => $members->has($row->user_id) && $members->has($row->by_user_id)
            && isset($scores[$row->board_id.'|'.$row->by_user_id], $scores[$row->board_id.'|'.$row->user_id])
            && $scores[$row->board_id.'|'.$row->by_user_id] > $scores[$row->board_id.'|'.$row->user_id]);
        $places = $this->places($standing->all(), $boards->all(), $scores->all());
        $result = [];

        foreach ($standing as $row) {
            $board = $boards[$row->board_id]['board'];
            $by = $members[$row->by_user_id];
            $result[(int) $row->user_id][] = [
                'board_id' => (int) $board->id,
                'board_key' => $board->key,
                'name' => $board->name,
                'name_translations' => is_array($board->name_translations) ? $board->name_translations : [],
                'by_user_id' => (int) $by->id,
                'by_username' => $by->username,
                'by_name' => (string) ($by->display_name ?: $by->name),
                'place' => $places[$row->board_id.'|'.$row->user_id],
                'at' => $row->at,
                'url' => Route::has('boards.show') ? route('boards.show', ['board' => $board->key]) : null,
            ];
        }

        return $result;
    }

    /**
     * Each member's place now on each board they were passed on: one more than the scores above theirs — one query a
     * board, of the scores at or above the lowest of the members asked about.
     *
     * @param  list<EngagementBoardOvertake>  $rows
     * @param  array<int, array{board: EngagementBoard, period: string}>  $boards
     * @param  array<string, int>  $scores
     * @return array<string, int>
     */
    private function places(array $rows, array $boards, array $scores): array
    {
        $places = [];

        foreach (collect($rows)->groupBy('board_id') as $boardId => $onBoard) {
            $mine = $onBoard->map(fn (EngagementBoardOvertake $row): int => $scores[$boardId.'|'.$row->user_id])->all();
            // Active members' scores, as a close places them.
            $above = EngagementBoardScore::query()->join('users', 'users.id', '=', 'engagement_board_scores.user_id')
                ->where('engagement_board_scores.board_id', $boardId)->where('engagement_board_scores.period', $boards[$boardId]['period'])
                ->where('engagement_board_scores.score', '>', min($mine))
                ->where('users.role', UserRole::User->value)->whereNull('users.anonymized_at')->where('users.status', UserStatus::Active->value)
                ->pluck('engagement_board_scores.score')->map(fn (mixed $score): int => (int) $score)->all();

            foreach ($onBoard as $row) {
                $score = $scores[$boardId.'|'.$row->user_id];
                $places[$boardId.'|'.$row->user_id] = 1 + count(array_filter($above, fn (int $other): bool => $other > $score));
            }
        }

        return $places;
    }
}
