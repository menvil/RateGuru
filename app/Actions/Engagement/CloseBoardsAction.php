<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardOvertake;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Closes the leaderboards' periods that are over (docs/architecture/
 * engagement.md, "Leaderboards"), every hour, half an hour past their end: the
 * places fixed — an active member's, and a Persona's filling the board, ties
 * sharing a place — the period's record kept and its scores let go; then the
 * members' first TOP_FACTS places told as facts for medals' conditions
 * (`board.placed`, and `board.top` for each of 1st, top 3, top 10, top 100 a
 * place is within) and the board's medals given to members, taken up again
 * where a run stopped. Who passed whom is kept
 * KEEP_OVERTAKES days after a period closes, KEEP_RUNNING on a running one.
 */
final class CloseBoardsAction
{
    /** The places told as facts: a condition about a place is about the first ones. */
    public const int TOP_FACTS = 100;

    /** The tops a place can be within, for `board.top`. */
    public const array TOPS = [1, 3, 10, 100];

    public const int KEEP_OVERTAKES = 7;

    public const int KEEP_RUNNING = 14;

    public function __construct(
        private readonly RecordEngagementFactAction $facts,
        private readonly AwardMedalsAction $medals,
        private readonly GiveTitlesAction $titles,
    ) {}

    /** @return int the periods closed */
    public function handle(CarbonImmutable $now): int
    {
        $closed = 0;

        foreach (EngagementBoard::query()->where('status', '!=', EngagementBoard::DRAFT)->where('period', '!=', EngagementBoard::ALL)->get() as $board) {
            // A board that fails is reported and passed over: the others close, and it is tried again next hour.
            try {
                // Archived: no longer ranked — what it had not closed is let go, never placed by scores it stopped keeping.
                if ($board->status === EngagementBoard::ARCHIVED) {
                    EngagementBoardScore::query()->where('board_id', $board->id)->delete();
                }

                // Oldest first, so a holder title ends with the latest period's winners.
                foreach (EngagementBoardScore::query()->where('board_id', $board->id)->distinct()->orderBy('period')->pluck('period') as $period) {
                    if ($board->isOver((string) $period, $now) && $this->close($board, (string) $period, $now)) {
                        $closed++;
                    }
                }

                // A period closed whose telling stopped part of the way: taken up again where it stopped.
                foreach (EngagementBoardPeriod::query()->where('board_id', $board->id)->whereNull('told_at')->orderBy('period')->pluck('period') as $period) {
                    $this->tell($board, (string) $period, $now);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->letGo($now);

        return $closed;
    }

    /** The places of a period over fixed, once: its record, the places of active members and Personas filling it, ties sharing one, its scores let go. */
    private function close(EngagementBoard $board, string $period, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($board, $period, $now): bool {
            if (EngagementBoardPeriod::query()->insertOrIgnore(['board_id' => $board->id, 'period' => $period, 'closed_at' => $now->utc(), 'members' => 0]) === 0) {
                return false;
            }

            // The accounts a board ranks only (EngagementBoard::ranked()): a sanctioned or deleted account holds no place;
            // the Personas filling it hold theirs, so a member's place is the one they saw.
            // Read a row at a time and written five hundred at a time: a board of many is never held in memory whole.
            $scores = EngagementBoard::rankedScores($board, $period)
                ->orderByDesc('engagement_board_scores.score')
                ->orderBy('engagement_board_scores.user_id')
                ->select(['engagement_board_scores.user_id', 'engagement_board_scores.score', 'engagement_board_scores.persona', 'users.role'])
                ->cursor();
            $places = [];
            $place = 0;
            $index = 0;
            $previous = null;
            // How many members it placed: the Personas filling it are not counted.
            $members = 0;

            foreach ($scores as $row) {
                // Ties share a place, and the next after them is counted past them: 1, 2, 2, 4.
                if ($row->score !== $previous) {
                    $place = $index + 1;
                    $previous = $row->score;
                }

                $index++;
                $members += ! $row->persona && $row->getAttribute('role') === UserRole::User->value ? 1 : 0;
                $places[] = ['board_id' => $board->id, 'period' => $period, 'user_id' => (int) $row->user_id, 'place' => $place, 'score' => (int) $row->score, 'created_at' => $now->utc()];

                if (count($places) === 500) {
                    EngagementBoardPlace::query()->insertOrIgnore($places);
                    $places = [];
                }
            }

            if ($places !== []) {
                EngagementBoardPlace::query()->insertOrIgnore($places);
            }

            EngagementBoardPeriod::query()->where('board_id', $board->id)->where('period', $period)->update(['members' => $members]);
            EngagementBoardScore::query()->where('board_id', $board->id)->where('period', $period)->delete();

            return true;
        });
    }

    /**
     * A closed period's first places told as facts, dated at its last moment — TOP_FACTS of them — and the board's
     * medals given to every place they are for. Each fact and medal is written once, so telling again where it stopped
     * repeats nothing; the period is marked told when every one was.
     */
    private function tell(EngagementBoard $board, string $period, CarbonImmutable $now): void
    {
        $end = $board->bounds($period)[1];
        $at = $end === null ? $now : $end->subSecond();
        $awards = collect($board->awards ?? [])->map(fn (array $award): array => [
            'up_to' => (int) ($award['up_to'] ?? 0),
            'medal' => EngagementMedal::query()->where('key', (string) ($award['medal'] ?? ''))->first(),
        ])->filter(fn (array $award): bool => $award['up_to'] > 0 && $award['medal'] !== null && $award['medal']->status !== EngagementMedal::ARCHIVED && $award['medal']->type !== EngagementMedal::TIERS);
        $deepest = max(self::TOP_FACTS, (int) $awards->max('up_to'));

        EngagementBoardPlace::query()->where('board_id', $board->id)->where('period', $period)->where('place', '<=', $deepest)->orderBy('place')
            ->chunkById(500, function ($places) use ($board, $period, $at, $now, $awards): void {
                $users = User::query()->whereKey($places->pluck('user_id'))->get()->keyBy('id');

                foreach ($places as $row) {
                    $user = $users->get($row->user_id);

                    // A Persona filling the board holds its place, and the members below count it, but no fact or medal is its.
                    if (! $user instanceof User || $user->role !== UserRole::User) {
                        continue;
                    }

                    $place = (int) $row->place;

                    if ($place <= self::TOP_FACTS) {
                        $this->facts->record($user, EngagementSignal::BoardPlaced, EngagementSubject::of('board', $board->key, 'period', $period), $at, $place, [EngagementFilter::Board->value => $board->key]);

                        foreach (self::TOPS as $top) {
                            if ($place <= $top) {
                                $this->facts->record($user, EngagementSignal::BoardTop, EngagementSubject::of('board', $board->key, 'period', $period, 'top', $top), $at, $place, [
                                    EngagementFilter::Board->value => $board->key,
                                    EngagementFilter::Top->value => (string) $top,
                                ]);
                            }
                        }
                    }

                    foreach ($awards as $award) {
                        if ($place <= $award['up_to']) {
                            $medal = $award['medal'];
                            // A repeated medal's week or month is the board's period's, by its UTC days.
                            $medalPeriod = $medal->type === EngagementMedal::REPEAT ? AwardMedalsAction::period($medal, $at->utc()->format('Y-m-d')) : '';
                            $this->medals->give($user, $medal, 0, $medalPeriod, $now, EngagementMedalAward::FROM_BOARD);
                        }
                    }
                }
            });

        // The titles its places unlock: a holder title passing to the period's winners. Titles that cannot be given are
        // reported, and the period still told: its facts and medals never wait on them.
        try {
            $this->titles->forPlaces($board, $period, $now);
        } catch (Throwable $exception) {
            report($exception);
        }

        EngagementBoardPeriod::query()->where('board_id', $board->id)->where('period', $period)->update(['told_at' => $now->utc()]);
    }

    /**
     * Who passed whom, once no push is planned from it: a period closed more than KEEP_OVERTAKES days ago, and on a
     * board's running period — all time, a long season — anything older than KEEP_RUNNING days.
     */
    private function letGo(CarbonImmutable $now): void
    {
        EngagementBoardPeriod::query()->where('closed_at', '<', $now->subDays(self::KEEP_OVERTAKES))->get(['board_id', 'period'])
            ->each(fn (EngagementBoardPeriod $closed) => EngagementBoardOvertake::query()->where('board_id', $closed->board_id)->where('period', $closed->period)->delete());
        EngagementBoardOvertake::query()->where('at', '<', $now->subDays(self::KEEP_RUNNING))->delete();
    }
}
