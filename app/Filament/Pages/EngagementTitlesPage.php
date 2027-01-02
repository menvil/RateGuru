<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementTitleAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementBoard;
use App\Models\EngagementMedal;
use App\Models\EngagementTitle;
use App\Models\EngagementTitleHolder;
use App\Support\Engagement\SiteLevels;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use UnitEnum;

/**
 * Engagement → Titles (docs/admin/engagement.md, "Titles"): every title — what
 * unlocks it, kept or held by one at a time, how many hold it and show it, its
 * status — and a new one made as a draft.
 */
final class EngagementTitlesPage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-titles';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Titles';

    protected static ?string $title = 'Titles';

    protected static ?string $slug = 'engagement/titles';

    protected static ?int $navigationSort = 55;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /** The list's item stays the one in the navigation, and in the breadcrumb, on a title's own page. */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), EngagementTitlePage::getRouteName()];
    }

    /** A new title, from the top bar's Create title: a draft, opened. */
    #[On('create-title')]
    public function create(): void
    {
        try {
            $title = app(SaveEngagementTitleAction::class)->create($this->engagementAdmin());
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(EngagementTitlePage::getUrl(['title' => $title->key]));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        // Counted in the database, the names an unlock reads read once.
        $titles = EngagementTitle::query()
            ->withCount(['holders as held' => fn ($query) => $query->whereNull('lost_at'), 'shownBy as shown'])
            ->orderBy('position')->orderBy('id')->get();
        $holders = EngagementTitleHolder::query()->whereIn('title_id', $titles->where('kind', EngagementTitle::HOLDER)->modelKeys())->whereNull('lost_at')
            ->with('user:id,username')->get()->groupBy('title_id');
        $names = self::names(array_values($titles->all()));

        return [
            'rows' => $titles->map(function (EngagementTitle $title) use ($holders, $names): array {
                $held = $holders->get($title->id, collect())->map(fn (EngagementTitleHolder $holder): ?string => $holder->user?->username)->filter()->values();

                return [
                    'name' => $title->name,
                    'href' => EngagementTitlePage::getUrl(['title' => $title->key]),
                    'by' => self::unlockedBy($title, $names),
                    'kind' => $title->kind === EngagementTitle::HOLDER ? 'Held by one at a time' : 'Kept',
                    'holders' => (int) $title->getAttribute('held'),
                    // Every one holding it now: places tied, or a title for the first few, are held by several.
                    'holder' => $held->isEmpty() ? null : $held->take(3)->map(fn (string $name): string => '@'.$name)->implode(', ').($held->count() > 3 ? ' and '.($held->count() - 3).' more' : ''),
                    // An archived title is shown by nobody, whoever chose it.
                    'shown' => $title->status === EngagementTitle::ACTIVE ? (int) $title->getAttribute('shown') : null,
                    'status' => $title->status,
                ];
            })->values()->all(),
            'showing' => (int) $titles->where('status', EngagementTitle::ACTIVE)->sum('shown'),
        ];
    }

    /**
     * The names the titles' unlocks read: medals and boards by their keys.
     *
     * @param  list<EngagementTitle>  $titles
     * @return array{medals: array<string, string>, boards: array<string, string>}
     */
    public static function names(array $titles): array
    {
        $unlocks = array_map(fn (EngagementTitle $title): array => $title->unlock, $titles);

        return [
            'medals' => EngagementMedal::query()->whereIn('key', array_filter(array_column($unlocks, 'medal')))->pluck('name', 'key')->all(),
            'boards' => EngagementBoard::query()->whereIn('key', array_filter(array_column($unlocks, 'board')))->pluck('name', 'key')->all(),
        ];
    }

    /**
     * What unlocks a title, in words.
     *
     * @param  array{medals: array<string, string>, boards: array<string, string>}|null  $names
     */
    public static function unlockedBy(EngagementTitle $title, ?array $names = null): string
    {
        $unlock = $title->unlock;
        $names ??= self::names([$title]);

        return match ($unlock['type'] ?? null) {
            EngagementTitle::BY_MEDAL => 'Medal · '.($names['medals'][(string) ($unlock['medal'] ?? '')] ?? 'a medal no longer there')
                .((int) ($unlock['tier'] ?? 0) > 0 ? ', tier '.(int) $unlock['tier'].' or higher' : ''),
            EngagementTitle::BY_LEVEL => 'Reaching level '.(int) ($unlock['level'] ?? 0).' · '.app(SiteLevels::class)->name((int) ($unlock['level'] ?? 0), 'en'),
            EngagementTitle::BY_PLACE => 'Place '.(int) ($unlock['place'] ?? 1).' or better at close · '.($names['boards'][(string) ($unlock['board'] ?? '')] ?? 'a board no longer there'),
            default => '—',
        };
    }
}
