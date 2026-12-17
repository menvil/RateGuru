<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Actions\Engagement\Concerns\MakesEngagementRecords;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Support\Engagement\Conditions\ConditionPeriod;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\QuestRewards;
use App\Support\Engagement\QuestTasks;
use App\Support\Geo\Countries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Makes, saves and duplicates challenges from Engagement → Challenges
 * (docs/admin/engagement.md, "Challenges"), the administrator read again under
 * lock. A challenge starts as a draft. Once members were entered in it — shown
 * it or kept out — what they were entered on stays: who it is for, its days,
 * tasks, reward, control group, opening and prize, and once one joined, its
 * rules; its prizes only grow. Members are entered under the challenge's lock
 * too (OfferChallengesAction), so a save and an entry never cross. Its name, description, closing, overbooking and
 * status still change, never back to a draft; a copy in a new draft is how
 * the rest changes.
 */
final class SaveEngagementChallengeAction
{
    use LocksEngagementAdministrator;
    use MakesEngagementRecords;

    /** What a challenge members were entered in keeps. */
    private const array KEPT = ['audience', 'days', 'tasks', 'rewards', 'control', 'opens_at', 'prize'];

    public function __construct(private readonly PassChallengePrizeOnAction $passOn) {}

    /** The longest description and rules, in characters. */
    public const int MOST_DESCRIPTION = 300;

    public const int MOST_RULES = 2000;

    /** The most prizes one challenge has. */
    public const int MOST_PRIZES = 100_000;

    /** A new challenge: a draft opening tomorrow for everyone, ten votes in a week for 100 XP, without a prize. */
    public function create(User $admin): EngagementChallenge
    {
        return DB::transaction(function () use ($admin): EngagementChallenge {
            $this->lockAdministrator($admin);
            $name = 'New challenge';

            return self::madeWithFreeKey(EngagementChallenge::class, $name, 'challenge', fn (string $key): EngagementChallenge => EngagementChallenge::query()->create([
                'key' => $key,
                'name' => $name,
                'status' => EngagementChallenge::DRAFT,
                'opens_at' => CarbonImmutable::now()->utc()->addDay()->startOfDay(),
                'closes_at' => CarbonImmutable::now()->utc()->addDays(31)->startOfDay(),
                'days' => 7,
                'audience' => ['who' => EngagementChallenge::EVERYONE, 'away_days' => 30, 'countries' => []],
                'tasks' => ['match' => EngagementCondition::ALL, 'rows' => [[
                    'signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 10, 'period' => ['type' => ConditionPeriod::JOINED],
                ]]],
                'rewards' => [['type' => QuestRewards::XP, 'xp' => 100]],
                'prizes' => 0,
            ]));
        });
    }

    /**
     * @param  array{name: string, description: string|null, rules: string|null, status: string, opens_at: string|null, closes_at: string|null, days: int, audience: array{who: string, away_days: int, countries: list<string>}, tasks: array<string, mixed>, rewards: list<array<string, mixed>>, prize: string|null, prizes: int, overbooking: int, control: int}  $values
     *
     * @throws CannotManageEngagementException
     */
    public function handle(User $admin, EngagementChallenge $challenge, array $values): EngagementChallenge
    {
        return DB::transaction(function () use ($admin, $challenge, $values): EngagementChallenge {
            $this->lockAdministrator($admin);
            $current = EngagementChallenge::query()->lockForUpdate()->find($challenge->id) ?? throw CannotManageEngagementException::because('The challenge is no longer there.');

            try {
                // The medal it gives already stays, whatever became of it since: a challenge can still be renamed or paused.
                $checked = self::checked($values, QuestRewards::medalKeys($current->rewards ?? []));
            } catch (InvalidArgumentException $exception) {
                throw CannotManageEngagementException::because($exception->getMessage());
            }

            $entries = EngagementChallengeEntry::query()->where('challenge_id', $current->id);

            if ($current->status === EngagementChallenge::FINISHED && $checked['status'] !== EngagementChallenge::FINISHED) {
                throw CannotManageEngagementException::because('A finished challenge stays finished: duplicate it to run it again.');
            }

            if ((clone $entries)->exists()) {
                self::keep($current, $checked, (clone $entries)->whereNotNull('joined_at')->exists());
            }

            $more = (int) $checked['prizes'] - (int) $current->prizes;
            $current->fill($checked)->save();

            // Prizes added go first to those who did it once they had run out, earliest first, as a prize refused does —
            // never to whoever does it next instead.
            for ($added = 0; $added < $more; $added++) {
                if (! $this->passOn->handle((int) $current->id)) {
                    break;
                }
            }

            return $current;
        });
    }

