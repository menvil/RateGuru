<?php

namespace App\Livewire\Admin;

use App\Actions\Engagement\CloseBoardsAction;
use App\Enums\EngagementCount;
use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\EngagementSignalGroup;
use App\Enums\EngagementSignalStatus;
use App\Models\Category;
use App\Models\EngagementBoard;
use App\Models\EngagementCollection;
use App\Models\Game;
use App\Queries\Engagement\EngagementConditionPreviewQuery;
use App\Support\Engagement\Conditions\ConditionPeriod;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\QuestTasks;
use App\Support\Engagement\SiteFacts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Modelable;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * The condition editor (docs/admin/engagement.md, "Condition editor"): the
 * rows of a medal's — later a quest's or a challenge's — condition, each a
 * signal counted one of its ways against a threshold over a period, narrowed
 * by the details its facts carry; all or any of them, and rows of what must
 * not be true. The condition in words as it is built, what is wrong with a
 * row where something is, and about how many members meet it now with how
 * the first row's values spread, to choose a threshold by.
 *
 * Bound to its screen's condition (`wire:model`): the screen saves it. The
 * screen's value is what the editor starts from on the page — the binding
 * copies it in — so every request takes it as the editor holds it again
 * (`hydrate()`): a row for each, every field a row binds, one row where there
 * is none. Whether tiers set the first row's threshold follows the screen.
 */
class EngagementConditionEditor extends Component
{
    /** @var array{match: string, rows: list<array<string, mixed>>} */
    #[Modelable]
    public array $condition = ['match' => EngagementCondition::ALL, 'rows' => []];

    /** Whether tiers set the first row's threshold: a medal in tiers, as the screen says now. */
    #[Reactive]
    public bool $tiers = false;

    /**
     * Whether the rows are a quest's tasks: every one to be done — no "any", no rows of what must not be — each of a
     * signal a member can be asked to do (QuestTasks).
     */
    #[Reactive]
    public bool $tasks = false;

    /**
     * The period every row counts, where the screen sets it — a daily quest's day, a weekly one's week — or null.
     *
     * @var array<string, string>|null
     */
    #[Reactive]
    public ?array $period = null;

    /** The days a period of the last or the first days starts at. */
    private const array DAYS = ['rolling' => 30, 'signup' => 7];

    /** Where the lists a row can be narrowed by are held. */
    private const string FILTER_VALUES_KEY = 'engagement.condition_filter_values';

    /** The least number of facts a share is judged on, as a new row of accuracy starts. */
    private const int SAMPLE = 20;

    public const array PERIODS = [
        'all' => 'All time',
        'today' => 'Today',
        'week' => 'This week',
        'month' => 'This month',
        'rolling' => 'The last days',
        'signup' => 'The first days after sign-up',
        'season' => 'Between two dates',
    ];

    /** Whether the screen sets every row to count the member's days in a challenge: a challenge's tasks alone may. */
    private function inChallenge(): bool
    {
        return ($this->period['type'] ?? null) === ConditionPeriod::JOINED;
    }

    public function mount(): void
    {
        Gate::authorize('manage-engagement');
        $this->condition = $this->held(self::normalized($this->condition));
    }

    /**
     * The screen's condition as the editor holds it, whatever the screen handed over — for an administrator still
     * allowed to: what members it takes in is read on every request.
     */
    public function hydrate(): void
    {
        Gate::authorize('manage-engagement');
        $this->condition = $this->held(self::normalized($this->condition));
    }

    /**
     * A condition as this editor's mode holds it: a quest's tasks all to be done, none of what must not be; the
     * screen's period on every row where it sets one.
     *
     * @param  array{match: string, rows: list<array<string, mixed>>}  $condition
     * @return array{match: string, rows: list<array<string, mixed>>}
     */
    private function held(array $condition): array
    {
        if ($this->tasks) {
            $condition['match'] = EngagementCondition::ALL;
            $condition['rows'] = array_values(array_filter($condition['rows'], fn (array $row): bool => ! $row['not'])) ?: [self::row()];
            // A row of a signal no task can be is started again, its period kept.
            $condition['rows'] = array_map(fn (array $row): array => ($signal = EngagementSignal::tryFrom((string) $row['signal'])) !== null && QuestTasks::allows($signal, $this->inChallenge())
                ? $row : [...self::row(), 'period' => $row['period']], $condition['rows']);
            // A task is something done: at least once, never "at most" or "exactly", which doing nothing would meet.
            $condition['rows'] = array_map(fn (array $row): array => [...$row, 'op' => 'gte', 'value' => max(1, (int) $row['value'])], $condition['rows']);
        }

        if ($this->period !== null) {
            $condition['rows'] = array_map(fn (array $row): array => [...$row, 'period' => $this->period], $condition['rows']);
        }

        return $condition;
    }

