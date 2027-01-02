<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementBoardAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementMedal;
use App\Models\Game;
use App\Support\Engagement\SiteBoards;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * One leaderboard (docs/admin/engagement.md, "Leaderboards"): its name and
 * status, what it ranks by — a game or all, the measure, the least rounds of
 * accuracy — its period and countries, until how many members play Personas
 * fill it, the medals its first places are given at a close; and its running
 * standings and the periods closed. One draft,
 * saved from the top bar (SaveEngagementBoardAction). A board switched on
 * keeps what its scores are made of: Duplicate makes a draft to change it.
 */
final class EngagementBoardPage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-board';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'engagement/boards/{board}';

    #[Locked]
    public int $boardId = 0;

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
        return 'engagement.board';
    }

    public function mount(string $board): void
    {
        $found = EngagementBoard::query()->where('key', $board)->first();

        // Opened by its id, as Translation Center links it: at its key's own address.
        if ($found === null && ctype_digit($board)) {
            $byId = EngagementBoard::query()->find((int) $board) ?? abort(404);
            $this->redirect(self::getUrl(['board' => $byId->key]));

            return;
        }

        $found ??= abort(404);
        $this->boardId = (int) $found->id;
        $this->data = $this->saved = self::draft($found);
    }

    public function getTitle(): string
    {
        return $this->saved['name'] ?? 'Leaderboard';
    }

    public function addAward(): void
    {
        $medal = (string) EngagementMedal::query()->where('status', '!=', EngagementMedal::ARCHIVED)->where('type', '!=', EngagementMedal::TIERS)->orderBy('name')->value('key');

        if ($medal !== '' && count($this->data['awards']) < SaveEngagementBoardAction::MOST_AWARDS) {
            $this->data['awards'][] = ['up_to' => 1, 'medal' => $medal];
        }
    }

    public function removeAward(int $index): void
    {
        unset($this->data['awards'][$index]);
        $this->data['awards'] = array_values($this->data['awards']);
    }

    #[On('discard-engagement-board')]
    public function discard(): void
    {
        $this->data = $this->saved;
        $this->resetErrorBag();
    }

    #[On('save-engagement-board')]
    public function save(): void
    {
        $this->resetErrorBag();
        $board = EngagementBoard::query()->find($this->boardId) ?? abort(404);
        $data = $this->data;

        try {
            $saved = app(SaveEngagementBoardAction::class)->handle($this->engagementAdmin(), $board, [
                'name' => (string) $data['name'],
                'status' => (string) $data['status'],
                'game_id' => $data['game'] === '' ? null : (int) $data['game'],
                'measure' => (string) $data['measure'],
                'min_rounds' => (int) $data['min_rounds'],
                'period' => (string) $data['period'],
                'starts_on' => $data['starts_on'] === '' ? null : $data['starts_on'],
                'ends_on' => $data['ends_on'] === '' ? null : $data['ends_on'],
                'countries' => array_values(array_filter(array_map(trim(...), explode(',', (string) $data['countries'])))),
                'personas_until' => (int) $data['personas_until'],
                'awards' => array_values(array_map(fn (array $award): array => ['up_to' => (int) $award['up_to'], 'medal' => (string) $award['medal']], $data['awards'])),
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
        $board = EngagementBoard::query()->find($this->boardId) ?? abort(404);

        try {
            $copy = app(SaveEngagementBoardAction::class)->duplicate($this->engagementAdmin(), $board);
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(self::getUrl(['board' => $copy->key]));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $board = EngagementBoard::query()->findOrFail($this->boardId);
        $period = $board->currentPeriod(CarbonImmutable::now());
        $boards = app(SiteBoards::class);
        $translated = collect($board->name_translations ?? [])->filter(fn (string $text): bool => trim($text) !== '')->count();

        return [
            'locked' => $this->saved['status'] !== EngagementBoard::DRAFT,
            'games' => Game::query()->orderBy('internal_name')->pluck('internal_name', 'id')->all(),
            // The medals an award can be, and one archived since it was chosen, said so.
            'medals' => EngagementMedal::query()->where('type', '!=', EngagementMedal::TIERS)
                ->where(fn ($query) => $query->where('status', '!=', EngagementMedal::ARCHIVED)->orWhereIn('key', array_column($this->data['awards'], 'medal')))
                ->orderBy('name')->get(['key', 'name', 'status'])
                ->mapWithKeys(fn (EngagementMedal $medal): array => [$medal->key => $medal->name.($medal->status === EngagementMedal::ARCHIVED ? ' (archived)' : '')])->all(),
            'standings' => $period === null ? null : $boards->standings($board, $period, null, avatars: false),
            'summary' => EngagementBoardsPage::measure($board).' · '.EngagementBoardsPage::period($board),
            'period' => $period,
            'closed' => $boards->closed($board),
            // Every period closed, not the few latest the table lists.
            'closedCount' => EngagementBoardPeriod::query()->where('board_id', $board->id)->count(),
            'publicUrl' => $board->status === EngagementBoard::ACTIVE ? route('boards.show', $board->key) : null,
            'translations' => [
                'text' => $translated === 0 ? 'Its name is in English only.' : "Its name is in {$translated} other ".($translated === 1 ? 'language' : 'languages').'.',
                // Translation Center lists a board's name once it is active and members see Engagement.
                'href' => app(ProjectTranslationCatalog::class)->find("engagement_boards:{$this->boardId}:name") === null ? null
                    : TranslationCenterPage::getUrl(['section' => ProjectContentSection::EngagementBoards->value, 'unit' => "engagement_boards:{$this->boardId}:name"]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function draft(EngagementBoard $board): array
    {
        return [
            'name' => $board->name,
            'status' => $board->status,
            'game' => $board->game_id === null ? '' : (string) $board->game_id,
            'measure' => $board->measure,
            'min_rounds' => $board->min_rounds,
            'period' => $board->period,
            'starts_on' => $board->starts_on?->format('Y-m-d') ?? '',
            'ends_on' => $board->ends_on?->format('Y-m-d') ?? '',
            'countries' => implode(', ', $board->countries ?? []),
            'personas_until' => $board->personas_until,
            'awards' => array_map(fn (array $award): array => ['up_to' => (int) ($award['up_to'] ?? 1), 'medal' => (string) ($award['medal'] ?? '')], $board->awards ?? []),
        ];
    }
}
