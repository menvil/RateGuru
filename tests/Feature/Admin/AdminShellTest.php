<?php

use App\Enums\GameStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EngagementBoardsPage;
use App\Filament\Pages\EngagementChallengesPage;
use App\Filament\Pages\EngagementLevelsPage;
use App\Filament\Pages\EngagementMedalsPage;
use App\Filament\Pages\EngagementOverviewPage;
use App\Filament\Pages\EngagementPrizesPage;
use App\Filament\Pages\EngagementQuestsPage;
use App\Filament\Pages\EngagementSignalsPage;
use App\Filament\Pages\EngagementStreaksPage;
use App\Filament\Pages\EngagementTitlesPage;
use App\Filament\Pages\ExperimentsPage;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\LanguagesPage;
use App\Filament\Pages\MediaDiagnosticsPage;
use App\Filament\Pages\ProjectSettingsPage;
use App\Filament\Pages\PushNotificationsPage;
use App\Filament\Pages\SiteTextSuggestionsPage;
use App\Filament\Pages\StudioActionQueue;
use App\Filament\Pages\StudioSampleLibrary;
use App\Filament\Pages\TrafficSourcesPage;
use App\Filament\Pages\TranslationAiPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Filament\Pages\TranslationGlossaryPage;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Comments\CommentResource;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Personas\PersonaResource;
use App\Filament\Resources\Posts\PostResource;
use App\Filament\Resources\RatingGroups\RatingGroupResource;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Resources\Tags\TagResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\AdminShellNavigation;
use App\Livewire\Admin\Sidebar;
use App\Livewire\Admin\Topbar;
use App\Models\Game;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\StudioPlan;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use App\Support\Auth\SessionGeneration;
use Filament\Facades\Filament;
use Filament\Livewire\Sidebar as FilamentSidebar;
use Filament\Livewire\Topbar as FilamentTopbar;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The Admin v2 shell: the sidebar and top bar every admin page now sits in.
 * Navigation comes from Filament's own registered navigation, so these tests
 * read the rendered sidebar to prove what a user actually sees and can open.
 */

/** Every production destination before the shell, in the Admin v2 order. */
const ADMIN_SHELL_DESTINATIONS = [
    'Overview' => ['Dashboard'],
    'Moderation' => ['Posts', 'Comments', 'Reports', 'Users', 'Personas'],
    'Content' => ['Categories', 'Tags', 'Rating groups'],
    'Content Studio' => ['Publications & plans', 'Action queue', 'Sample library'],
    'Growth' => ['Games', 'Experiments', 'Analytics', 'Traffic sources', 'Notifications'],
    'Engagement' => ['Overview', 'Levels and XP', 'Medals', 'Streaks', 'Quests', 'Challenges', 'Prizes', 'Leaderboards', 'Titles', 'Signals'],
    'Localization' => ['Languages', 'Translation Center', 'Suggestions', 'Glossary', 'Translation AI'],
    'Configuration' => ['Project settings'],
    'System' => ['Media diagnostics'],
];

/** The label of the destination the sidebar marks as the current page. */
function adminShellCurrent(string $html): ?string
{
    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $current = $xpath->query('//nav[@aria-label="Admin navigation"]//a[@aria-current="page"]');

    expect($current->length)->toBeLessThanOrEqual(1);

    return $current->length === 1
        ? trim((string) $xpath->query('.//span[contains(@class, "rg-admin-nav-item__label")]', $current->item(0))->item(0)?->textContent)
        : null;
}

beforeEach(function () {
    ProjectSettings::factory()->create();
});

it('replaces Filament\'s sidebar and top bar with the Admin v2 shell', function () {
    $panel = Filament::getPanel('admin');

    expect($panel->getSidebarLivewireComponent())->toBe(Sidebar::class)
        ->not->toBe(FilamentSidebar::class)
        ->and($panel->getTopbarLivewireComponent())->toBe(Topbar::class)
        ->not->toBe(FilamentTopbar::class)
        ->and($panel->getNavigationGroups())->toBe(AdminNavigationGroup::all())
        ->and($panel->hasDarkMode())->toBeFalse();
});

