<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Actions\Engagement\Concerns\MakesEngagementRecords;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\EngagementBoard;
use App\Models\EngagementMedal;
use App\Models\Game;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Makes, saves and duplicates leaderboards from Engagement → Leaderboards
 * (docs/admin/engagement.md, "Leaderboards"), the administrator read again
 * under lock. A board starts as a draft; once switched on, what its scores
 * and periods are made of — its game, measure, least rounds, period and
 * countries — stays, and a copy in a new draft is how it changes. Its name,
 * awards, status and how long Personas fill it still change.
 */
final class SaveEngagementBoardAction
{
    use LocksEngagementAdministrator;
    use MakesEngagementRecords;

    /** What a board switched on keeps: its scores and periods are made of them. */
    private const array KEPT = ['game_id', 'measure', 'min_rounds', 'period', 'starts_on', 'ends_on', 'countries'];

    /** The most awards a board gives at a close. */
    public const int MOST_AWARDS = 5;

    /** How many members a new board waits for before its Personas leave it: a page of standings. */
    public const int PERSONAS_UNTIL = 50;

    public function create(User $admin): EngagementBoard
    {
        return self::offered(DB::transaction(function () use ($admin): EngagementBoard {
            $this->lockAdministrator($admin);

            return self::madeWithFreeKey(EngagementBoard::class, 'New leaderboard', 'board', fn (string $key): EngagementBoard => EngagementBoard::query()->create([
                'key' => $key,
                'name' => 'New leaderboard',
                'measure' => EngagementBoard::POINTS,
                'period' => EngagementBoard::WEEK,
                'personas_until' => self::PERSONAS_UNTIL,
                'status' => EngagementBoard::DRAFT,
                'position' => (int) EngagementBoard::query()->max('position') + 1,
            ]));
        }));
    }

    /**
     * @param  array{name: string, status: string, game_id: int|null, measure: string, min_rounds: int, period: string, starts_on: string|null, ends_on: string|null, countries: list<string>|null, personas_until: int, awards: list<array{up_to: int, medal: string}>}  $values
     *
     * @throws CannotManageEngagementException
     */
    public function handle(User $admin, EngagementBoard $board, array $values): EngagementBoard
    {
        return self::offered(DB::transaction(function () use ($admin, $board, $values): EngagementBoard {
            $this->lockAdministrator($admin);
            $current = EngagementBoard::query()->lockForUpdate()->find($board->id) ?? throw CannotManageEngagementException::because('The leaderboard is no longer there.');

            try {
                $checked = self::checked($values, array_column($current->awards ?? [], 'medal'));
            } catch (InvalidArgumentException $exception) {
                throw CannotManageEngagementException::because($exception->getMessage());
            }

            if ($current->status !== EngagementBoard::DRAFT) {
                if ($checked['status'] === EngagementBoard::DRAFT) {
                    throw CannotManageEngagementException::because('A leaderboard switched on stays active or archived: duplicate it into a draft to change it.');
                }

                foreach (self::KEPT as $field) {
                    $stored = in_array($field, ['starts_on', 'ends_on'], true) ? $current->{$field}?->format('Y-m-d') : $current->{$field};

                    if ($stored != $checked[$field]) {
                        throw CannotManageEngagementException::because('A leaderboard switched on keeps its game, measure, period and countries: duplicate it into a draft to change them.');
                    }
                }
            }

            $current->fill($checked)->save();

            return $current;
        }));
    }

