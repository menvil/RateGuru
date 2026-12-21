<?php

namespace App\Queries\Engagement;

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
 * ahead; and only between the members a board ranks (EngagementBoard::ranked()),
 * so a sanctioned or deleted account is never named. A handful of queries a batch, however many members it has.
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
        $members = EngagementBoard::ranked(User::query()->whereKey($people))->get(['id', 'username', 'display_name', 'name'])->keyBy('id');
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
     * One pass as it stands now, for a push about it as it goes: the board still
     * active, the pass made on that day of the running period, both members
     * still ranked and the passer still ahead — with the member's place now.
     * Null once any of that no longer holds. A few queries, however large the
     * board.
     *
     * @return array<string, mixed>|null the keys since() gives an item
     */
    public function standing(int $userId, int $boardId, int $byUserId, string $day): ?array
    {
        $board = EngagementBoard::query()->active()->find($boardId);
        $period = $board?->currentPeriod(CarbonImmutable::now());

        if ($board === null || $period === null || ! EngagementBoardOvertake::query()->where('board_id', $boardId)->where('period', $period)
            ->where('user_id', $userId)->where('by_user_id', $byUserId)->where('day', $day)->exists()) {
            return null;
        }

        $members = EngagementBoard::ranked(User::query()->whereKey([$userId, $byUserId]))->get(['id', 'username', 'display_name', 'name'])->keyBy('id');
        $scores = EngagementBoardScore::query()->where('board_id', $boardId)->where('period', $period)->whereIn('user_id', [$userId, $byUserId])->pluck('score', 'user_id');

        if (! $members->has($userId) || ! $members->has($byUserId) || ! isset($scores[$userId], $scores[$byUserId]) || (int) $scores[$byUserId] <= (int) $scores[$userId]) {
            return null;
        }

        // The member's score read by the same statement that counts the scores above it, so a score the board's
        // recount moves in between can't give the push a place no snapshot of the board had. The passer at least
        // is above a member they passed: nothing above — the member's row gone, or no one ahead any more — is a
        // snapshot the pass no longer holds in.
        $above = EngagementBoard::rankedScores($boardId, $period)->where('engagement_board_scores.score', '>', EngagementBoardScore::query()
            ->from('engagement_board_scores', 'own')->select('own.score')
            ->where('own.board_id', $boardId)->where('own.period', $period)->where('own.user_id', $userId))->count();

        if ($above === 0) {
            return null;
        }

        $by = $members[$byUserId];

        return [
            'board_id' => (int) $board->id,
            'board_key' => $board->key,
            'name' => $board->name,
            'name_translations' => is_array($board->name_translations) ? $board->name_translations : [],
            'by_user_id' => (int) $by->id,
            'by_username' => $by->username,
            'by_name' => (string) ($by->display_name ?: $by->name),
            'place' => 1 + $above,
        ];
    }

    /**
     * Each member's place now on each board they were passed on: one more than the scores above theirs, counted in the
     * database — once a score, however many members asked about share it — never the board read whole.
     *
     * @param  list<EngagementBoardOvertake>  $rows
     * @param  array<int, array{board: EngagementBoard, period: string}>  $boards
     * @param  array<string, int>  $scores
     * @return array<string, int>
     */
    private function places(array $rows, array $boards, array $scores): array
    {
        $places = [];
        $counted = [];

        foreach ($rows as $row) {
            $boardId = (int) $row->board_id;
            $score = $scores[$boardId.'|'.$row->user_id];
            // The ranked accounts' scores above — the Personas filling the board too — as a close places them.
            $counted[$boardId.'|'.$score] ??= EngagementBoard::rankedScores($boardId, $boards[$boardId]['period'])
                ->where('engagement_board_scores.score', '>', $score)->count();
            $places[$boardId.'|'.$row->user_id] = 1 + $counted[$boardId.'|'.$score];
        }

        return $places;
    }
}
