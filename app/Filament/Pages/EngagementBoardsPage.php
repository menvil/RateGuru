<?php

namespace App\Filament\Pages;

use App\Actions\Engagement\SaveEngagementBoardAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\Concerns\ChangesEngagement;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\EngagementBoard;
use App\Models\EngagementMedal;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use UnitEnum;

/**
 * Engagement → Leaderboards (docs/admin/engagement.md, "Leaderboards"): every
 * board — what it ranks by, over which period, how many play its running
 * period, its awards and status — and a new one made as a draft.
 */
final class EngagementBoardsPage extends Page
{
    use ChangesEngagement;

    protected string $view = 'filament.pages.engagement-boards';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Leaderboards';

    protected static ?string $title = 'Leaderboards';

    protected static ?string $slug = 'engagement/boards';

    protected static ?int $navigationSort = 50;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /** The list's item stays the one in the navigation, and in the breadcrumb, on a board's own page. */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), EngagementBoardPage::getRouteName()];
    }

    /** A new board, from the top bar's Create leaderboard: a draft, opened. */
    #[On('create-board')]
    public function create(): void
    {
        try {
            $board = app(SaveEngagementBoardAction::class)->create($this->engagementAdmin());
        } catch (CannotManageEngagementException $exception) {
            $this->refused($exception);

            return;
        }

        $this->redirect(EngagementBoardPage::getUrl(['board' => $board->key]));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $now = CarbonImmutable::now();
        $boards = EngagementBoard::query()->with('game')->orderBy('position')->orderBy('id')->get();
        $medals = EngagementMedal::query()->pluck('name', 'key');

        return [
            'rows' => $boards->map(function (EngagementBoard $board) use ($now, $medals): array {
                $period = $board->currentPeriod($now);

                return [
                    'name' => $board->name,
                    'href' => EngagementBoardPage::getUrl(['board' => $board->key]),
                    'scope' => ($board->game->internal_name ?? 'All games').' · '.($board->countries === null ? 'Every country' : implode(', ', $board->countries)),
                    'measure' => self::measure($board),
                    'period' => self::period($board),
                    // Members: the Personas filling a board are not counted.
                    'players' => $period === null ? null : EngagementBoard::rankedScores($board, $period, membersOnly: true)->count(),
                    'awards' => self::awards($board, $medals->all()),
                    'status' => $board->status,
                ];
            })->values()->all(),
            'active' => $boards->where('status', EngagementBoard::ACTIVE)->count(),
        ];
    }

    public static function measure(EngagementBoard $board): string
    {
        return match ($board->measure) {
            EngagementBoard::ACCURACY => 'Accuracy, at least '.number_format($board->min_rounds).' rounds',
            EngagementBoard::XP => 'XP earned',
            default => 'Game points, summed',
        };
    }

    public static function period(EngagementBoard $board): string
    {
        return match ($board->period) {
            EngagementBoard::WEEK => 'Week, Monday to Sunday, UTC',
            EngagementBoard::MONTH => 'Month, UTC',
            EngagementBoard::SEASON => ($board->starts_on?->format('j M Y') ?? '—').' to '.($board->ends_on?->format('j M Y') ?? '—'),
            default => 'All time, never closes',
        };
    }

    /** @param  array<string, string>  $medals */
    public static function awards(EngagementBoard $board, array $medals): string
    {
        return collect($board->awards ?? [])->map(fn (array $award): string => ((int) ($award['up_to'] ?? 0) === 1 ? '1st' : 'Top '.number_format((int) ($award['up_to'] ?? 0)))
            .' → '.($medals[$award['medal'] ?? ''] ?? 'a medal no longer there'))->implode('; ') ?: 'No awards';
    }
}
