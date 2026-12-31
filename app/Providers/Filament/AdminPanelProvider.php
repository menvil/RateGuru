<?php

namespace App\Providers\Filament;

use App\Filament\Pages\AdminUiKit;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EngagementBoardPage;
use App\Filament\Pages\EngagementBoardsPage;
use App\Filament\Pages\EngagementChallengePage;
use App\Filament\Pages\EngagementChallengesPage;
use App\Filament\Pages\EngagementLevelsPage;
use App\Filament\Pages\EngagementMedalPage;
use App\Filament\Pages\EngagementMedalsPage;
use App\Filament\Pages\EngagementQuestPage;
use App\Filament\Pages\EngagementQuestsPage;
use App\Filament\Pages\EngagementSignalsPage;
use App\Filament\Pages\EngagementStreaksPage;
use App\Filament\Pages\EngagementTitlePage;
use App\Filament\Pages\EngagementTitlesPage;
use App\Filament\Pages\ExperimentsPage;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\LanguagesPage;
use App\Filament\Pages\MediaDiagnosticsPage;
use App\Filament\Pages\ProjectSettingsPage;
use App\Filament\Pages\PushNotificationsPage;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\StudioSampleLibrary;
use App\Filament\Pages\TrafficSourcesPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Games\Pages\EditGameContent;
use App\Filament\Resources\Games\Pages\EditGameFlow;
use App\Filament\Resources\Games\Pages\EditGameGeneral;
use App\Filament\Resources\Games\Pages\PreviewGame;
use App\Filament\Resources\Personas\Pages\ListPersonas;
use App\Filament\Resources\Personas\PersonaResource;
use App\Filament\Resources\Posts\Pages\ListPosts;
use App\Filament\Resources\RatingGroups\Pages\CreateRatingGroup;
use App\Filament\Resources\RatingGroups\Pages\EditRatingGroup;
use App\Filament\Resources\RatingGroups\Pages\ManageRatingGroups;
use App\Filament\Resources\RatingGroups\RatingGroupResource;
use App\Filament\Resources\Reports\Pages\ListReports;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\ListStudioPlans;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Support\AdminNavigationGroup;
use App\Http\Middleware\EnsureSessionGenerationIsCurrent;
use App\Http\Middleware\SetAdminLocale;
use App\Livewire\Admin\Sidebar;
use App\Livewire\Admin\Topbar;
use App\Support\Settings\ProjectSettingsManager;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /** The admin's own scripts, Vite's entry: every admin page loads them. */
    public const SCRIPTS = 'resources/js/admin/admin.js';

    /**
     * A screen's own script, Vite's entry, by the page that loads it beside
     * the admin's: a component no other screen draws.
     *
     * @var array<class-string, string>
     */
    public const PAGE_SCRIPTS = [
        TranslationCenterPage::class => 'resources/js/admin/pages/translation-center.js',
        SiteTextsPage::class => 'resources/js/admin/pages/site-texts.js',
        CreateStudioPlan::class => 'resources/js/admin/pages/studio-plan.js',
        EditStudioPlan::class => 'resources/js/admin/pages/studio-plan.js',
        EditRatingGroup::class => 'resources/js/admin/pages/rating-group.js',
        PushNotificationsPage::class => 'resources/js/admin/pages/push-notifications.js',
        TrafficSourcesPage::class => 'resources/js/admin/pages/traffic-sources.js',
        EditGameFlow::class => 'resources/js/admin/pages/game-flow.js',
        EngagementMedalsPage::class => 'resources/js/admin/pages/engagement-medals.js',
        ManageCategories::class => 'resources/js/admin/pages/row-search.js',
        ManageTags::class => 'resources/js/admin/pages/row-search.js',
        LanguagesPage::class => 'resources/js/admin/pages/row-search.js',
        EngagementSignalsPage::class => 'resources/js/admin/pages/engagement-signals.js',
        EditGameContent::class => 'resources/js/admin/pages/game-content.js',
        PreviewGame::class => 'resources/js/admin/pages/game-preview.js',
        ProjectSettingsPage::class => 'resources/js/admin/pages/project-settings.js',
        GrowthAnalyticsPage::class => 'resources/js/admin/pages/analytics.js',
        ListReports::class => 'resources/js/admin/pages/reports.js',
        StudioSampleLibrary::class => 'resources/js/admin/pages/studio-sample-library.js',
        AdminUiKit::class => 'resources/js/admin/pages/admin-ui-kit.js',
    ];

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            // The project's own name from its settings, as the public site shows
            // it — the browser tab, the sign-in page and the sidebar all read it
            // from here.
            ->brandName(fn (): string => app(ProjectSettingsManager::class)->current()->siteName())
            // The site's own icon, the SVG the public layouts declare too
            // (layouts/partials/favicons). Without a declared icon the browser
            // asks for /favicon.ico again on every address change — each
            // keystroke in a search that keeps its query in the URL, each tab
            // or page switch.
            ->favicon(fn (): string => asset('favicon.svg'))
            ->colors([
                'primary' => Color::Purple,
            ])
            ->viteTheme('resources/css/filament/admin/theme.css')
            // The Admin v2 shell: our own sidebar and top bar around Filament's
            // pages, which keep their content until each one is migrated.
            ->sidebarLivewireComponent(Sidebar::class)
            ->topbarLivewireComponent(Topbar::class)
            // A migrated page's own action, on the right of the top bar.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(CategoryResource::canCreate(), 'Create category', 'create-category'),
                scopes: ManageCategories::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(TagResource::canCreate(), 'Create tag', 'create-tag'),
                scopes: ManageTags::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => RatingGroupResource::canCreate() ? view('filament.pages.rating-groups.topbar')->render() : '',
                scopes: ManageRatingGroups::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Create group', 'Unsaved group changes', 'discard-rating-group', 'save-rating-group'),
                scopes: CreateRatingGroup::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save group', 'Unsaved group changes', 'discard-rating-group', 'save-rating-group'),
                scopes: EditRatingGroup::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save changes', null, 'discard-project-settings', 'save-project-settings'),
                scopes: ProjectSettingsPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', null, 'discard-engagement-levels', 'save-engagement-levels'),
                scopes: EngagementLevelsPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(EngagementMedalsPage::canAccess(), 'Create medal', 'create-medal'),
                scopes: EngagementMedalsPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', 'Unsaved medal changes', 'discard-engagement-medal', 'save-engagement-medal'),
                scopes: EngagementMedalPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', null, 'discard-engagement-streaks', 'save-engagement-streaks'),
                scopes: EngagementStreaksPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(EngagementQuestsPage::canAccess(), 'Create quest', 'create-quest'),
                scopes: EngagementQuestsPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', 'Unsaved quest changes', 'discard-engagement-quest', 'save-engagement-quest'),
                scopes: EngagementQuestPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(EngagementChallengesPage::canAccess(), 'Create challenge', 'create-challenge'),
                scopes: EngagementChallengesPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', 'Unsaved challenge changes', 'discard-engagement-challenge', 'save-engagement-challenge'),
                scopes: EngagementChallengePage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(EngagementBoardsPage::canAccess(), 'Create leaderboard', 'create-board'),
                scopes: EngagementBoardsPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', 'Unsaved leaderboard changes', 'discard-engagement-board', 'save-engagement-board'),
                scopes: EngagementBoardPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(EngagementTitlesPage::canAccess(), 'Create title', 'create-title'),
                scopes: EngagementTitlesPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save', 'Unsaved title changes', 'discard-engagement-title', 'save-engagement-title'),
                scopes: EngagementTitlePage::class,
            )
            // A Persona is made and edited in the drawer over the list.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(PersonaResource::canCreate(), 'Create persona', 'create-persona'),
                scopes: ListPersonas::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => StudioPlanResource::canCreate() ? view('filament.pages.studio-plans.topbar')->render() : '',
                scopes: ListStudioPlans::class,
            )
            // Samples are added in the drawer over the sample library.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(StudioSampleLibrary::canAccess(), 'Add samples', 'add-studio-samples'),
                scopes: StudioSampleLibrary::class,
            )
            // A new publication may be created empty, so Create draft does
            // not wait for a change the way Save does on other editors.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Create draft', null, 'discard-studio-plan', 'save-studio-plan', savesUnchanged: true),
                scopes: CreateStudioPlan::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save draft', null, 'discard-studio-plan', 'save-studio-plan'),
                scopes: EditStudioPlan::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save changes', null, 'discard-game-general', 'save-game-general'),
                scopes: EditGameGeneral::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save content', null, 'discard-game-content', 'save-game-content'),
                scopes: EditGameContent::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::editorActions('Save flow', null, 'discard-game-flow', 'save-game-flow'),
                scopes: EditGameFlow::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => view('filament.pages.posts.topbar', ['at' => now()->format('H:i')])->render(),
                scopes: ListPosts::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => view('filament.pages.reports.topbar')->render(),
                scopes: ListReports::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => view('filament.pages.media-diagnostics.topbar', ['at' => now()->format('H:i')])->render(),
                scopes: MediaDiagnosticsPage::class,
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => self::createAction(Gate::allows('manage-traffic-sources'), 'Add source', 'add-traffic-source'),
                scopes: TrafficSourcesPage::class,
            )
            // A period's results: Delete period while it can be, and the way to the game's Traffic.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => ExperimentsPage::topbar(request()),
                scopes: ExperimentsPage::class,
            )
            // Analytics: the days its period covers, moved as another period is chosen.
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => GrowthAnalyticsPage::topbar(request()),
                scopes: GrowthAnalyticsPage::class,
            )
            // Every page: a Livewire component that has left the page is never drawn again.
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): string => view('filament.livewire.removed-components')->render(),
            )
            // Every page: the admin's own scripts, built by Vite as the theme is — the Alpine components the
            // pages draw with, registered before Alpine starts, and the lock that keeps the page still under its
            // dialogs and drawers (resources/js/admin/admin.js) — and the page's own where it has one.
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (array $scopes): Htmlable => app(Vite::class)([
                    self::SCRIPTS,
                    ...array_values(array_intersect_key(self::PAGE_SCRIPTS, array_flip($scopes))),
                ]),
            )
            ->navigationGroups(AdminNavigationGroup::all())
            // Admin v2 is light only; a dark page inside a light shell, with
            // the theme switcher gone along with Filament's user menu, would
            // leave no way back.
            ->darkMode(false)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                // The panel shares the site's sessions, so a session of an
                // older generation — after a password change, a reset or an
                // account claim — ends here too, whatever the session driver.
                EnsureSessionGenerationIsCurrent::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                SetAdminLocale::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * The primary action of a page drawn in Admin v2, in the top bar: it asks
     * the page, by a browser event, to open what it creates. Nothing for a
     * user who may not create.
     */
    private static function createAction(bool $allowed, string $label, string $event): string
    {
        return $allowed
            ? view('filament.pages.taxonomy.create-action', ['label' => $label, 'event' => $event])->render()
            : '';
    }

    /**
     * An editor page's top bar: its unsaved state, Discard and Save, which
     * dispatch these events for the page to handle. Save waits for a change
     * unless the page saves an unchanged draft too.
     */
    private static function editorActions(string $label, ?string $unsaved, string $discard, string $save, bool $savesUnchanged = false): string
    {
        return view('filament.pages.editor.topbar', ['label' => $label, 'unsaved' => $unsaved, 'discard' => $discard, 'save' => $save, 'savesUnchanged' => $savesUnchanged])->render();
    }
}