    /**
     * A condition as the screen holds it, every field a row binds there: one row to start from where it has none.
     *
     * @param  array<mixed>  $given
     * @return array{match: string, rows: list<array<string, mixed>>}
     */
    public static function normalized(array $given): array
    {
        $rows = is_array($given['rows'] ?? null) ? array_values(array_filter($given['rows'], is_array(...))) : [];

        return [
            'match' => ($given['match'] ?? null) === EngagementCondition::ANY ? EngagementCondition::ANY : EngagementCondition::ALL,
            'rows' => $rows === [] ? [self::row()] : array_map(self::complete(...), $rows),
        ];
    }

    public function addRow(bool $not = false): void
    {
        if (count($this->condition['rows']) < EngagementCondition::MOST_ROWS && ! ($not && $this->tasks)) {
            $this->condition['rows'][] = $this->held(['match' => EngagementCondition::ALL, 'rows' => [self::row($not)]])['rows'][0];
        }
    }

    /** Removes a row, unless it is the last of what must be true. */
    public function removeRow(int $index): void
    {
        $rows = $this->condition['rows'];
        unset($rows[$index]);

        if (array_filter($rows, fn (array $row): bool => ! $row['not']) !== []) {
            $this->condition['rows'] = array_values($rows);
        }
    }

    /** A signal for a row: its way of counting and its details kept where the signal has them. */
    public function pickSignal(int $index, string $signal): void
    {
        $picked = EngagementSignal::tryFrom($signal);

        if ($picked === null || ! isset($this->condition['rows'][$index]) || ($this->tasks && ! QuestTasks::allows($picked, $this->inChallenge()))) {
            return;
        }

        $row = $this->condition['rows'][$index];
        $count = EngagementCount::tryFrom((string) $row['count']);
        $row['signal'] = $picked->value;
        $row['count'] = $count !== null && in_array($count, $picked->counts(), true) ? $count->value : $picked->counts()[0]->value;
        $row['filters'] = array_intersect_key($row['filters'], array_flip(array_map(fn (EngagementFilter $filter): string => $filter->value, $picked->filters())));
        $row['per_play'] = $row['per_play'] && $picked->countsPerPlay();
        $this->condition['rows'][$index] = self::counting($row, $this->isTierRow($index));
    }

    public function pickCount(int $index, string $count): void
    {
        if (isset($this->condition['rows'][$index]) && EngagementCount::tryFrom($count) !== null) {
            $this->condition['rows'][$index]['count'] = $count;
            $this->condition['rows'][$index] = self::counting($this->condition['rows'][$index], $this->isTierRow($index));
        }
    }

    public function pickPeriod(int $index, string $type): void
    {
        if (! isset($this->condition['rows'][$index]) || ! array_key_exists($type, self::PERIODS) || $this->period !== null) {
            return;
        }

        $today = CarbonImmutable::now()->utc();
        $this->condition['rows'][$index]['period'] = match ($type) {
            'rolling', 'signup' => ['type' => $type, 'days' => self::DAYS[$type]],
            'season' => ['type' => $type, 'from' => $today->format('Y-m-d'), 'to' => $today->addDays(29)->format('Y-m-d')],
            default => ['type' => $type],
        };
    }

    /** A detail to narrow a row by, as `detail|value`: one value a detail. */
    public function addFilter(int $index, string $choice): void
    {
        [$key, $value] = array_pad(explode('|', $choice, 2), 2, '');

        if (isset($this->condition['rows'][$index]) && EngagementFilter::tryFrom($key) !== null && $value !== '') {
            $this->condition['rows'][$index]['filters'][$key] = $value;
        }
    }

    public function removeFilter(int $index, string $key): void
    {
        unset($this->condition['rows'][$index]['filters'][$key]);
    }

