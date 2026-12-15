<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementTitleAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Models\EngagementBoard;
use App\Models\EngagementMedal;
use App\Models\EngagementTitle;
use App\Models\EngagementTitleHolder;
use App\Support\Engagement\SiteLevels;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * One title (docs/admin/engagement.md, "Titles"): its name and status, what
 * unlocks it — a medal or a tier of one, a site level, a place on a leaderboard
 * at a close — and whether it is kept or held by one at a time. One draft,
 * saved from the top bar (SaveEngagementTitleAction); a title switched on
 * keeps what unlocks it and its kind.
 */
final class EngagementTitlePage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-title';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'engagement/titles/{title}';

    #[Locked]
    public int $titleId = 0;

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
        return 'engagement.title';
    }

    public function mount(string $title): void
    {
        $found = EngagementTitle::query()->where('key', $title)->first();

        // Opened by its id, as Translation Center links it: at its key's own address.
        if ($found === null && ctype_digit($title)) {
            $byId = EngagementTitle::query()->find((int) $title) ?? abort(404);
            $this->redirect(self::getUrl(['title' => $byId->key]));

            return;
        }

        $found ??= abort(404);
        $this->titleId = (int) $found->id;
        $this->data = $this->saved = self::draft($found);
    }

    public function getTitle(): string
    {
        return $this->saved['name'] ?? 'Title';
    }

    /** Another medal: its tiers are its own — any tier, to start with. */
    public function updatedDataMedal(): void
    {
        $this->data['tier'] = 0;
    }

    #[On('discard-engagement-title')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-engagement-title')]
    public function save(): void
    {
        $this->resetErrorBag();
        $title = EngagementTitle::query()->find($this->titleId) ?? abort(404);
        $data = $this->data;

        try {
            $saved = app(SaveEngagementTitleAction::class)->handle($this->engagementAdmin(), $title, [
                'name' => (string) $data['name'],
                'status' => (string) $data['status'],
                'kind' => (string) $data['kind'],
                'unlock' => match ($data['by']) {
                    EngagementTitle::BY_MEDAL => ['type' => EngagementTitle::BY_MEDAL, 'medal' => (string) $data['medal'], 'tier' => (int) $data['tier']],
                    EngagementTitle::BY_PLACE => ['type' => EngagementTitle::BY_PLACE, 'board' => (string) $data['board'], 'place' => (int) $data['place']],
                    default => ['type' => EngagementTitle::BY_LEVEL, 'level' => (int) $data['level']],
                },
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

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $title = EngagementTitle::query()->findOrFail($this->titleId);
        $translated = collect($title->name_translations ?? [])->filter(fn (string $text): bool => trim($text) !== '')->count();
        $medal = EngagementMedal::query()->with('tiers')->where('key', (string) $this->data['medal'])->first();

        return [
            'locked' => $this->saved['status'] !== EngagementTitle::DRAFT,
            'by' => EngagementTitlesPage::unlockedBy($title),
            'holders' => EngagementTitleHolder::query()->where('title_id', $title->id)->whereNull('lost_at')->count(),
            // What a title can come to be unlocked by: nothing archived — but the one it is unlocked by, archived since.
            'medals' => EngagementMedal::query()->where(fn ($query) => $query->where('status', '!=', EngagementMedal::ARCHIVED)->orWhere('key', $this->saved['medal']))
                ->orderBy('name')->pluck('name', 'key')->all(),
            'tiers' => $medal?->type === EngagementMedal::TIERS ? $medal->tiers->mapWithKeys(fn ($tier): array => [(int) $tier->position => __('engagement.medals.tier.'.$tier->position, [], 'en')])->all() : [],
            'levels' => collect(app(SiteLevels::class)->steps())->mapWithKeys(fn (array $step): array => [$step['position'] => "Level {$step['position']} · {$step['name']}"])->all(),
            'boards' => EngagementBoard::query()->where('period', '!=', EngagementBoard::ALL)
                ->where(fn ($query) => $query->where('status', '!=', EngagementBoard::ARCHIVED)->orWhere('key', $this->saved['board']))
                ->orderBy('position')->pluck('name', 'key')->all(),
            'translations' => [
                'text' => $translated === 0 ? 'Its name is in English only.' : "Its name is in {$translated} other ".($translated === 1 ? 'language' : 'languages').'.',
                'href' => app(ProjectTranslationCatalog::class)->find("engagement_titles:{$this->titleId}:name") === null ? null
                    : TranslationCenterPage::getUrl(['section' => ProjectContentSection::EngagementTitles->value, 'unit' => "engagement_titles:{$this->titleId}:name"]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function draft(EngagementTitle $title): array
    {
        $unlock = $title->unlock;

        return [
            'name' => $title->name,
            'status' => $title->status,
            'kind' => $title->kind,
            'by' => (string) ($unlock['type'] ?? EngagementTitle::BY_LEVEL),
            'medal' => (string) ($unlock['medal'] ?? EngagementMedal::query()->where('status', '!=', EngagementMedal::ARCHIVED)->orderBy('name')->value('key') ?? ''),
            'tier' => (int) ($unlock['tier'] ?? 0),
            'level' => (int) ($unlock['level'] ?? 2),
            'board' => (string) ($unlock['board'] ?? EngagementBoard::query()->where('period', '!=', EngagementBoard::ALL)->where('status', '!=', EngagementBoard::ARCHIVED)->orderBy('position')->value('key') ?? ''),
            'place' => (int) ($unlock['place'] ?? 1),
        ];
    }
}