it('draws every admin page inside the Admin v2 shell', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/admin')
        ->assertOk()
        ->assertSee('rg-admin-shell-sidebar', false)
        ->assertSee('rg-admin-shell-topbar', false)
        ->assertSee('<nav class="rg-admin-sidebar__nav" aria-label="Admin navigation"', false)
        ->assertDontSee('fi-sidebar-nav-groups', false)
        ->assertDontSee('class="fi-topbar"', false);
});

it('keeps every admin page still under its dialogs and drawers with one counted lock, which no admin view goes around', function () {
    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk()->getContent();

    // The lock is the admin's script's, which every admin page loads once (AdminThemeTest): the page carries none of it.
    expect($html)->not->toContain("Alpine.directive('admin-scroll-lock'")
        ->and(substr_count((string) file_get_contents(resource_path('js/admin/scroll-lock.js')), "Alpine.directive('admin-scroll-lock'"))->toBe(1)
        ->and((string) file_get_contents(base_path(AdminPanelProvider::SCRIPTS)))->toContain('registerScrollLock(Alpine);', 'watchScrollLock();');

    // A lock of its own on the document notes the overflow it found and puts it back as it lets go: two overlays
    // removed by one answer let go in the wrong order and leave the page still. The focus trap's noscroll is one,
    // brought in directly or with the public site's x-ui.modal; an overflow, or a class that hides it, written on the
    // root or the body is another. Other classes on them are none of this guard's business.
    $locks = '/x-trap(\.[a-z]+)*\.noscroll|<x-ui\.modal\b|(documentElement|body)\.(style\.overflow|style\.setProperty\(\s*[\'"]overflow|classList\.(add|toggle)\(\s*[\'"][^\'"]*(overflow|scroll)[^\'"]*[\'"])/';

    expect(preg_match($locks, '<div x-trap.inert.noscroll="open">'))->toBe(1)
        ->and(preg_match($locks, '<x-ui.modal name="report">'))->toBe(1)
        ->and(preg_match($locks, "document.documentElement.classList.add('overflow-hidden')"))->toBe(1)
        ->and(preg_match($locks, "document.body.style.overflow = 'hidden'"))->toBe(1)
        ->and(preg_match($locks, "document.body.classList.add('rg-admin-dragging')"))->toBe(0)
        ->and(preg_match($locks, '<div x-trap.inert="! closing">'))->toBe(0);

    // The admin's views, and the admin's scripts their code is in.
    $own = collect(File::allFiles(resource_path('views')))
        ->filter(fn (SplFileInfo $view): bool => preg_match('#^(components/admin|filament|livewire/admin)/#', $view->getRelativePathname()) === 1)
        ->merge(File::allFiles(resource_path('js/admin')))
        ->filter(fn (SplFileInfo $file): bool => preg_match($locks, (string) file_get_contents($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getPathname())
        ->values()
        ->all();

    expect($own)->toBe([]);
});

it('gives every admin page, sign-in included, the site\'s own icon', function () {
    // Without a declared icon the browser asks for /favicon.ico again on every
    // address change the admin makes — each keystroke in a search that keeps
    // its query in the URL.
    $icon = '<link rel="icon" href="'.asset('favicon.svg').'" />';

    expect(filesize(public_path('favicon.svg')))->toBeGreaterThan(0);

    $this->get('/admin/login')->assertOk()->assertSee($icon, false);

    $this->actingAs(User::factory()->admin()->create())
        ->get(LanguagesPage::getUrl())
        ->assertOk()
        ->assertSee($icon, false);
});

it('groups the navigation exactly as the Admin v2 contract does', function () {
    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin')->getContent();

    $navigation = adminShellNavigation($html);

    expect(array_keys($navigation))->toBe(array_keys(ADMIN_SHELL_DESTINATIONS));

    foreach (ADMIN_SHELL_DESTINATIONS as $section => $labels) {
        expect(array_keys($navigation[$section]))->toBe($labels);
    }
});

it('offers no destination that does not exist yet, nor developer and hidden pages', function () {
    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin')->getContent();
    $links = collect(adminShellNavigation($html))->flatMap(fn (array $items): array => $items);

    expect($links->values()->filter(fn (string $url): bool => str_contains($url, 'dev/ui-kit')))->toBeEmpty()
        ->and($links->values()->filter(fn (string $url): bool => str_contains($url, 'moderation-dashboard')))->toBeEmpty()
        ->and($links->values()->filter(fn (string $url): bool => in_array($url, ['', '#'], true) || str_starts_with($url, 'javascript:')))->toBeEmpty();
});

it('still reaches every screen the admin had before the shell', function () {
    $admin = User::factory()->admin()->create();
    $links = collect(adminShellNavigation($this->actingAs($admin)->get('/admin')->getContent()))
        ->flatMap(fn (array $items): array => $items);

    expect($links->keys()->sort()->values()->all())
        ->toBe(collect(ADMIN_SHELL_DESTINATIONS)->flatten()->sort()->values()->all());

    foreach ($links as $label => $url) {
        $response = $this->get($url);

        expect($response->getStatusCode())->toBe(200, "{$label} ({$url}) answered {$response->getStatusCode()}");
    }
});

it('marks the destination of the current page', function (string $path, string $active) {
    $html = $this->actingAs(User::factory()->admin()->create())->get($path)->assertOk()->getContent();

    expect(adminShellCurrent($html))->toBe($active);
})->with([
    'dashboard' => ['/admin', 'Dashboard'],
    'posts' => ['/admin/posts', 'Posts'],
    'categories' => ['/admin/categories', 'Categories'],
    'languages' => ['/admin/languages', 'Languages'],
    'translation center' => ['/admin/translation-center', 'Translation Center'],
    'translation ai' => ['/admin/translation-ai', 'Translation AI'],
    'translation glossary' => ['/admin/translation-glossary', 'Glossary'],
    'project settings' => ['/admin/project-settings', 'Project settings'],
    'media diagnostics' => ['/admin/media-diagnostics', 'Media diagnostics'],
    'personas' => ['/admin/personas', 'Personas'],
    'publications and plans' => ['/admin/studio-plans', 'Publications & plans'],
    'action queue' => ['/admin/studio-actions', 'Action queue'],
    'sample library' => ['/admin/studio-samples', 'Sample library'],
    'analytics' => ['/admin/analytics', 'Analytics'],
    'engagement levels and xp' => ['/admin/engagement/levels', 'Levels and XP'],
    'engagement medals' => ['/admin/engagement/medals', 'Medals'],
    'one engagement medal' => ['/admin/engagement/medals/voter', 'Medals'],
    'engagement streaks' => ['/admin/engagement/streaks', 'Streaks'],
    'engagement quests' => ['/admin/engagement/quests', 'Quests'],
    'one engagement quest' => ['/admin/engagement/quests/daily-set', 'Quests'],
    'engagement challenges' => ['/admin/engagement/challenges', 'Challenges'],
    'engagement prizes' => ['/admin/engagement/prizes', 'Prizes'],
    'engagement leaderboards' => ['/admin/engagement/boards', 'Leaderboards'],
    'engagement titles' => ['/admin/engagement/titles', 'Titles'],
    'engagement overview' => ['/admin/engagement', 'Overview'],
    'engagement signals' => ['/admin/engagement/signals', 'Signals'],
]);

it('keeps a resource marked on its create and edit pages, with a breadcrumb back to its list', function (Closure $url, string $active) {
    // One request per case: Filament reads the active state from the request
    // the page was first rendered for.
    $this->actingAs(User::factory()->admin()->create());

    $html = $this->get($url())->assertOk()->getContent();

    expect(adminShellCurrent($html))->toBe($active);

    $listUrl = collect(adminShellNavigation($html))->flatMap(fn (array $items): array => $items)[$active];

    // The last breadcrumb step is the resource, linked back to its list, not the current page.
    expect($html)->toContain('<a class="rg-admin-breadcrumb__link" href="'.e($listUrl).'">'.e($active).'</a>')
        ->not->toContain('rg-admin-breadcrumb__current');
})->with([
    'rating group create' => [fn (): string => RatingGroupResource::getUrl('create'), 'Rating groups'],
    'rating group edit' => [fn (): string => RatingGroupResource::getUrl('edit', ['record' => RatingGroup::factory()->create()]), 'Rating groups'],
    'publication create' => [fn (): string => StudioPlanResource::getUrl('create'), 'Publications & plans'],
    'publication edit' => [fn (): string => StudioPlanResource::getUrl('edit', ['record' => StudioPlan::factory()->create()]), 'Publications & plans'],
]);

it('leads back to Experiments from a period’s results, which open at the page’s own address', function () {
    $this->actingAs(User::factory()->admin()->create());
    $url = ExperimentsPage::getUrl();

    expect($this->get($url)->assertOk()->getContent())->toContain('aria-current="page">Experiments');

    $period = $this->get(ExperimentsPage::getUrl(['period' => 1]))->assertOk()->getContent();

    expect(adminShellCurrent($period))->toBe('Experiments')
        ->and($period)->toContain('<a class="rg-admin-breadcrumb__link" href="'.e($url).'">Experiments</a>')
        ->not->toContain('rg-admin-breadcrumb__current');
});

it('carries Analytics’ period in the top bar, beside its breadcrumb', function () {
    $this->travelTo(now()->setDate(2026, 11, 18));

    $html = $this->actingAs(User::factory()->admin()->create())->get(GrowthAnalyticsPage::getUrl(['period' => '7d']))->assertOk()->getContent();
    $topbar = substr($html, (int) strpos($html, 'class="rg-admin rg-admin-shell-topbar"'), 6000);

    expect(adminShellCurrent($html))->toBe('Analytics')
        ->and($topbar)->toContain('aria-current="page">Analytics')
        ->and($topbar)->toContain('x-on:rg-admin-analytics-range.window')
        ->and($topbar)->toContain('>12 Nov — 18 Nov 2026</span>');
});

it('keeps Analytics’ own breadcrumb on its Games tab, naming no game', function () {
    $game = Game::factory()->status(GameStatus::Live)->create(['title' => 'Trust Your Taste']);

    $html = $this->actingAs(User::factory()->admin()->create())->get(GrowthAnalyticsPage::getUrl(['tab' => 'games', 'game' => $game->id]))->assertOk()->getContent();
    $topbar = substr($html, (int) strpos($html, 'class="rg-admin rg-admin-shell-topbar"'), 6000);

    expect(adminShellCurrent($html))->toBe('Analytics')
        ->and($topbar)->toContain('aria-current="page">Analytics')
        ->and($topbar)->not->toContain('Trust Your Taste')
        ->and($topbar)->not->toContain('rg-admin-breadcrumb__link');
});

it('names the section and page in the breadcrumb without loading any record', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/admin/posts')
        ->assertSeeInOrder(['rg-admin-breadcrumb__section', 'Moderation', 'rg-admin-breadcrumb__separator', 'aria-current="page">Posts'], false);
});

it('shows a moderator only the destinations Filament lets a moderator open', function () {
    $moderator = User::factory()->moderator()->create();
    $this->actingAs($moderator);

    $links = collect(adminShellNavigation($this->get('/admin')->assertOk()->getContent()))
        ->flatMap(fn (array $items): array => $items);

    $allowed = collect([
        'Dashboard' => Dashboard::canAccess(),
        'Posts' => PostResource::canAccess(),
        'Comments' => CommentResource::canAccess(),
        'Reports' => ReportResource::canAccess(),
        'Users' => UserResource::canAccess(),
        'Categories' => CategoryResource::canAccess(),
        'Tags' => TagResource::canAccess(),
        'Rating groups' => RatingGroupResource::canAccess(),
        'Publications & plans' => StudioPlanResource::canAccess(),
        'Action queue' => StudioActionQueue::canAccess(),
        'Sample library' => StudioSampleLibrary::canAccess(),
        'Personas' => PersonaResource::canAccess(),
        'Experiments' => ExperimentsPage::canAccess(),
        'Analytics' => GrowthAnalyticsPage::canAccess(),
        'Levels and XP' => EngagementLevelsPage::canAccess(),
        'Medals' => EngagementMedalsPage::canAccess(),
        'Streaks' => EngagementStreaksPage::canAccess(),
        'Quests' => EngagementQuestsPage::canAccess(),
        'Challenges' => EngagementChallengesPage::canAccess(),
        'Prizes' => EngagementPrizesPage::canAccess(),
        'Leaderboards' => EngagementBoardsPage::canAccess(),
        'Titles' => EngagementTitlesPage::canAccess(),
        'Overview' => EngagementOverviewPage::canAccess(),
        'Signals' => EngagementSignalsPage::canAccess(),
        'Languages' => LanguagesPage::canAccess(),
        'Project settings' => ProjectSettingsPage::canAccess(),
        'Media diagnostics' => MediaDiagnosticsPage::canAccess(),
    ]);

    expect($links->keys()->sort()->values()->all())
        ->toBe($allowed->filter()->keys()->sort()->values()->all())
        // Under the current policies: the moderation screens and Tags, nothing admin-only.
        ->and($links->keys()->sort()->values()->all())->toBe(['Comments', 'Dashboard', 'Posts', 'Reports', 'Tags', 'Users']);

    foreach ($links as $label => $url) {
        expect($this->get($url)->getStatusCode())->toBe(200, "{$label} is offered to a moderator but refused");
    }

    $this->get(LanguagesPage::getUrl())->assertForbidden();
    $this->get(ProjectSettingsPage::getUrl())->assertForbidden();
    $this->get(PersonaResource::getUrl('index'))->assertForbidden();
    $this->get(StudioPlanResource::getUrl('index'))->assertForbidden();
    $this->get(StudioActionQueue::getUrl())->assertForbidden();
    $this->get(StudioSampleLibrary::getUrl())->assertForbidden();
    $this->get(ExperimentsPage::getUrl())->assertForbidden();
    $this->get(GrowthAnalyticsPage::getUrl())->assertForbidden();
    $this->get(PushNotificationsPage::getUrl())->assertForbidden();
    $this->get(EngagementLevelsPage::getUrl())->assertForbidden();
    $this->get(EngagementMedalsPage::getUrl())->assertForbidden();
    $this->get(EngagementStreaksPage::getUrl())->assertForbidden();
    $this->get(EngagementQuestsPage::getUrl())->assertForbidden();
    $this->get(EngagementBoardsPage::getUrl())->assertForbidden();
    $this->get(EngagementTitlesPage::getUrl())->assertForbidden();
    $this->get(EngagementOverviewPage::getUrl())->assertForbidden();
    $this->get(EngagementSignalsPage::getUrl())->assertForbidden();
});

it('lets nobody past the panel\'s own access check', function () {
    $this->get('/admin')->assertRedirect(route('filament.admin.auth.login'));

    $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
    $this->actingAs(User::factory()->admin()->banned()->create())->get('/admin')->assertForbidden();
});

it('never draws an item Filament\'s navigation considers invisible', function () {
    Filament::getPanel('admin')->navigationItems([
        NavigationItem::make('Visible extra')->url('/admin/visible-extra')->group(AdminNavigationGroup::SYSTEM)->sort(99),
        NavigationItem::make('Hidden extra')->url('/admin/hidden-extra')->group(AdminNavigationGroup::SYSTEM)->visible(false),
    ]);

    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin')->getContent();
    $system = adminShellNavigation($html)['System'];

    expect($system)->toHaveKey('Visible extra')
        ->not->toHaveKey('Hidden extra')
        ->and($html)->not->toContain('hidden-extra');
});

it('has an Admin v2 icon for every production destination', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk();

    $keys = collect(AdminShellNavigation::sections())->flatMap(fn (array $section): array => $section['items'])->pluck('key');

    expect($keys)->toHaveCount(34);

    foreach ($keys as $key) {
        expect(array_key_exists($key, AdminShellNavigation::ICONS))->toBeTrue("{$key} has no Admin v2 icon");
    }

    expect(AdminShellNavigation::ICONS)->toBe([
        Dashboard::class => 'layout-grid',
        PostResource::class => 'image',
        CommentResource::class => 'message-square',
        ReportResource::class => 'flag',
        UserResource::class => 'users',
        CategoryResource::class => 'folder',
        TagResource::class => 'tag',
        RatingGroupResource::class => 'star',
        StudioPlanResource::class => 'newspaper',
        StudioActionQueue::class => 'list-checks',
        StudioSampleLibrary::class => 'files',
        PersonaResource::class => 'bot',
        GameResource::class => 'gamepad-2',
        ExperimentsPage::class => 'flask-conical',
        GrowthAnalyticsPage::class => 'chart-no-axes-column',
        TrafficSourcesPage::class => 'megaphone',
        PushNotificationsPage::class => 'bell-ring',
        EngagementLevelsPage::class => 'trophy',
        EngagementMedalsPage::class => 'award',
        EngagementStreaksPage::class => 'flame',
        EngagementQuestsPage::class => 'list-checks',
        EngagementChallengesPage::class => 'flag',
        EngagementPrizesPage::class => 'badge-check',
        EngagementBoardsPage::class => 'trophy',
        EngagementTitlesPage::class => 'crown',
        EngagementOverviewPage::class => 'gauge',
        EngagementSignalsPage::class => 'radio',
        LanguagesPage::class => 'globe',
        TranslationCenterPage::class => 'languages',
        SiteTextSuggestionsPage::class => 'clipboard-check',
        TranslationAiPage::class => 'bot',
        TranslationGlossaryPage::class => 'book-a',
        ProjectSettingsPage::class => 'settings-2',
        MediaDiagnosticsPage::class => 'hard-drive',
    ]);
});

