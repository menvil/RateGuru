<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Exceptions\Analytics\InvalidFunnelException;

/**
 * One step of a funnel: what it is (FunnelStepType) and what it is narrowed
 * to — a post, a game and its version, what opened the sign-in dialog, a
 * medal and its level, how many days in a row, how many posts voted on, which
 * round, duel or step of the flow, what was done after a result, which day a
 * person came back on. As it is saved (toArray(), fromArray()), and as the
 * moments it is read from (conditions()). Pure.
 */
final readonly class FunnelStep
{
    /** @var array<string, list<string>> what each type can be narrowed to, by the names it is saved under */
    private const array REFINEMENTS = [
        'came_back' => ['from_day', 'to_day'],
        'voted' => ['post', 'rating', 'times'],
        'auth_opened' => ['trigger'],
        'medal_earned' => ['medal', 'level'],
        'streak_kept' => ['days'],
        'after_result' => ['did'],
        'round_reached' => ['at'],
        'duel_reached' => ['at', 'won'],
        'flow_step' => ['key'],
    ];

    /** @var array<string, array{0: AnalyticsStep, 1: string|null}> what can be done after a result, each as its moment and that moment's detail */
    public const array AFTER_RESULT = [
        'post' => [AnalyticsStep::GameLeft, 'post'],
        'feed' => [AnalyticsStep::GameLeft, 'feed'],
        'page' => [AnalyticsStep::GameLeft, 'page'],
        'next_game' => [AnalyticsStep::GameLeft, 'next_game'],
        'replay' => [AnalyticsStep::GameReplayed, null],
        'share' => [AnalyticsStep::ResultShared, null],
    ];

    /** The furthest day a person can come back on: as long as a funnel can give (FunnelWindow). */
    private const int MOST_DAYS = 90;

    /** The most levels a medal can have: a level or a higher one is any from it to this. */
    private const int MOST_LEVELS = 20;

    /** @param  array<string, int|string|bool>  $refinement  by name, those given alone */
    private function __construct(public FunnelStepType $type, private array $refinement = []) {}

    /** @param  array<string, int|string|bool|null>  $refinement */
    public static function of(FunnelStepType $type, array $refinement = []): self
    {
        return self::fromArray(['type' => $type->value, ...$refinement]);
    }

    /**
     * A step as it was saved.
     *
     * @param  array<array-key, mixed>  $saved
     *
     * @throws InvalidFunnelException
     */
    public static function fromArray(array $saved): self
    {
        $type = is_string($saved['type'] ?? null) ? FunnelStepType::tryFrom($saved['type']) : null;

        if ($type === null) {
            throw new InvalidFunnelException('Pick what the step is.');
        }

        $refinement = [];

        foreach (self::refinements($type) as $name) {
            $value = $saved[$name] ?? null;

            if (in_array($value, [null, '', false], true) || (in_array($name, ['rating', 'won'], true) && in_array($value, [0, '0'], true))) {
                continue;
            }

            $refinement[$name] = match ($name) {
                'trigger', 'key' => self::word($value),
                'did' => is_string($value) && isset(self::AFTER_RESULT[$value]) ? $value : throw new InvalidFunnelException('Pick what was done after the result.'),
                'rating', 'won' => $value === true || $value === 1 || $value === '1' ? true : throw new InvalidFunnelException('The step is narrowed to something it can’t be.'),
                default => self::number($value),
            };
        }

        // Once is what any step takes, and the day after the first a return can be on.
        foreach (['times', 'from_day'] as $name) {
            if (($refinement[$name] ?? null) === 1) {
                unset($refinement[$name]);
            }
        }

        self::check($type, $refinement);

        return new self($type, $refinement);
    }

    /** @return array<string, int|string|bool> */
    public function toArray(): array
    {
        return ['type' => $this->type->value, ...$this->refinement];
    }

    /** @return list<string> what a type can be narrowed to, by name */
    public static function refinements(FunnelStepType $type): array
    {
        return [
            ...self::REFINEMENTS[$type->value] ?? ($type->isPosts() ? ['post'] : []),
            ...($type->isGames() ? ['game', 'version'] : []),
        ];
    }

    public function numberOf(string $name): ?int
    {
        $value = $this->refinement[$name] ?? null;

        return is_int($value) ? $value : null;
    }

    public function wordOf(string $name): ?string
    {
        $value = $this->refinement[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /** Whether it is narrowed by a yes: to an answer to the rating question, or to a duel won. */
    public function is(string $name): bool
    {
        return ($this->refinement[$name] ?? false) === true;
    }

    /** On how many different posts it has to be done before it counts. */
    public function times(): int
    {
        return $this->numberOf('times') ?? 1;
    }

    /**
     * The days after the step before it a person may come back on: from
     * which, and to which — null for any later one. Null of a step that isn't
     * a return.
     *
     * @return array{0: int, 1: int|null}|null
     */
    public function returnDays(): ?array
    {
        return $this->type === FunnelStepType::CameBack ? [$this->numberOf('from_day') ?? 1, $this->numberOf('to_day')] : null;
    }

    /**
     * The moments the step is read from: any one of the conditions, each the
     * columns of analytics_moments with the values they may have.
     *
     * @return non-empty-list<array<'step'|'subject'|'version_id'|'detail', non-empty-list<int|string>>>
     */
    public function conditions(): array
    {
        $of = [];

        foreach (['post' => 'subject', 'game' => 'subject', 'medal' => 'subject', 'days' => 'subject', 'version' => 'version_id'] as $name => $column) {
            if (isset($this->refinement[$name])) {
                $of[$column] = [(int) $this->refinement[$name]];
            }
        }

        $moments = $this->moments();

        if ($this->type === FunnelStepType::CameBack) {
            return array_map(fn (string $moment): array => ['step' => [$moment]], $moments);
        }

        if ($this->type === FunnelStepType::AfterResult) {
            $detail = $this->didAfterResult()[1] ?? null;

            return [['step' => $moments, ...$of, ...($detail === null ? [] : ['detail' => [$detail]])]];
        }

        $detail = match ($this->type) {
            FunnelStepType::AuthOpened => isset($this->refinement['trigger']) ? [(string) $this->refinement['trigger']] : null,
            FunnelStepType::MedalEarned => isset($this->refinement['level']) ? array_map(strval(...), range((int) $this->refinement['level'], self::MOST_LEVELS)) : null,
            FunnelStepType::RoundReached => [(string) $this->refinement['at']],
            FunnelStepType::DuelReached => array_map(fn (string $end): string => $this->refinement['at'].':'.$end, isset($this->refinement['won']) ? ['won'] : ['won', 'lost']),
            FunnelStepType::FlowStep => [(string) $this->refinement['key']],
            default => null,
        };

        return [['step' => $moments, ...$of, ...($detail === null ? [] : ['detail' => $detail])]];
    }

    /** @return non-empty-list<string> the moments that can be the step as it is narrowed, each once */
    public function moments(): array
    {
        if (isset($this->refinement['rating'])) {
            return [AnalyticsStep::PostRated->value, AnalyticsStep::GuestRated->value];
        }

        $did = $this->didAfterResult();

        return $did !== null ? [$did[0]->value] : array_map(fn (AnalyticsStep $step): string => $step->value, $this->type->moments());
    }

    /** @return array{0: AnalyticsStep, 1: string|null}|null what was done after the result (AFTER_RESULT), where the step says */
    private function didAfterResult(): ?array
    {
        return isset($this->refinement['did']) ? self::AFTER_RESULT[(string) $this->refinement['did']] : null;
    }

    /** @param  array<string, int|string|bool>  $refinement */
    private static function check(FunnelStepType $type, array $refinement): void
    {
        $needs = match ($type) {
            FunnelStepType::StreakKept => ['days', 'Say how many days in a row.'],
            FunnelStepType::RoundReached => ['at', 'Say which round.'],
            FunnelStepType::DuelReached => ['at', 'Say which duel.'],
            FunnelStepType::FlowStep => ['key', 'Pick a step of the game’s flow.'],
            default => null,
        };

        if ($needs !== null && ! isset($refinement[$needs[0]])) {
            throw new InvalidFunnelException($needs[1]);
        }

        if (isset($refinement['version']) && ! isset($refinement['game'])) {
            throw new InvalidFunnelException('Pick the game the version is of.');
        }

        if (isset($refinement['level']) && (! isset($refinement['medal']) || $refinement['level'] > self::MOST_LEVELS)) {
            throw new InvalidFunnelException('Pick the medal and one of its levels.');
        }

        if (isset($refinement['times'], $refinement['post'])) {
            throw new InvalidFunnelException('One post is voted on once: count the posts, or pick one.');
        }

        if (isset($refinement['times'], $refinement['rating'])) {
            throw new InvalidFunnelException('Count the posts voted on, or an answer to the rating question.');
        }

        if (isset($refinement['times']) && $refinement['times'] > 100) {
            throw new InvalidFunnelException('Count up to 100 posts.');
        }

        if (max($refinement['from_day'] ?? 1, $refinement['to_day'] ?? 1) > self::MOST_DAYS) {
            throw new InvalidFunnelException('Count days to come back on up to '.self::MOST_DAYS.'.');
        }

        if (isset($refinement['to_day']) && $refinement['to_day'] < ($refinement['from_day'] ?? 1)) {
            throw new InvalidFunnelException('The last day to come back on is before the first.');
        }
    }

    private static function number(mixed $value): int
    {
        if ((is_int($value) || (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/D', $value) === 1)) && (int) $value > 0) {
            return (int) $value;
        }

        throw new InvalidFunnelException('A number of the step is not one that can be counted.');
    }

    private static function word(mixed $value): string
    {
        if (is_string($value) && preg_match('/^[A-Za-z0-9_.:-]{1,40}$/D', $value) === 1) {
            return $value;
        }

        throw new InvalidFunnelException('The step is narrowed to something it can’t be.');
    }
}