    public function render(): View
    {
        $errors = [];
        $parsed = null;
        $tierRow = $this->tiers ? $this->tierRow() : null;

        // The row tiers climb counts at least each tier's threshold, whatever it said before tiers were chosen.
        if ($tierRow !== null) {
            $this->condition['rows'][$tierRow] = self::counting($this->condition['rows'][$tierRow], true);
        }

        foreach ($this->condition['rows'] as $index => $row) {
            try {
                ConditionRow::fromArray($row, $this->inChallenge());
            } catch (InvalidArgumentException $exception) {
                $errors[$index] = $exception->getMessage();
            }
        }

        if ($tierRow !== null && $this->condition['rows'][$tierRow]['count'] === EngagementCount::First->value) {
            $errors[$tierRow] = 'Tiers climb this row’s threshold: count it a way that can climb, not whether there is one at all.';
        }

        if ($errors === []) {
            try {
                $parsed = EngagementCondition::fromArray($this->condition, $this->inChallenge());
            } catch (InvalidArgumentException $exception) {
                $errors[-1] = $exception->getMessage();
            }
        }

        $preview = app(EngagementConditionPreviewQuery::class);
        // A challenge's tasks count each member's own days from joining: what members have done so far is no preview of
        // that, so none is shown.
        $first = $parsed === null || $this->inChallenge() ? null : collect($parsed->rows)->first(fn (ConditionRow $row): bool => ! $row->not);

        return view('livewire.admin.engagement-condition-editor', [
            'rows' => $this->condition['rows'],
            'tierRow' => $tierRow,
            'signals' => $this->tasks ? self::taskSignals($this->inChallenge()) : self::signals(),
            'filterValues' => self::filterValues(),
            'errorsByRow' => $errors,
            'summary' => $parsed?->describe($this->tiers ? 'each tier’s threshold' : null),
            // Tiers have a count each: the editor shows how the values spread, not one count.
            'matching' => $parsed === null || $this->tiers || $this->inChallenge() ? null : $preview->matching($parsed, CarbonImmutable::now()),
            'members' => $parsed === null ? null : $preview->members(),
            'histogram' => $first === null ? [] : $preview->histogram($first, CarbonImmutable::now()),
            'histogramRow' => $first,
        ]);
    }

    /**
     * The signals to pick from, by group: each with its label, what it is, how it may be counted, the details it
     * carries, and whether it is recorded yet.
     *
     * @return array<string, list<array{value: string, label: string, description: string, counts: array<string, string>, filters: list<string>, playable: bool, waiting: string|null}>>
     */
    public static function signals(): array
    {
        $groups = [];

        foreach (EngagementSignalGroup::cases() as $group) {
            foreach (EngagementSignal::cases() as $signal) {
                if ($signal->group() !== $group) {
                    continue;
                }

                $groups[$group->label()][] = [
                    'value' => $signal->value,
                    'label' => $signal->label(),
                    'description' => $signal->description(),
                    'counts' => collect($signal->counts())->mapWithKeys(fn (EngagementCount $count): array => [$count->value => $count->label()])->all(),
                    'filters' => array_map(fn (EngagementFilter $filter): string => $filter->value, $signal->filters()),
                    'playable' => $signal->countsPerPlay(),
                    'waiting' => $signal->status() === EngagementSignalStatus::Recorded ? null : $signal->status()->label(),
                ];
            }
        }

        return $groups;
    }

    /**
     * The signals a quest's or a challenge's task can be, by group (QuestTasks).
     *
     * @return array<string, list<array{value: string, label: string, description: string, counts: array<string, string>, filters: list<string>, playable: bool, waiting: string|null}>>
     */
    public static function taskSignals(bool $inChallenge = false): array
    {
        return collect(self::signals())
            ->map(fn (array $options): array => array_values(array_filter($options, fn (array $option): bool => QuestTasks::allows(EngagementSignal::from($option['value']), $inChallenge))))
            ->filter(fn (array $options): bool => $options !== [])
            ->all();
    }

    /**
     * The values a detail can be narrowed to, as the facts carry them: categories, games and collections by their
     * names, the kinds and outcomes of a round, the days away a return counts. A detail with no list yet is not
     * offered.
     *
     * Held a few minutes: the lists change seldom, and every change to a row draws the editor again.
     *
     * @return array<string, array{label: string, values: array<int|string, string>}> by filter, each value's name by the value: an id reads as a number
     */
    public static function filterValues(): array
    {
        return Cache::remember(self::FILTER_VALUES_KEY, 300, self::readFilterValues(...));
    }

    /** Read the lists again on the next draw: a collection was made, renamed or deleted. */
    public static function forgetFilterValues(): void
    {
        Cache::forget(self::FILTER_VALUES_KEY);
    }