it('maps Filament badge colours to badge tones', function () {
    expect(AdminShellNavigation::badgeTone('danger'))->toBe('danger')
        ->and(AdminShellNavigation::badgeTone('warning'))->toBe('warning')
        ->and(AdminShellNavigation::badgeTone('success'))->toBe('success')
        ->and(AdminShellNavigation::badgeTone('info'))->toBe('info')
        ->and(AdminShellNavigation::badgeTone('primary'))->toBe('neutral')
        ->and(AdminShellNavigation::badgeTone(null))->toBe('neutral');
});

it('draws a badge a navigation item provides, without the shell counting anything itself', function () {
    Filament::getPanel('admin')->navigationItems([
        NavigationItem::make('Queue')->url('/admin/queue')->group(AdminNavigationGroup::SYSTEM)->sort(99)->badge('7', 'warning'),
    ]);

    $this->actingAs(User::factory()->admin()->create())
        ->get('/admin')
        ->assertSee('rg-admin-badge--warning rg-admin-badge--pill rg-admin-nav-item__badge', false)
        ->assertSee('rg-admin-nav-item__dot rg-admin-nav-item__dot--warning', false);
});

it('runs no queries of its own to draw the shell, only the counts its destinations give', function () {
    $this->actingAs(User::factory()->admin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    DB::enableQueryLog();

    Livewire::test(Sidebar::class)->assertOk();
    Livewire::test(Topbar::class)->assertOk();

    // Posts gives its count of posts waiting for review, Comments its count
    // of reported comments still visible, Reports its open reports, Media
    // diagnostics the missing masters of the last completed audit and
    // Experiments its comparisons running now, Suggestions the suggestions
    // waiting for a decision, once per navigation drawn; every other query
    // would be the shell's own.
    // Translation notices: for an administrator without any, only whether there is one, once a top bar drawn.
    [$notices, $queries] = collect(DB::getQueryLog())->pluck('query')
        ->partition(fn (string $query): bool => preg_match('/from [`"]notifications[`"]/', $query) === 1);

    expect($notices)->toHaveCount(1)
        ->and($notices->first())->toContain('exists');

    [$counts, $others] = $queries
        ->partition(fn (string $query): bool => preg_match('/count\(\*\).* from [`"](posts|comments|reports)[`"] where [`"]status[`"] = \?/', $query) === 1
            || preg_match('/^select [`"]missing_masters[`"] from [`"]media_audit_runs[`"] where [`"]status[`"] = \?/', $query) === 1
            || preg_match('/^select count\(\*\) as [`"]?aggregate[`"]? from [`"]game_traffic_periods[`"] inner join [`"]games[`"]/', $query) === 1
            || preg_match('/^select count\(\*\) as [`"]?aggregate[`"]? from [`"]site_text_suggestions[`"] where [`"]status[`"] = \?/', $query) === 1);

    expect($counts)->not->toBeEmpty();

    foreach (['posts', 'comments', 'reports', 'media', 'translations', 'count('] as $counted) {
        expect($others->implode("\n"))->not->toContain($counted);
    }
});

it('carries every state of the responsive sidebar in one markup', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->get('/admin')
        ->assertOk()
        // The overlay drawer and its scrim, shared by the rail and narrow screens.
        ->assertSee('x-bind:class="{ \'rg-admin-sidebar--open\': open }"', false)
        ->assertSee('class="rg-admin-shell-scrim"', false)
        // Controls, each with an accessible name.
        ->assertSee('aria-label="Expand navigation"', false)
        ->assertSee('aria-label="Close navigation"', false)
        ->assertSee('aria-label="Open navigation"', false)
        ->assertSee('aria-controls="rg-admin-sidebar"', false)
        // Rail labels and tooltips.
        ->assertSee('data-tooltip="Posts"', false)
        ->assertSee('<span class="rg-admin-nav-item__label">Posts</span>', false)
        ->assertSee('class="rg-admin-shell-tooltip"', false);
});

