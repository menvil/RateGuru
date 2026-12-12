<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementXpSettingsAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementLadder;
use App\Models\EngagementProfile;
use App\Models\EngagementXpGroup;
use App\Models\EngagementXpRule;
use App\Models\User;
use Closure;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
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
        $this->resetErrorBag();
    }

    #[On('save-engagement-levels')]
    public function save(): void
    {
        [$rules, $messages] = $this->validation();
        $validated = $this->validate($rules, $messages)['data'] ?? [];

        try {
            app(SaveEngagementXpSettingsAction::class)->handle($this->admin(), $this->changesIn($validated));
        } catch (CannotManageEngagementException $exception) {
            $this->dispatch('rg-admin-toast', message: $exception->getMessage(), tone: 'danger');

            return;
        }

        // The draft becomes what is stored now — this save, and what anyone else saved since the page was read.
        $this->data = $this->saved = self::draft();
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
        $cap = EngagementXpGroup::query()->where('key', EngagementXpGroup::GAMES)->first();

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
     * What Save checks, from what is saved rather than what a request sends, so nothing a request adds beside the
     * values is ever read: whole numbers in their range, a level's name, and each level from above the one before.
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
                $before = $this->data['levels'][$positions[$index - 1]]['threshold'] ?? null;

                if (is_numeric($before) && is_numeric($value) && (int) $value <= (int) $before) {
                    $fail('Enter more than '.number_format((int) $before).': each level starts above the one before.');
                }
            };
        }

        return [$rules, $messages];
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
        $changes = ['rules' => [], 'groups' => [], 'levels' => []];
        $signals = self::actionSignals();

        foreach ($validated['actions'] ?? [] as $key => $values) {
            foreach ($values as $field => $value) {
                if ((int) $value !== $this->saved['actions'][$key][$field]) {
                    $changes['rules'][$signals[$key]->value][$field] = $field === 'daily_limit' && (int) $value === 0 ? null : (int) $value;
                }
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
                $changes['rules'][$game]['options'][$key] = $value;
            }
        }

        foreach ($validated['duels'] ?? [] as $key => $value) {
            if ((int) $value !== $this->saved['duels'][$key]) {
                $changes['rules'][self::DUEL_XP[$key][0]->value]['xp'] = (int) $value;
            }
        }

        foreach ($validated['levels'] ?? [] as $position => $values) {
            $name = trim((string) $values['name']);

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
        $tab = self::tabOf($this->tab);
        $members = EngagementProfile::query()->count();
        $signals = self::actionSignals();

        return [
            'tab' => $tab,
            'actions' => array_map(fn (string $key): array => [
                'key' => $key,
                'label' => $signals[$key]->label(),
                'description' => $signals[$key]->description(),
                'once' => ! array_key_exists('daily_limit', $this->saved['actions'][$key]),
            ], array_keys($this->saved['actions'])),
            'members' => $members,
            'median' => self::medianLevel($members),
            // Counted only on their own tab: one count a level.
            'atLevel' => $tab === 'levels' ? self::membersAtLevels(array_keys($this->saved['levels']), $members) : [],
        ];
    }

    /**
     * The level of the member in the middle when every member with a level is ordered by it — the lower of the two
     * for an even count — or null while nobody has one.
     */
    private static function medianLevel(int $members): ?int
    {
        return $members === 0 ? null : (int) EngagementProfile::query()->orderBy('level')->offset(intdiv($members - 1, 2))->value('level');
    }

    /**
     * How many members are at each level, and their share of everyone with a level.
     *
     * @param  list<int>  $positions
     * @return array<int, array{members: int, share: string}>
     */
    private static function membersAtLevels(array $positions, int $total): array
    {
        $levels = [];

        foreach ($positions as $position) {
            $count = EngagementProfile::query()->where('level', $position)->count();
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