    /** @return array<string, array{label: string, values: array<int|string, string>}> */
    private static function readFilterValues(): array
    {
        $values = [
            EngagementFilter::Category->value => Category::query()->ordered()->get(['id', 'name'])->mapWithKeys(fn (Category $category): array => [(string) $category->id => $category->name])->all(),
            EngagementFilter::Game->value => Game::query()->orderBy('internal_name')->get(['id', 'internal_name'])->mapWithKeys(fn (Game $game): array => [(string) $game->id => $game->internal_name])->all(),
            EngagementFilter::RoundType->value => ['crowd' => 'Against the crowd', 'objective' => 'With a right answer'],
            EngagementFilter::Outcome->value => ['right' => 'Right', 'wrong' => 'Wrong'],
            EngagementFilter::DaysAway->value => collect(SiteFacts::AWAY_DAYS)->mapWithKeys(fn (int $days): array => [(string) $days => $days.' days or more'])->all(),
            EngagementFilter::Collection->value => EngagementCollection::query()->orderBy('position')->get(['key', 'name'])->mapWithKeys(fn (EngagementCollection $collection): array => [$collection->key => $collection->name])->all(),
            EngagementFilter::Board->value => EngagementBoard::query()->orderBy('position')->orderBy('id')->get(['key', 'name'])->mapWithKeys(fn (EngagementBoard $board): array => [$board->key => $board->name])->all(),
            EngagementFilter::Top->value => collect(CloseBoardsAction::TOPS)->mapWithKeys(fn (int $top): array => [(string) $top => $top === 1 ? '1st' : "Top {$top}"])->all(),
        ];

        return collect($values)
            ->filter(fn (array $options): bool => $options !== [])
            ->map(fn (array $options, string $key): array => ['label' => (string) EngagementFilter::from($key)->label(), 'values' => $options])
            ->all();
    }

    /** @return array<string, mixed> */
    private static function row(bool $not = false): array
    {
        return self::complete(['signal' => EngagementSignal::VoteCast->value, 'count' => EngagementCount::Count->value, 'op' => 'gte', 'value' => 1, 'not' => $not]);
    }

    /**
     * A row with every field the editor binds: what a stored row leaves out where it is empty.
     *
     * @param  array<mixed>  $row
     * @return array<string, mixed>
     */
    private static function complete(array $row): array
    {
        $period = is_array($row['period'] ?? null) ? $row['period'] : [];

        return [
            'signal' => (string) ($row['signal'] ?? EngagementSignal::VoteCast->value),
            'count' => (string) ($row['count'] ?? EngagementCount::Count->value),
            'op' => (string) ($row['op'] ?? 'gte'),
            'value' => $row['value'] ?? 1,
            'period' => ['type' => (string) ($period['type'] ?? 'all'), ...array_intersect_key($period, array_flip(['days', 'from', 'to']))],
            'filters' => is_array($row['filters'] ?? null) ? array_map(strval(...), $row['filters']) : [],
            // Read as a row reads them: "false" is no, and what is neither yes nor no is no.
            'not' => ConditionRow::flagOf($row['not'] ?? false) ?? false,
            'sample' => $row['sample'] ?? null,
            'per_play' => ConditionRow::flagOf($row['per_play'] ?? false) ?? false,
        ];
    }

    /**
     * A row made right for its way of counting: whether there is one is at least once; a share is judged on a
     * least number of facts, and is a share.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function counting(array $row, bool $tierRow = false): array
    {
        // The row tiers climb: at least a threshold, counted a way the signal can climb — never whether there is one at
        // all. A signal counted no other way keeps it, and the row says why it cannot be the one tiers climb.
        if ($tierRow) {
            $climbing = array_values(array_filter(EngagementSignal::tryFrom((string) $row['signal'])?->counts() ?? [], fn (EngagementCount $count): bool => $count !== EngagementCount::First));

            if ($row['count'] === EngagementCount::First->value && $climbing !== []) {
                $row['count'] = $climbing[0]->value;
            }

            $row['op'] = 'gte';
        }

        if ($row['count'] === EngagementCount::First->value) {
            $row['op'] = 'gte';
            $row['value'] = 1;
        }

        if ($row['count'] === EngagementCount::Accuracy->value) {
            $row['sample'] = is_numeric($row['sample']) && (int) $row['sample'] > 0 ? (int) $row['sample'] : self::SAMPLE;
            $row['value'] = min(100, max(0, (int) $row['value']));
        } else {
            $row['sample'] = null;
        }

        return $row;
    }

    /**
     * What a row of whether there is one says, as its comparison reads: at least once, never — as a stored row may
     * say — or either way.
     *
     * @param  array<string, mixed>  $row
     */
    public static function firstSays(array $row): string
    {
        $value = (int) $row['value'];
        $meets = fn (int $counted): bool => match ((string) $row['op']) {
            'eq' => $counted === $value,
            'lte' => $counted <= $value,
            default => $counted >= $value,
        };

        return match (true) {
            $meets(1) && ! $meets(0) => $row['not'] ? 'happened' : 'at least once',
            $meets(0) && ! $meets(1) => $row['not'] ? 'never happened' : 'never',
            default => 'either way',
        };
    }

    /** The index of the row tiers climb: the first of what must be true. */
    private function tierRow(): ?int
    {
        foreach ($this->condition['rows'] as $index => $row) {
            if (! $row['not']) {
                return $index;
            }
        }

        return null;
    }

    private function isTierRow(int $index): bool
    {
        return $this->tiers && $this->tierRow() === $index;
    }
}
