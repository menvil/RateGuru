<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementXpSettingsAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementLadder;
use App\Models\EngagementXpGroup;
use App\Models\EngagementXpRule;
use App\Models\User;
use App\Queries\Engagement\EngagementLevelMembersQuery;
use Closure;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Engagement → Levels and XP (docs/admin/engagement.md): what each fact is
 * worth in XP, and the site's levels, drawn in Admin v2 over four tabs —
 * actions on the site, games, duels and the site's levels — and saved
 * together from the top bar through SaveEngagementXpSettingsAction.
 *
 * The draft is `data`; `saved` is what the server last saved, for the browser
 * to count unsaved changes. A daily limit or cap of 0 in the draft is none.
 * Only what the draft changed is written, so a value another administrator
 * saved meanwhile keeps theirs. A change applies from now on: saving never
 * counts anyone's XP again.
 *
 * @property-read array<int, int> $membersByLevel
 */
final class EngagementLevelsPage extends Page
{
    /** The tabs in order; the first is the default. */
    public const TABS = [
        'actions' => 'Actions on the site',
        'games' => 'Games',
        'duels' => 'Duels',
        'levels' => 'Site levels',
    ];

    /**
     * The Games tab's XP in a game, each with what it pays: a finished game's options (`finished`, `best`), its
     * rule's XP for a full score, and a perfect game's own rule.
     */
    public const GAME_XP = [
        'finished' => ['Finished the game', 'Every round played to the result, however it went. This is what taking part pays, even with nothing right.'],
        'full' => ['Full score', 'Paid by the score: a score of 70% gets 70% of it. Playing well is worth more than playing.'],
        'perfect' => ['Perfect game', 'Every round right, on top of the full score.'],
        'best' => ['Beat your own best', 'A better score than the member’s best in this game.'],
    ];

    /** The Games tab's replays and daily cap: a finished game's `replay_percent`, and the games group's cap. */
    public const GAME_LIMITS = [
        'replay_percent' => ['Replaying a version already finished', 'The member knows the answers by then, so the game gives this share of its XP, a perfect game included.'],
        'daily_cap' => ['Daily cap from games and duels', 'The most XP games and duels give a member in a day of their own. Past it they give none; the games are still recorded. 0 is no cap.'],
    ];

    /** The Duels tab: each duel's signal and what it pays. */
    public const DUEL_XP = [
        'won' => [EngagementSignal::DuelWon, 'Duel won', 'A duel won in a game, whoever the opponent was.'],
        'lost' => [EngagementSignal::DuelLost, 'Duel lost, every round played', 'Playing a duel through is worth something; one left early gives nothing.'],
    ];

    protected string $view = 'filament.pages.engagement-levels';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Levels and XP';

    protected static ?string $title = 'Levels and XP';

    protected static ?string $slug = 'engagement/levels';

    protected static ?int $navigationSort = 20;

    /** The open tab, in the address so a link or a reload opens it. Typed loosely: anything else opens the first. */
    #[Url(except: 'actions')]
    public mixed $tab = 'actions';

    /** @var array<string, mixed> the draft */
    public array $data = [];

    /** Why the last save was refused, kept on the page until the draft is saved or let go. */
    #[Locked]
    public ?string $refusal = null;

    /** @var array{actions: array<string, array{xp: int, daily_limit?: int}>, games: array<string, int>, duels: array<string, int>, levels: array<int, array{name: string, threshold: int}>} what is saved, as the draft holds it */
    #[Locked]
    public array $saved = ['actions' => [], 'games' => [], 'duels' => [], 'levels' => []];

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    public function mount(): void
    {
        $this->tab = self::tabOf($this->tab);
        $this->data = $this->saved = self::draft();
    }

    /** A tab that does not exist opens the first. */
    public function updatedTab(): void
    {
        $this->tab = self::tabOf($this->tab);
    }