    /** A copy of a challenge in a new draft, to change what one members were entered in keeps, or to run it again. */
    public function duplicate(User $admin, EngagementChallenge $challenge): EngagementChallenge
    {
        return DB::transaction(function () use ($admin, $challenge): EngagementChallenge {
            $this->lockAdministrator($admin);
            $name = Str::limit($challenge->name, 72, '').' (copy)';

            return self::madeWithFreeKey(EngagementChallenge::class, $name, 'challenge', fn (string $key): EngagementChallenge => EngagementChallenge::query()->create([
                // Its texts' translations too: running it again keeps every language its rules and prize were in.
                ...$challenge->only(['description', 'description_translations', 'rules', 'rules_translations', 'opens_at', 'closes_at', 'days', 'audience', 'tasks', 'rewards', 'prize', 'prize_translations', 'prizes', 'overbooking', 'control']),
                'key' => $key,
                'name' => $name,
                'status' => EngagementChallenge::DRAFT,
            ]));
        });
    }

    /**
     * What members were entered on stays — joined, its rules too — and its prizes only grow, so never fall below those
     * given out.
     *
     * @param  array<string, mixed>  $checked
     *
     * @throws CannotManageEngagementException
     */
    private static function keep(EngagementChallenge $current, array $checked, bool $joined): void
    {
        if ($checked['status'] === EngagementChallenge::DRAFT) {
            throw CannotManageEngagementException::because('Members were shown this challenge, so it stays live, paused or finished: duplicate it into a draft to change it.');
        }

        foreach (self::KEPT as $field) {
            if (self::comparable($current, $field) !== self::comparableValue($field, $checked[$field])) {
                throw CannotManageEngagementException::because('Members were shown this challenge, so who it is for, its days, tasks, reward, control group, opening and prize stay: duplicate it into a draft to change them.');
            }
        }

        if ($joined && trim((string) $current->rules) !== trim((string) $checked['rules'])) {
            throw CannotManageEngagementException::because('Members joined on these rules, so they stay: duplicate it into a draft to change them.');
        }

        // Members joined believing there are as many: the prizes only grow.
        if ($checked['prizes'] < $current->prizes) {
            throw CannotManageEngagementException::because("Members were shown it with {$current->prizes} prizes: they can grow, never fall.");
        }

        if (($current->prizes > 0) !== ($checked['prizes'] > 0)) {
            throw CannotManageEngagementException::because('Members were shown this challenge with its prize, or without one: that stays.');
        }
    }

    /** A kept field as stored, read the way a save reads it — so a save of what was there compares equal. */
    private static function comparable(EngagementChallenge $challenge, string $field): string
    {
        return self::comparableValue($field, match ($field) {
            'opens_at' => $challenge->opens_at?->utc()->format('Y-m-d H:i'),
            'audience' => self::readAs(fn (): array => self::audience($challenge->audience ?? []), $challenge->audience),
            'tasks' => self::readAs(fn (): array => self::tasks($challenge->tasks), $challenge->tasks),
            'rewards' => self::readAs(fn (): array => QuestRewards::checked($challenge->rewards ?? [], QuestRewards::medalKeys($challenge->rewards ?? [])), $challenge->rewards),
            default => $challenge->getAttribute($field),
        });
    }

    /**
     * A stored value read through a save's own check, or as it is where that check no longer takes it.
     *
     * @param  callable(): array<mixed>  $read
     * @return array<mixed>|null
     */
    private static function readAs(callable $read, mixed $stored): ?array
    {
        try {
            return $read();
        } catch (InvalidArgumentException) {
            return is_array($stored) ? $stored : null;
        }
    }