    public function duplicate(User $admin, EngagementBoard $board): EngagementBoard
    {
        return self::offered(DB::transaction(function () use ($admin, $board): EngagementBoard {
            $this->lockAdministrator($admin);
            $name = Str::limit($board->name, 52, '').' (copy)';

            return self::madeWithFreeKey(EngagementBoard::class, $name, 'board', fn (string $key): EngagementBoard => EngagementBoard::query()->create([
                ...$board->only(['game_id', 'measure', 'min_rounds', 'period', 'starts_on', 'ends_on', 'countries', 'personas_until', 'awards']),
                'key' => $key,
                'name' => $name,
                'status' => EngagementBoard::DRAFT,
                'position' => (int) EngagementBoard::query()->max('position') + 1,
            ]));
        }));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $kept  the keys of the medals the board awards already
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function checked(array $values, array $kept = []): array
    {
        $name = trim((string) $values['name']);
        $period = (string) $values['period'];
        $measure = (string) $values['measure'];

        if ($name === '' || mb_strlen($name) > 60) {
            throw new InvalidArgumentException('A name is 1 to 60 characters.');
        }

        if (! in_array($values['status'], [EngagementBoard::DRAFT, EngagementBoard::ACTIVE, EngagementBoard::ARCHIVED], true)) {
            throw new InvalidArgumentException('A leaderboard is a draft, active or archived.');
        }

        if (! array_key_exists($measure, EngagementBoard::MEASURES) || ! array_key_exists($period, EngagementBoard::PERIODS)) {
            throw new InvalidArgumentException('Choose what it ranks by and its period.');
        }

        $game = $values['game_id'] === null ? null : (int) $values['game_id'];

        if ($game !== null && ! Game::query()->whereKey($game)->exists()) {
            throw new InvalidArgumentException('Choose a game, or all games.');
        }

        if ($measure === EngagementBoard::ACCURACY && $game === null) {
            throw new InvalidArgumentException('Accuracy is a game’s: choose the game.');
        }

        $rounds = (int) $values['min_rounds'];

        if ($rounds < 1 || $rounds > 10_000) {
            throw new InvalidArgumentException('The least rounds is 1 to 10,000.');
        }

        [$from, $to] = $period === EngagementBoard::SEASON ? [self::day($values['starts_on'] ?? null), self::day($values['ends_on'] ?? null)] : [null, null];

        if ($period === EngagementBoard::SEASON && ($from === null || $to === null || $from > $to)) {
            throw new InvalidArgumentException('A season runs from one day to the same or a later one.');
        }

        $countries = array_values(array_unique(array_map(fn (mixed $code): string => strtoupper(trim((string) $code)), $values['countries'] ?? [])));
        $countries = array_values(array_filter($countries, fn (string $code): bool => $code !== ''));

        foreach ($countries as $code) {
            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                throw new InvalidArgumentException("A country is its two letters, as DE or FR: {$code} is not one.");
            }
        }

        $personas = (int) ($values['personas_until'] ?? 0);

        if ($personas < 0 || $personas > 10_000) {
            throw new InvalidArgumentException('Personas fill a board until 0 to 10,000 members play.');
        }

        $awards = [];

        if (count($values['awards'] ?? []) > self::MOST_AWARDS) {
            throw new InvalidArgumentException('A leaderboard gives '.self::MOST_AWARDS.' awards at most.');
        }

        foreach ($values['awards'] ?? [] as $award) {
            $upTo = (int) ($award['up_to'] ?? 0);
            $medal = EngagementMedal::query()->where('key', (string) ($award['medal'] ?? ''))->first();

            if ($upTo < 1 || $upTo > 10_000) {
                throw new InvalidArgumentException('An award goes to places 1 to 10,000.');
            }

            // A medal archived since it was chosen stays where it was — a close passes over it — so the board still saves.
            if ($medal === null || ($medal->status === EngagementMedal::ARCHIVED && ! in_array($medal->key, $kept, true)) || $medal->type === EngagementMedal::TIERS) {
                throw new InvalidArgumentException('An award is a medal given once, or each week or month, not archived.');
            }

            $awards[] = ['up_to' => $upTo, 'medal' => $medal->key];
        }

        return [
            'name' => $name,
            'status' => $values['status'],
            'game_id' => $game,
            'measure' => $measure,
            'min_rounds' => $rounds,
            'period' => $period,
            'starts_on' => $from,
            'ends_on' => $to,
            'countries' => $countries === [] ? null : $countries,
            'personas_until' => $personas,
            'awards' => $awards === [] ? null : $awards,
        ];
    }

    /** A board saved, and the condition editor told: it offers the boards by name. */
    private static function offered(EngagementBoard $board): EngagementBoard
    {
        EngagementConditionEditor::forgetFilterValues();

        return $board;
    }
}
