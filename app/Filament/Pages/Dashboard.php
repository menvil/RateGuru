<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\HasModerationDashboardWidgets;
use App\Filament\Support\AdminNavigationGroup;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class Dashboard extends BaseDashboard
{
    use HasModerationDashboardWidgets;

    protected string $view = 'filament.pages.moderation-dashboard';

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::OVERVIEW;

    protected static ?string $navigationLabel = 'Dashboard';

    protected static ?int $navigationSort = 10;

    /**
     * The panel opens here for staff. A translator, whom it lets in to
     * translate and nothing else, has no dashboard: it is sent on to
     * Translation Center before anything here is read — a redirect asked for
     * the Livewire way would come only after the widgets had been drawn.
     */
    public function mount(): void
    {
        if (! Gate::allows('moderate-content')) {
            abort(redirect(TranslationCenterPage::getUrl()));
        }
    }

    public static function shouldRegisterNavigation(): bool
    {
        return Gate::allows('moderate-content');
    }

    public function getTitle(): string
    {
        return 'Dashboard';
    }

    public function getHeading(): string
    {
        return 'Dashboard';
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