it('identifies the signed-in user and signs out through Filament\'s own logout', function () {
    $admin = User::factory()->admin()->create(['name' => 'Daria Kovaleva', 'email' => 'daria@example.com']);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertSee('<span class="rg-admin-account__name">Daria Kovaleva</span>', false)
        ->assertSee('<span class="rg-admin-account__role">Administrator</span>', false)
        ->assertSee('daria@example.com')
        ->assertSee('>DK</span>', false)
        ->assertSee('action="'.e(filament()->getLogoutUrl()).'"', false)
        ->assertSee('Sign out');

    $this->post(filament()->getLogoutUrl())->assertRedirect();

    $this->assertGuest();
});

it('offers no workspace switcher or profile page', function () {
    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin')->getContent();

    expect($html)
        ->toContain('<span class="rg-admin-workspace__name">RateGuru</span>')
        ->not->toContain('Profile')
        ->not->toContain('Switch workspace');
});

it('leads from the site\'s name to its home page, in a tab of its own, on every admin page', function (string $path) {
    $html = $this->actingAs(User::factory()->admin()->create(['locale' => 'ru']))->get($path)->assertOk()->getContent();

    preg_match_all('/<a(?=[^>]*rg-admin-workspace)[^>]*>/s', $html, $links);

    expect($links[0])->toHaveCount(1)
        // The plain address, which the site opens in its reader's own language.
        ->and($links[0][0])->toContain('href="'.url('/').'"')
        ->toContain('target="_blank"')
        ->toContain('rel="noopener"')
        ->toContain('aria-label="RateGuru: open the site"');
})->with(['/admin', '/admin/languages']);