    #[On('discard-engagement-levels')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->refusal = null;
        $this->resetErrorBag();
    }

    #[On('save-engagement-levels')]
    public function save(): void
    {
        $this->trimLevelNames();
        [$rules, $messages] = $this->validation();
        $validated = $this->validate($rules, $messages)['data'] ?? [];

        $sent = $this->data;
        $this->refusal = null;

        try {
            app(SaveEngagementXpSettingsAction::class)->handle($this->admin(), $this->changesIn($validated));
        } catch (CannotManageEngagementException $exception) {
            // Refused on the administrator's own row, or by the levels as another administrator left them: said in a
            // toast, and kept on the page until the draft is saved or let go — a toast is never the only record.
            $this->refusal = $exception->isNotAllowed() ? 'You can no longer manage Engagement.' : $exception->getMessage();
            $this->dispatch('rg-admin-toast', message: $this->refusal, tone: 'error');

            return;
        }

        // What is stored now — this save, and what anyone else saved since the page was read. The draft becomes it only
        // where it is still what was sent: an edit made while the save was on its way stays an unsaved change.
        $this->saved = self::draft();

        if ($this->data == $sent) {
            $this->data = $this->saved;
        }

        $this->dispatch('rg-admin-toast', message: 'XP rules saved. They apply from now on; XP already given stays.', tone: 'success');
    }

    /**
     * The draft of what is stored: the site's actions by their key on the page, in the order the signals are listed,
     * a finished game's values, the duels' and the site's levels by position. A value with no row behind it is left
     * out, and so is its field.
     *
     * @return array{actions: array<string, array{xp: int, daily_limit?: int}>, games: array<string, int>, duels: array<string, int>, levels: array<int, array{name: string, threshold: int}>}
     */
    private static function draft(): array
    {
        $rules = EngagementXpRule::query()->with('group')->get()->keyBy('signal');
        $draft = ['actions' => [], 'games' => [], 'duels' => [], 'levels' => []];

        foreach (EngagementSignal::cases() as $signal) {
            $rule = $rules->get($signal->value);

            if ($rule !== null && $rule->group->key === EngagementXpGroup::ACTIONS) {
                // Given once in an account's life: no daily limit to edit.
                $draft['actions'][self::actionKey($signal)] = $rule->once ? ['xp' => $rule->xp] : ['xp' => $rule->xp, 'daily_limit' => $rule->daily_limit ?? 0];
            }
        }

        $game = $rules->get(EngagementSignal::GameCompleted->value);
        $perfect = $rules->get(EngagementSignal::GamePerfect->value);
        $cap = $rules->first(fn (EngagementXpRule $rule): bool => $rule->group->key === EngagementXpGroup::GAMES)?->group;

        // As EvaluateEngagementAction reads them: an option not set gives nothing, a replay all of the XP.
        $draft['games'] = array_filter([
            'finished' => $game?->option('finished'),
            'full' => $game?->xp,
            'perfect' => $perfect?->xp,
            'best' => $game?->option('best'),
            'replay_percent' => $game?->option('replay_percent', 100),
            'daily_cap' => $cap === null ? null : ($cap->daily_cap ?? 0),
        ], fn (?int $value): bool => $value !== null);

        foreach (self::DUEL_XP as $key => [$signal]) {
            $rule = $rules->get($signal->value);

            if ($rule !== null) {
                $draft['duels'][$key] = $rule->xp;
            }
        }

        $ladder = EngagementLadder::query()->where('key', EngagementLadder::SITE)->first();

        foreach ($ladder === null ? [] : $ladder->steps as $step) {
            $draft['levels'][$step->position] = ['name' => $step->name, 'threshold' => $step->threshold];
        }

        return $draft;
    }

    /**
     * A level's name as it is checked, compared and saved: without the spaces around it, so a name of spaces alone is
     * none.
     */
    private function trimLevelNames(): void
    {
        foreach (array_keys($this->saved['levels']) as $position) {
            $name = $this->data['levels'][$position]['name'] ?? null;

            if (is_string($name)) {
                $this->data['levels'][$position]['name'] = trim($name);
            }
        }
    }

    /**
     * What Save checks, from what is saved rather than what a request sends, so nothing a request adds beside the
     * values is ever read: whole numbers in their range, a level's name, and each level between its neighbours.
     *
     * @return array{0: array<string, list<mixed>>, 1: array<string, string>}
     */
    private function validation(): array
    {
        $rules = [];
        $messages = [];
        $number = function (string $path, int $least, int $most, string $also = '') use (&$rules, &$messages): void {
            $rules[$path] = ['required', 'integer', "between:{$least},{$most}"];

            foreach (['required', 'integer', 'between'] as $rule) {
                $messages["{$path}.{$rule}"] = "Enter a whole number from {$least} to ".number_format($most).'.'.$also;
            }
        };

        foreach ($this->saved['actions'] as $key => $values) {
            $number("data.actions.{$key}.xp", 0, SaveEngagementXpSettingsAction::MOST_XP);

            if (array_key_exists('daily_limit', $values)) {
                $number("data.actions.{$key}.daily_limit", 0, SaveEngagementXpSettingsAction::MOST_DAILY_LIMIT, ' 0 is no limit.');
            }
        }

        foreach (array_keys($this->saved['games']) as $key) {
            match ($key) {
                'replay_percent' => $number("data.games.{$key}", 0, 100),
                'daily_cap' => $number("data.games.{$key}", 0, SaveEngagementXpSettingsAction::MOST_DAILY_CAP, ' 0 is no cap.'),
                default => $number("data.games.{$key}", 0, SaveEngagementXpSettingsAction::MOST_XP),
            };
        }

        foreach (array_keys($this->saved['duels']) as $key) {
            $number("data.duels.{$key}", 0, SaveEngagementXpSettingsAction::MOST_XP);
        }

        $positions = array_keys($this->saved['levels']);

        foreach ($positions as $index => $position) {
            $rules["data.levels.{$position}.name"] = ['required', 'string', 'max:'.SaveEngagementXpSettingsAction::NAME_LENGTH];
            $messages["data.levels.{$position}.name.required"] = 'Enter the level’s name.';
            $messages["data.levels.{$position}.name.string"] = 'Enter the level’s name.';
            $messages["data.levels.{$position}.name.max"] = 'Keep it to '.SaveEngagementXpSettingsAction::NAME_LENGTH.' characters or fewer.';

            // Level 1 starts at 0, so every member has a level: it is never edited.
            if ($index === 0) {
                continue;
            }

            $number("data.levels.{$position}.threshold", 1, SaveEngagementXpSettingsAction::MOST_THRESHOLD);
            $rules["data.levels.{$position}.threshold"][] = function (string $attribute, mixed $value, Closure $fail) use ($positions, $index): void {
                $reason = $this->thresholdOutOfOrder($positions, $index);

                if ($reason !== null) {
                    $fail($reason);
                }
            };
        }

        return [$rules, $messages];
    }

    /**
     * Why a level's threshold is out of order with a neighbour, said on the threshold that moved: a level raised to or
     * past the one after it is told to stay below it, one lowered to or under the one before it to stay above it.
     * Where both of a pair moved, or neither did, the upper one is told. Level 1 is never edited.
     *
     * @param  list<int>  $positions
     * @param  int<1, max>  $index  the level's place among them
     */
    private function thresholdOutOfOrder(array $positions, int $index): ?string
    {
        $at = function (int $position) use ($positions): ?int {
            $value = $position === $positions[0] ? $this->saved['levels'][$position]['threshold'] : ($this->data['levels'][$position]['threshold'] ?? null);

            return is_numeric($value) ? (int) $value : null;
        };
        $moved = fn (int $position): bool => $at($position) !== $this->saved['levels'][$position]['threshold'];
        $here = $positions[$index];
        $value = $at($here);

        if ($value === null) {
            return null;
        }

        $lower = $positions[$index - 1];
        $before = $at($lower);

        if ($before !== null && $value <= $before && ! ($moved($lower) && ! $moved($here))) {
            return 'Enter more than '.number_format($before).': each level starts above the one before.';
        }

        $upper = $positions[$index + 1] ?? null;
        $after = $upper === null ? null : $at($upper);

        if ($after !== null && $after <= $value && $moved($here) && ! $moved($upper)) {
            return 'Enter less than '.number_format($after).': each level starts below the one after.';
        }

        return null;
    }

    /**
     * The values the draft changed, in the shape SaveEngagementXpSettingsAction takes: rules by signal, the games'
     * cap, and the site's levels by position. A limit or a cap of 0 is none.
     *
     * @param  array<string, mixed>  $validated
     * @return array{rules: array<string, array{xp?: int, daily_limit?: int|null, options?: array<string, int>}>, groups: array<string, array{daily_cap?: int|null}>, levels: array<int, array{name?: string, threshold?: int}>}
     */
    private function changesIn(array $validated): array
    {
        /** @var array{rules: array<string, array{xp?: int, daily_limit?: int|null, options?: array<string, int>}>, groups: array<string, array{daily_cap?: int|null}>, levels: array<int, array{name?: string, threshold?: int}>} $changes */
        $changes = ['rules' => [], 'groups' => [], 'levels' => []];
        $signals = self::actionSignals();

        foreach ($validated['actions'] ?? [] as $key => $values) {
            if ((int) $values['xp'] !== $this->saved['actions'][$key]['xp']) {
                $changes['rules'][$signals[$key]->value]['xp'] = (int) $values['xp'];
            }

            // One given once in an account's life has no limit to edit.
            if (isset($this->saved['actions'][$key]['daily_limit'], $values['daily_limit']) && (int) $values['daily_limit'] !== $this->saved['actions'][$key]['daily_limit']) {
                $changes['rules'][$signals[$key]->value]['daily_limit'] = (int) $values['daily_limit'] === 0 ? null : (int) $values['daily_limit'];
            }
        }

        $game = EngagementSignal::GameCompleted->value;

        foreach ($validated['games'] ?? [] as $key => $value) {
            $value = (int) $value;

            if ($value === $this->saved['games'][$key]) {
                continue;
            }

            if ($key === 'full') {
                $changes['rules'][$game]['xp'] = $value;
            } elseif ($key === 'perfect') {
                $changes['rules'][EngagementSignal::GamePerfect->value]['xp'] = $value;
            } elseif ($key === 'daily_cap') {
                $changes['groups'][EngagementXpGroup::GAMES]['daily_cap'] = $value === 0 ? null : $value;
            } else {
                $changes['rules'][$game]['options'][(string) $key] = $value;
            }
        }

        foreach ($validated['duels'] ?? [] as $key => $value) {
            if ((int) $value !== $this->saved['duels'][$key]) {
                $changes['rules'][self::DUEL_XP[$key][0]->value]['xp'] = (int) $value;
            }
        }

        foreach ($validated['levels'] ?? [] as $position => $values) {
            $position = (int) $position;
            $name = (string) $values['name'];

            if ($name !== $this->saved['levels'][$position]['name']) {
                $changes['levels'][$position]['name'] = $name;
            }

            if (array_key_exists('threshold', $values) && (int) $values['threshold'] !== $this->saved['levels'][$position]['threshold']) {
                $changes['levels'][$position]['threshold'] = (int) $values['threshold'];
            }
        }

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $byLevel = $this->membersByLevel;
        $members = array_sum($byLevel);
        $signals = self::actionSignals();

        return [
            'tab' => self::tabOf($this->tab),
            'actions' => array_map(fn (string $key): array => [
                'key' => $key,
                'label' => $signals[$key]->label(),
                'description' => $signals[$key]->description(),
                'once' => ! array_key_exists('daily_limit', $this->saved['actions'][$key]),
            ], array_keys($this->saved['actions'])),
            'members' => $members,
            'median' => self::medianLevel($byLevel, $members),
            'atLevel' => self::membersAtLevels(array_keys($this->saved['levels']), $byLevel, $members),
        ];
    }

    /**
     * The members with XP at each level, lowest first: read once a request, in one query, for the header's figures
     * and the Site levels tab alike.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function membersByLevel(): array
    {
        return app(EngagementLevelMembersQuery::class)->byLevel();
    }

    /**
     * The level of the member in the middle when the members with XP are lined up by level — the lower of the two for
     * an even count — or null while nobody has XP.
     *
     * @param  array<int, int>  $byLevel  members by level, lowest first
     */
    private static function medianLevel(array $byLevel, int $members): ?int
    {
        $middle = intdiv($members + 1, 2);
        $counted = 0;

        foreach ($byLevel as $level => $count) {
            $counted += $count;

            if ($counted >= $middle) {
                return $level;
            }
        }

        return null;
    }

    /**
     * How many members with XP are at each level, and their share of all of them.
     *
     * @param  list<int>  $positions
     * @param  array<int, int>  $byLevel
     * @return array<int, array{members: int, share: string}>
     */
    private static function membersAtLevels(array $positions, array $byLevel, int $total): array
    {
        $levels = [];

        foreach ($positions as $position) {
            $count = $byLevel[$position] ?? 0;
            $share = $total === 0 ? 0 : 100 * $count / $total;

            $levels[$position] = [
                'members' => $count,
                'share' => match (true) {
                    $total === 0 => '—',
                    $count > 0 && $share < 1 => '<1%',
                    default => round($share).'%',
                },
            ];
        }

        return $levels;
    }

    /** The key a signal's action has on the page and in the draft: its value, a field name's safe characters only. */
    public static function actionKey(EngagementSignal $signal): string
    {
        return str_replace(['.', '_'], '-', $signal->value);
    }

    /** @return array<string, EngagementSignal> every signal by its key on the page */
    private static function actionSignals(): array
    {
        $signals = [];

        foreach (EngagementSignal::cases() as $signal) {
            $signals[self::actionKey($signal)] = $signal;
        }

        return $signals;
    }

    private static function tabOf(mixed $tab): string
    {
        return is_string($tab) && array_key_exists($tab, self::TABS) ? $tab : 'actions';
    }

    private function admin(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
