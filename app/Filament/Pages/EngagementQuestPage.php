<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementQuestAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Livewire\Admin\EngagementConditionEditor;
use App\Models\EngagementMedal;
use App\Models\EngagementQuest;
use App\Models\EngagementQuestOffer;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\QuestRewards;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\TranslatableField;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * One quest (docs/admin/engagement.md, "Quests"): its name and status, its
 * kind and schedule — the weekdays a daily one is offered on, a seasonal one's
 * dates, a personal one's audience — its tasks, built in the condition editor
 * over the period its kind sets, and its reward. One draft, saved from the top
 * bar (SaveEngagementQuestAction). A quest members were offered keeps all but
 * its name and status: Duplicate makes a draft to change.
 */
final class EngagementQuestPage extends Page
{
    use ChangesEngagement;

    /** The weekdays, Monday first, by their number. */
    public const array WEEKDAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];

    protected string $view = 'filament.pages.engagement-quest';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'engagement/quests/{quest}';

    #[Locked]
    public int $questId = 0;

    /** @var array<string, mixed> the draft */
    public array $data = [];

    /** @var array<string, mixed> what is saved, as the draft holds it */
    #[Locked]
    public array $saved = [];

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'engagement.quest';
    }

    public function mount(string $quest): void
    {
        $found = EngagementQuest::query()->where('key', $quest)->first();

        // Opened by its id, as Translation Center links it: at its key's own address.
        if ($found === null && ctype_digit($quest)) {
            $byId = EngagementQuest::query()->find((int) $quest) ?? abort(404);
            $this->redirect(self::getUrl(['quest' => $byId->key]));

            return;
        }

        $found ??= abort(404);
        $this->questId = (int) $found->id;
        $this->data = $this->saved = self::draft($found);
    }

    public function getTitle(): string
    {
        return $this->saved['name'] ?? 'Quest';
    }

    /** A kind's tasks count over its own period: a personal quest's start from the last week. */
    public function updatedDataKind(): void
    {
        if ($this->locked()) {
            $this->data['kind'] = $this->saved['kind'];

            return;
        }

        $kind = (string) $this->data['kind'];
        $today = CarbonImmutable::now()->utc();

        if ($kind === EngagementQuest::SEASONAL && ($this->data['starts_on'] === '' || $this->data['ends_on'] === '')) {
            $this->data['starts_on'] = $today->format('Y-m-d');
            $this->data['ends_on'] = $today->addDays(29)->format('Y-m-d');
        }

        if ($kind === EngagementQuest::DAILY && $this->data['days'] === []) {
            $this->data['days'] = [0, 1, 2, 3, 4, 5, 6];
        }

        $period = $this->period() ?? ['type' => 'rolling', 'days' => 7];
        $this->data['tasks']['rows'] = array_map(fn (array $row): array => [...$row, 'period' => $period], $this->data['tasks']['rows'] ?? []);
    }

    public function toggleDay(int $day): void
    {
        if ($this->locked() || ! array_key_exists($day, self::WEEKDAYS)) {
            return;
        }

        $days = $this->data['days'];
        $this->data['days'] = in_array($day, $days, true) ? array_values(array_diff($days, [$day])) : [...$days, $day];
    }

    public function addReward(): void
    {
        $free = array_diff(array_keys(QuestRewards::KINDS), array_column($this->data['rewards'], 'type'));

        if (! $this->locked() && $free !== []) {
            $this->data['rewards'][] = self::reward((string) reset($free));
        }
    }

    public function removeReward(int $index): void
    {
        if (! $this->locked() && count($this->data['rewards']) > 1) {
            unset($this->data['rewards'][$index]);
            $this->data['rewards'] = array_values($this->data['rewards']);
        }
    }

    /** A reward's kind changed: its value starts afresh. */
    public function pickReward(int $index, string $type): void
    {
        if (! $this->locked() && isset($this->data['rewards'][$index]) && array_key_exists($type, QuestRewards::KINDS)
            && ! in_array($type, array_column($this->data['rewards'], 'type'), true)) {
            $this->data['rewards'][$index] = self::reward($type);
        }
    }

    #[On('discard-engagement-quest')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-engagement-quest')]
    public function save(): void
    {
        $this->resetErrorBag();
        $quest = EngagementQuest::query()->find($this->questId) ?? abort(404);
        $data = $this->data;

        try {
            $saved = app(SaveEngagementQuestAction::class)->handle($this->engagementAdmin(), $quest, [
                'name' => (string) $data['name'],
                'status' => (string) $data['status'],
                'kind' => (string) $data['kind'],
                'days' => array_map(intval(...), (array) $data['days']),
                'starts_on' => $data['starts_on'] === '' ? null : $data['starts_on'],
                'ends_on' => $data['ends_on'] === '' ? null : $data['ends_on'],
                'audience' => $data['everyone'] ? null : $data['audience'],
                'tasks' => $data['tasks'],
                'rewards' => array_map(fn (array $reward): array => match ($reward['type']) {
                    QuestRewards::XP => ['type' => $reward['type'], 'xp' => $reward['xp']],
                    QuestRewards::MEDAL => ['type' => $reward['type'], 'medal' => $reward['medal']],
                    default => ['type' => $reward['type'], 'count' => $reward['count']],
                }, $data['rewards']),
            ]);
        } catch (CannotManageEngagementException $exception) {
            if ($exception->isNotAllowed()) {
                $this->refused($exception);
            } else {
                $this->addError('data', $exception->getMessage());
            }

            return;
        }

        $this->data = $this->saved = self::draft($saved);
        $this->dispatch('rg-admin-toast', message: "Saved {$saved->name}.", tone: 'success');
    }

    public function duplicate(): void
    {
        $quest = EngagementQuest::query()->find($this->questId) ?? abort(404);

        try {
            $copy = app(SaveEngagementQuestAction::class)->duplicate($this->engagementAdmin(), $quest);
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(self::getUrl(['quest' => $copy->key]));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $since = CarbonImmutable::now()->subDays(7);
        $offers = EngagementQuestOffer::query()->where('quest_id', $this->questId);
        $translated = collect(is_array($this->saved['translations']) ? $this->saved['translations'] : [])->filter(fn (mixed $text): bool => TranslatableField::isPresent($text))->count();

        return [
            'locked' => $this->locked(),
            'period' => $this->period(),
            'completed' => (clone $offers)->whereNotNull('completed_at')->count(),
            'completedLately' => (clone $offers)->where('completed_at', '>=', $since)->count(),
            'offered' => (clone $offers)->count(),
            // The medals a quest can give — switched on, not hidden, not in tiers — and the one it gives already, said so.
            'medals' => EngagementMedal::query()->where('type', '!=', EngagementMedal::TIERS)
                ->where(fn ($query) => $query->where(fn ($givable) => $givable->where('status', EngagementMedal::ACTIVE)->where('hidden', false))
                    ->orWhereIn('key', array_column(array_filter($this->saved['rewards'] ?? [], fn (mixed $reward): bool => is_array($reward) && ($reward['type'] ?? null) === 'medal'), 'medal')))
                ->orderBy('name')->get(['key', 'name', 'status', 'hidden'])
                ->mapWithKeys(fn (EngagementMedal $medal): array => [$medal->key => $medal->name.($medal->status !== EngagementMedal::ACTIVE || $medal->hidden ? ' (not given now)' : '')])->all(),
            'savedTasks' => self::rowsIn($this->saved['tasks']),
            'savedAudience' => $this->saved['everyone'] ? [] : self::rowsIn($this->saved['audience']),
            'savedReward' => QuestRewards::describe($this->saved['rewards']),
            'translations' => [
                'text' => $translated === 0 ? 'Its name is in English only.' : "Its name is in {$translated} other ".($translated === 1 ? 'language' : 'languages').'.',
                // Translation Center lists a quest's name once it is active and members see Engagement.
                'href' => app(ProjectTranslationCatalog::class)->find("engagement_quests:{$this->questId}:name") === null ? null
                    : TranslationCenterPage::getUrl(['section' => ProjectContentSection::EngagementQuests->value, 'unit' => "engagement_quests:{$this->questId}:name"]),
            ],
        ];
    }

    /** Whether members were offered it: its kind, schedule, audience, tasks and reward stay. */
    private function locked(): bool
    {
        return ($this->saved['status'] ?? EngagementQuest::DRAFT) !== EngagementQuest::DRAFT;
    }

    /** @return array<string, string>|null the period the draft's kind sets its tasks, or null for a personal quest */
    private function period(): ?array
    {
        return SaveEngagementQuestAction::period((string) $this->data['kind'], $this->data['starts_on'] ?: null, $this->data['ends_on'] ?: null);
    }

    /** @return list<string> a condition's rows in words */
    private static function rowsIn(array $condition): array
    {
        try {
            return array_map(fn (ConditionRow $row): string => ucfirst($row->describe()), EngagementCondition::fromArray($condition)->rows);
        } catch (InvalidArgumentException) {
            return ['Rows that cannot be read'];
        }
    }

    /** @return array{type: string, xp: int, medal: string, count: int} */
    private static function reward(string $type): array
    {
        return ['type' => $type, 'xp' => 50, 'medal' => (string) EngagementMedal::query()->active()->where('hidden', false)->where('type', '!=', EngagementMedal::TIERS)->orderBy('name')->value('key'), 'count' => 1];
    }

    /** @return array<string, mixed> */
    private static function draft(EngagementQuest $quest): array
    {
        return [
            'name' => $quest->name,
            'status' => $quest->status,
            'kind' => $quest->kind,
            'days' => $quest->days ?? [],
            'starts_on' => $quest->starts_on?->format('Y-m-d') ?? '',
            'ends_on' => $quest->ends_on?->format('Y-m-d') ?? '',
            'everyone' => $quest->audience === null,
            // As the condition editor holds them, every field a row binds: what it hands back is the same draft.
            'audience' => EngagementConditionEditor::normalized($quest->audience ?? ['match' => EngagementCondition::ALL, 'rows' => []]),
            'tasks' => EngagementConditionEditor::normalized($quest->tasks),
            'rewards' => array_map(fn (array $reward): array => [...self::reward((string) $reward['type']), ...$reward], $quest->rewards),
            'translations' => $quest->name_translations ?? [],
        ];
    }
}
