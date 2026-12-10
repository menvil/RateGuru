<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\EngagementSignalsReference;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Engagement → Signals (docs/admin/engagement.md): everything Engagement can
 * count, the list conditions are built from. Read-only — signals come from
 * code (App\Enums\EngagementSignal) — and drawn in Admin v2. The search over
 * the rows and the group filter run in the browser, kept in the address
 * (`?q=`, `?group=`) with replaceState so a link opens the same view; a group
 * the page does not offer is read as all of them.
 */
final class EngagementSignalsPage extends Page
{
    protected string $view = 'filament.pages.engagement-signals';

    // A screen drawn in Admin v2 brings its own header band and gutter.
    protected Width|string|null $maxContentWidth = 'rg-admin-main';

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::ENGAGEMENT;

    protected static ?string $navigationLabel = 'Signals';

    protected static ?string $title = 'Signals';

    protected static ?string $slug = 'engagement/signals';

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        return Gate::allows('manage-engagement');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $request = request();
        $query = $request->query('q');

        return [
            ...app(EngagementSignalsReference::class)->build(),
            'query' => is_string($query) ? mb_substr(trim($query), 0, 100) : '',
            'group' => EngagementSignalsReference::group($request->query('group')),
        ];
    }
}