it('leads a translator to the site too', function () {
    $this->actingAs(User::factory()->translator()->create())
        ->get(TranslationCenterPage::getUrl())
        ->assertOk()
        ->assertSee('aria-label="RateGuru: open the site"', false);
});

it('puts the admin search under the workspace in the sidebar, not in the top bar', function () {
    $html = $this->actingAs(User::factory()->admin()->create())->get('/admin')->getContent();

    $sidebar = substr($html, (int) strpos($html, 'class="rg-admin rg-admin-shell-sidebar"'));
    $topbar = substr($html, (int) strpos($html, 'class="rg-admin rg-admin-shell-topbar"'), 4000);

    expect($sidebar)->toContain('class="rg-admin-sidebar__search"')
        ->and(strpos($sidebar, 'rg-admin-sidebar__header'))->toBeLessThan(strpos($sidebar, 'rg-admin-sidebar__search'))
        ->and(strpos($sidebar, 'rg-admin-sidebar__search'))->toBeLessThan(strpos($sidebar, 'rg-admin-sidebar__nav'))
        ->and($sidebar)->toContain('id="rg-admin-search"')
        ->toContain('placeholder="Search posts, users"')
        ->toContain('aria-keyshortcuts="Meta+K Control+K"')
        ->toContain('class="rg-admin-kbd"')
        // The shortcut lives on the sidebar, which can open itself first.
        ->toContain('x-on:keydown.meta.k.window="focusSearch($event)"')
        ->toContain('x-on:keydown.ctrl.k.window="focusSearch($event)"')
        ->and($topbar)->not->toContain('rg-admin-search')
        ->not->toContain('fi-global-search');
});

it('ends an admin session of an older generation, as the site does', function () {
    $admin = User::factory()->admin()->create(['session_generation' => 'current-generation']);

    $this->actingAs($admin)
        ->withSession([SessionGeneration::SESSION_KEY => 'older-generation'])
        ->get('/admin')
        ->assertRedirect(route('login'));

    $this->assertGuest();
});
