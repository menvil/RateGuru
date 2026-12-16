<?php

namespace App\Support\Engagement;

use App\Models\EngagementBoard;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementBoardScore;
use App\Models\User;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Builder;

/**
 * The leaderboards as members see them (docs/architecture/engagement.md,
 * "Leaderboards"): a board's name in their language, its running period and
 * how long it has left, its standings — active members and the Personas
 * filling it, ties sharing a place — the viewer's own place, and the periods
 * closed before.
 */
final class SiteBoards
{
    /** How many places a board's page shows. */
    public const int SHOWN = 50;

    /** How many closed periods a board's page lists. */
    public const int CLOSED = 6;

    public function name(EngagementBoard $board): string
    {
        return TranslatableField::resolve($board->name_translations, $board->name);
    }

    /** A score as a reader reads it: points, a share to one decimal, XP. */
    public static function score(EngagementBoard $board, int $score): string
    {
        return match ($board->measure) {
            EngagementBoard::ACCURACY => number_format($score / 100, 1).'%',
            EngagementBoard::XP => number_format($score).' XP',
            default => number_format($score),
        };
    }

    /** How long a period has left, in the reader's language; null for all time. */
    public static function endsIn(EngagementBoard $board, string $period, CarbonImmutable $now): ?string
    {
        $end = $board->bounds($period)[1];

        if ($end === null) {
            return null;
        }

        // Montenegrin as Carbon knows it: Serbian Latin as written in Montenegro.
        $locale = app()->getLocale() === 'cnr' ? 'sr_Latn_ME' : app()->getLocale();

        return CarbonInterval::seconds(max(60, $end->getTimestamp() - $now->getTimestamp()))->cascade()->locale($locale)->forHumans(['parts' => 2, 'join' => true]);
    }

    /**
     * The running period's first places, and the viewer's own where they are further down; how many play it, the
     * Personas filling it counted, and how many of them are members.
     *
     * @return array{rows: list<array{place: int, user: User, score: string, mine: bool}>, mine: array{place: int, score: string}|null, players: int, members: int}
     */
    public function standings(EngagementBoard $board, string $period, ?User $viewer, bool $avatars = true): array
    {
        $scores = self::ranked($board, $period);
        $top = (clone $scores)->orderByDesc('engagement_board_scores.score')->orderBy('engagement_board_scores.user_id')->limit(self::SHOWN)
            ->get(['engagement_board_scores.user_id', 'engagement_board_scores.score']);
        // What a name reads beside it on the page: its picture, its level and its title — the level and title always, as
        // the admin's standings show names too.
        $users = User::query()->whereKey($top->pluck('user_id'))->with(['engagementProfile', 'shownTitle'])
            ->when($avatars, fn ($query) => $query->with('avatarAsset.variants'))->get()->keyBy('id');
        $rows = [];
        $place = 0;
        $previous = null;

        foreach ($top->values() as $index => $row) {
            if ((int) $row->score !== $previous) {
                $place = $index + 1;
                $previous = (int) $row->score;
            }

            $rows[] = ['place' => $place, 'user' => $users[$row->user_id], 'score' => self::score($board, (int) $row->score), 'mine' => $viewer?->id === (int) $row->user_id];
        }

        $own = collect($rows)->contains('mine', true) ? null : $this->own($board, $period, $viewer);

        return ['rows' => $rows, 'mine' => $own, 'players' => (clone $scores)->count(), 'members' => EngagementBoard::rankedScores($board, $period, membersOnly: true)->count()];
    }

    /**
     * How many play a board's period, and the viewer's place: what the list of boards shows, without its standings.
     *
     * @return array{players: int, place: int|null}
     */
    public function summary(EngagementBoard $board, string $period, ?User $viewer): array
    {
        return ['players' => self::ranked($board, $period)->count(), 'place' => $this->own($board, $period, $viewer)['place'] ?? null];
    }

    /**
     * The viewer's place and score, where the board ranks them and they have a score.
     *
     * @return array{place: int, score: string}|null
     */
    private function own(EngagementBoard $board, string $period, ?User $viewer): ?array
    {
        $own = $viewer === null ? null : self::ranked($board, $period)->where('engagement_board_scores.user_id', $viewer->id)->value('engagement_board_scores.score');

        return $own === null ? null : [
            'place' => 1 + self::ranked($board, $period)->where('engagement_board_scores.score', '>', (int) $own)->count(),
            'score' => self::score($board, (int) $own),
        ];
    }

    /**
     * The periods closed before, newest first: each with its winners — every member in first place — and how many it
     * placed.
     *
     * @return list<array{period: string, winners: list<User>, score: string|null, members: int, players: int}>
     */
    public function closed(EngagementBoard $board): array
    {
        $periods = EngagementBoardPeriod::query()->where('board_id', $board->id)->orderByDesc('closed_at')->limit(self::CLOSED)->get();
        $firsts = EngagementBoardPlace::query()->where('board_id', $board->id)->whereIn('period', $periods->pluck('period'))->where('place', 1)->get()->groupBy('period');
        // Named only while the board would still rank them: a winner sanctioned since is not named.
        $users = EngagementBoard::ranked(User::query()->whereKey($firsts->flatten()->pluck('user_id')))->get()->keyBy('id');

        return $periods->map(fn (EngagementBoardPeriod $closed): array => [
            'period' => $closed->period,
            'winners' => $firsts->get($closed->period, collect())->map(fn (EngagementBoardPlace $place): ?User => $users->get($place->user_id))->filter()->values()->all(),
            'score' => ($first = $firsts->get($closed->period)?->first()) === null ? null : self::score($board, (int) $first->score),
            'members' => (int) $closed->members,
            // Everyone it placed, the Personas filling it too: as a running period's players are counted on its page.
            'players' => EngagementBoardPlace::query()->where('board_id', $board->id)->where('period', $closed->period)->count(),
        ])->values()->all();
    }

    /** @return Builder<EngagementBoardScore> a period's scores of the accounts the board ranks (EngagementBoard::ranked()) */
    private static function ranked(EngagementBoard $board, string $period): Builder
    {
        return EngagementBoard::rankedScores($board, $period);
    }
}
