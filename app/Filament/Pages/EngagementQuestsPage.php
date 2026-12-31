<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementQuestAction;
use App\Enums\EngagementSignal;
use App\Enums\EngagementSignalGroup;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementQuest;
use App\Models\EngagementQuestOffer;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\QuestRewards;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Engagement → Quests (docs/admin/engagement.md, "Quests"): the quests of one
 * kind at a time — their tasks, reward, when they are offered or to whom, how
 * many members completed them in the last 7 days, and their status — and a new
 * one of the kind open, made as a draft.
 */
final class EngagementQuestsPage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-quests';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Quests';

    protected static ?string $title = 'Quests';

    protected static ?string $slug = 'engagement/quests';

    protected static ?int $navigationSort = 45;

    /** The kind shown, in the address. Typed loosely: anything else shows daily quests. */
    #[Url(except: EngagementQuest::DAILY)]
    public mixed $kind = EngagementQuest::DAILY;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /** The list's item stays the one in the navigation, and in the breadcrumb, on a quest's own page. */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), EngagementQuestPage::getRouteName()];
    }

    public function mount(): void
    {
        $this->updatedKind();
    }

    public function updatedKind(): void
    {
        $this->kind = is_string($this->kind) && array_key_exists($this->kind, EngagementQuest::KINDS) ? $this->kind : EngagementQuest::DAILY;
    }

    /** A new quest of the kind shown, from the top bar's Create quest: a draft, opened. */
    #[On('create-quest')]
    public function create(): void
    {
        try {
            $quest = app(SaveEngagementQuestAction::class)->create($this->engagementAdmin(), (string) $this->kind);
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        } catch (InvalidArgumentException) {
            return;
        }

        $this->redirect(EngagementQuestPage::getUrl(['quest' => $quest->key]));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $since = CarbonImmutable::now()->subDays(7);
        // Counted in the database: a week of a daily quest is a row a member a day.
        $quests = EngagementQuest::query()->withCount(['offers as done' => fn ($query) => $query->where('completed_at', '>=', $since)])->orderBy('position')->orderBy('id')->get();
        // A quest of games: one a task of which is played in a game or a duel.
        $games = $quests->filter(fn (EngagementQuest $quest): bool => collect(is_array($quest->tasks['rows'] ?? null) ? $quest->tasks['rows'] : [])
            ->contains(fn (mixed $row): bool => is_array($row) && in_array(EngagementSignal::tryFrom((string) ($row['signal'] ?? ''))?->group(), [EngagementSignalGroup::Games, EngagementSignalGroup::Duels], true)))
            ->modelKeys();

        return [
            'kinds' => collect(EngagementQuest::KINDS)->map(fn (string $label, string $kind): array => [
                'id' => $kind,
                'label' => $label,
                'count' => $quests->where('kind', $kind)->count(),
                'href' => self::getUrl($kind === EngagementQuest::DAILY ? [] : ['kind' => $kind]),
                'attributes' => ['x-on:click' => "if (! (\$event.metaKey || \$event.ctrlKey || \$event.shiftKey || \$event.altKey)) { \$event.preventDefault(); \$wire.\$set('kind', '{$kind}') }"],
            ])->values()->all(),
            'rows' => $quests->where('kind', $this->kind)->map(fn (EngagementQuest $quest): array => [
                'name' => $quest->name,
                'href' => EngagementQuestPage::getUrl(['quest' => $quest->key]),
                'tasks' => self::tasksIn($quest),
                'reward' => QuestRewards::describe($quest->rewards),
                'when' => self::when($quest),
                'done' => (int) $quest->getAttribute('done'),
                'status' => $quest->status,
            ])->values()->all(),
            'completed' => (int) $quests->sum('done'),
            'fromGames' => $games === [] ? 0 : EngagementQuestOffer::query()->where('completed_at', '>=', $since)->whereIn('quest_id', $games)->distinct()->count('user_id'),
        ];
    }

    /** A quest's tasks in words, "; " between them. */
    public static function tasksIn(EngagementQuest $quest): string
    {
        try {
            return collect($quest->parsedTasks()->rows)->map(fn (ConditionRow $row): string => $row->describe())->implode('; ');
        } catch (InvalidArgumentException) {
            return 'Tasks that cannot be read: open it to fix them.';
        }
    }

    /** When a quest is offered, or to whom. */
    public static function when(EngagementQuest $quest): string
    {
        return match ($quest->kind) {
            EngagementQuest::DAILY => count($quest->days ?? []) === 7 ? 'Every day' : collect(EngagementQuestPage::WEEKDAYS)->only($quest->days ?? [])->implode(', '),
            EngagementQuest::WEEKLY => 'Every week',
            EngagementQuest::SEASONAL => ($quest->starts_on?->format('j M Y') ?? '—').' to '.($quest->ends_on?->format('j M Y') ?? '—'),
            default => self::audienceIn($quest),
        };
    }

    private static function audienceIn(EngagementQuest $quest): string
    {
        try {
            $audience = $quest->parsedAudience();
        } catch (InvalidArgumentException) {
            return 'An audience that cannot be read';
        }

        return $audience === null ? 'Everyone' : 'Members matching: '.$audience->describe();
    }
}