    private static function comparableValue(string $field, mixed $value): string
    {
        if ($field === 'opens_at' && $value instanceof CarbonImmutable) {
            $value = $value->utc()->format('Y-m-d H:i');
        }

        return (string) json_encode(is_array($value) ? self::sorted($value) : $value);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keptMedals  the medal the challenge gives already
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function checked(array $values, array $keptMedals = []): array
    {
        $name = trim((string) $values['name']);
        $description = trim((string) ($values['description'] ?? ''));
        $rules = trim((string) ($values['rules'] ?? ''));
        $prize = trim((string) ($values['prize'] ?? ''));
        $status = (string) $values['status'];

        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('A name is 1 to 80 characters.');
        }

        if (mb_strlen($description) > self::MOST_DESCRIPTION || mb_strlen($rules) > self::MOST_RULES || mb_strlen($prize) > 120) {
            throw new InvalidArgumentException('A description is at most '.self::MOST_DESCRIPTION.' characters, the rules '.number_format(self::MOST_RULES).', the prize 120.');
        }

        if (! in_array($status, EngagementChallenge::STATUSES, true)) {
            throw new InvalidArgumentException('A challenge is a draft, live, paused or finished.');
        }

        $opens = self::moment($values['opens_at'] ?? null);
        $closes = self::moment($values['closes_at'] ?? null);

        if ($opens !== null && $closes !== null && $closes->lte($opens)) {
            throw new InvalidArgumentException('It closes after it opens.');
        }

        $days = (int) $values['days'];
        $prizes = (int) $values['prizes'];
        $overbooking = (int) $values['overbooking'];
        $control = (int) $values['control'];

        if ($days < 1 || $days > EngagementChallenge::MOST_DAYS) {
            throw new InvalidArgumentException('A member has 1 to '.EngagementChallenge::MOST_DAYS.' days to do its tasks.');
        }

        if ($prizes < 0 || $prizes > self::MOST_PRIZES || $overbooking < 0 || $overbooking > EngagementChallenge::MOST_OVERBOOKING || $control < 0 || $control > EngagementChallenge::MOST_CONTROL) {
            throw new InvalidArgumentException('Prizes are 0 to '.number_format(self::MOST_PRIZES).', overbooking 0 to '.EngagementChallenge::MOST_OVERBOOKING.' %, the control group 0 to '.EngagementChallenge::MOST_CONTROL.' %.');
        }

        // Every challenge has rules members accept as they join — saying they are 18 or older — and a prize says what it
        // is, before it can go live.
        if ($status !== EngagementChallenge::DRAFT && ($rules === '' || ($prizes > 0 && $prize === ''))) {
            throw new InvalidArgumentException('A challenge has rules members accept as they join, and a prize says what it is, before it goes live.');
        }

        // A reward everyone who does it gets, which its notice to the member says is theirs — and a prize, for the
        // first, where it has one: checked() refuses none.
        $rewards = QuestRewards::checked(is_array($values['rewards'] ?? null) ? $values['rewards'] : [], $keptMedals);

        if ($status !== EngagementChallenge::DRAFT && $opens === null) {
            throw new InvalidArgumentException('A challenge goes live with the moment it opens.');
        }

        return [
            'name' => $name,
            'description' => $description === '' ? null : $description,
            'rules' => $rules === '' ? null : $rules,
            'status' => $status,
            'opens_at' => $opens,
            'closes_at' => $closes,
            'days' => $days,
            'audience' => self::audience(is_array($values['audience'] ?? null) ? $values['audience'] : []),
            'tasks' => self::tasks(is_array($values['tasks'] ?? null) ? $values['tasks'] : []),
            'rewards' => $rewards,
            'prize' => $prizes > 0 && $prize !== '' ? $prize : null,
            'prizes' => $prizes,
            'overbooking' => $prizes > 0 ? $overbooking : 0,
            'control' => $control,
        ];
    }

    /**
     * @param  array<string, mixed>  $audience
     * @return array{who: string, away_days: int, countries: list<string>}
     *
     * @throws InvalidArgumentException
     */
    private static function audience(array $audience): array
    {
        $who = (string) ($audience['who'] ?? EngagementChallenge::EVERYONE);
        $away = (int) ($audience['away_days'] ?? 30);
        $countries = array_values(array_unique(array_map(fn (mixed $code): string => strtoupper(trim((string) $code)), is_array($audience['countries'] ?? null) ? $audience['countries'] : [])));

        if (! in_array($who, EngagementChallenge::AUDIENCES, true)) {
            throw new InvalidArgumentException('A challenge is for everyone, new members, or members away.');
        }

        if ($away < 1 || $away > 365) {
            throw new InvalidArgumentException('Members away are away 1 to 365 days.');
        }

        foreach ($countries as $code) {
            if (! Countries::has($code)) {
                throw new InvalidArgumentException("[{$code}] is not a country code: two letters, as US or DE.");
            }
        }

        return ['who' => $who, 'away_days' => $away, 'countries' => $countries];
    }

    /**
     * Its tasks: every row something a member is asked to do, at least once, counted in their days in the challenge.
     *
     * @param  array<string, mixed>  $tasks
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function tasks(array $tasks): array
    {
        $condition = EngagementCondition::fromArray($tasks, joined: true);

        foreach ($condition->rows as $row) {
            if ($row->not || ! QuestTasks::allows($row->signal, inChallenge: true)) {
                throw new InvalidArgumentException('A task is something a member is asked to do: '.$row->signal->label().' cannot be one.');
            }

            if ($row->op !== 'gte' || $row->value < 1) {
                throw new InvalidArgumentException('A task asks for at least one of something: '.$row->signal->label().' at least 1 or more.');
            }
        }

        $rows = array_map(fn (ConditionRow $row): array => [...$row->toArray(), 'period' => ['type' => ConditionPeriod::JOINED]], $condition->rows);

        return (new EngagementCondition(EngagementCondition::ALL, array_map(fn (array $row): ConditionRow => ConditionRow::fromArray($row, true), $rows)))->toArray();
    }

    private static function moment(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->utc()->startOfMinute();
        } catch (\Throwable) {
            throw new InvalidArgumentException('A moment is a day and a time, as 2026-12-24 09:00.');
        }
    }
}
