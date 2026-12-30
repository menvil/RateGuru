<?php

use App\Filament\Pages\AdminUiKit;
use App\Filament\Pages\EngagementMedalsPage;
use App\Filament\Pages\EngagementSignalsPage;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Pages\LanguagesPage;
use App\Filament\Pages\ProjectSettingsPage;
use App\Filament\Pages\PushNotificationsPage;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\StudioSampleLibrary;
use App\Filament\Pages\TrafficSourcesPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Games\Pages\EditGameContent;
use App\Filament\Resources\Games\Pages\EditGameFlow;
use App\Filament\Resources\Games\Pages\PreviewGame;
use App\Filament\Resources\RatingGroups\Pages\EditRatingGroup;
use App\Filament\Resources\RatingGroups\RatingGroupResource;
use App\Filament\Resources\Reports\Pages\ListReports;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Resources\StudioPlans\Pages\CreateStudioPlan;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Filament\Resources\Tags\TagResource;
use App\Models\RatingGroup;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The admin panel's custom Filament theme: one compiled Vite entry that layers
 * the Admin v2 tokens and components on Filament's own theme, and carries the
 * fix to Filament components that used to be an inline stylesheet.
 */
const ADMIN_THEME_ENTRY = 'resources/css/filament/admin/theme.css';

/**
 * The colour an Admin v2 token resolves to, following var() references through
 * tokens.css, as a lowercase #rrggbb.
 */
/**
 * What an admin component stylesheet has outside the one components layer it
 * must be: null when the file is that layer alone, the first block opening at
 * its start and closing at its end; otherwise what lies outside. Braces in
 * comments and strings are not counted.
 */
function adminStylesheetOutsideItsLayer(string $css): ?string
{
    $opening = "@layer components {\n";

    if (! str_starts_with($css, $opening)) {
        return 'the file does not open with the components layer';
    }

    $depth = 1;
    $length = strlen($css);

    for ($at = strlen($opening); $at < $length; $at++) {
        $character = $css[$at];

        if ($character === '/' && ($css[$at + 1] ?? '') === '*') {
            $end = strpos($css, '*/', $at + 2);
            $at = $end === false ? $length : $end + 1;

            continue;
        }

        if ($character === '"' || $character === "'") {
            for ($at++; $at < $length && $css[$at] !== $character; $at++) {
                if ($css[$at] === '\\') {
                    $at++;
                }
            }

            continue;
        }

        if ($character === '{') {
            $depth++;
        } elseif ($character === '}' && --$depth === 0) {
            $after = substr($css, $at + 1);

            return trim($after) === '' ? null : 'after the layer closes: '.substr(trim($after), 0, 60);
        }
    }

    return 'the layer is never closed';
}

function adminThemeTokenColour(string $token): string
{
    $tokens = (string) file_get_contents(resource_path('css/filament/admin/tokens.css'));

    expect(preg_match('/^\s*'.preg_quote($token, '/').':\s*([^;]+);/m', $tokens, $match))
        ->toBe(1, "tokens.css does not declare {$token}");

    $value = trim($match[1]);

    if (preg_match('/^var\((--[a-z0-9-]+)\)$/', $value, $reference) === 1) {
        return adminThemeTokenColour($reference[1]);
    }

    expect($value)->toMatch('/^#[0-9a-f]{6}$/i', "{$token} is not a plain #rrggbb colour");

    return strtolower($value);
}

it('gives the admin panel its own Vite theme', function () {
    expect(filament()->getPanel('admin')->getViteTheme())->toBe(ADMIN_THEME_ENTRY);
});

it('builds the admin theme alongside the application assets', function () {
    $config = (string) file_get_contents(base_path('vite.config.js'));

    preg_match('/input:\s*\[([^\]]*)\]/', $config, $input);

    expect($input[1] ?? '')
        ->toContain("'resources/css/app.css'")
        ->toContain("'resources/js/app.js'")
        ->toContain("'".ADMIN_THEME_ENTRY."'")
        ->toContain("'".AdminPanelProvider::SCRIPTS."'");
});

it('layers the Admin v2 tokens and components on Filament\'s own theme', function () {
    $theme = (string) file_get_contents(base_path(ADMIN_THEME_ENTRY));

    preg_match_all("/@import\s+'([^']+)';/", $theme, $imports);
    preg_match_all("/@source\s+'([^']+)';/", $theme, $sources);

    expect($imports[1])->toBe([
        '../../../../vendor/filament/filament/resources/css/theme.css',
        './tokens.css',
        './components.css',
    ])->and($sources[1])->toBe([
        '../../../../app/Filament/**/*',
        '../../../../resources/views/filament/**/*',
        '../../../../resources/views/components/admin/**/*',
        '../../../../resources/js/admin/**/*',
    ]);

    foreach ($imports[1] as $import) {
        expect(realpath(dirname(base_path(ADMIN_THEME_ENTRY)).'/'.$import))->not->toBeFalse("{$import} does not exist");
    }
});

it('imports every component stylesheet once, each in the components layer', function () {
    $imported = adminComponentStylesheets();
    $present = array_values(array_filter(
        stylesheets(),
        fn (string $path): bool => str_starts_with($path, 'css/filament/admin/kit/') || str_starts_with($path, 'css/filament/admin/screens/'),
    ));
    $sorted = $imported;
    sort($sorted);

    // A file left out of components.css would drop its rules from the theme without a word.
    expect($imported)->not->toBeEmpty()
        ->and($imported)->toBe(array_values(array_unique($imported)))
        ->and($sorted)->toBe($present);

    // In the components layer, as every Admin v2 rule is: outside it a rule would outrank Filament's utilities.
    foreach ($imported as $path) {
        expect(adminStylesheetOutsideItsLayer((string) file_get_contents(resource_path($path))))
            ->toBeNull("resources/{$path} has CSS outside the components layer it opens");
    }
});

it('finds CSS left outside the components layer, however it sits there', function (string $css, bool $outside) {
    expect(adminStylesheetOutsideItsLayer($css) !== null)->toBe($outside);
})->with([
    'all of it in the layer' => ["@layer components {\n    .rg-admin-a { color: var(--a); }\n}\n", false],
    'a brace in a comment or a string' => ["@layer components {\n    /* } */\n    .rg-admin-a::after { content: '}'; }\n}\n", false],
    'a rule after the layer' => ["@layer components {\n    .rg-admin-a { color: var(--a); }\n}\n.rg-admin-b { color: var(--b); }\n}\n", true],
    'a one-line rule after the layer' => ["@layer components {\n    .rg-admin-a { color: var(--a); }\n}\n.rg-admin-b{}\n", true],
    'a second layer block' => ["@layer components {\n    .rg-admin-a { color: var(--a); }\n}\n@layer components {\n    .rg-admin-b { color: var(--b); }\n}\n", true],
    'a rule before the layer' => [".rg-admin-b { color: var(--b); }\n@layer components {\n    .rg-admin-a { color: var(--a); }\n}\n", true],
    'a layer never closed' => ["@layer components {\n    .rg-admin-a { color: var(--a); }\n", true],
]);

it('keeps admin styling in the compiled theme rather than an inline stylesheet', function () {
    $provider = (string) file_get_contents(app_path('Providers/Filament/AdminPanelProvider.php'));
    $theme = (string) file_get_contents(base_path(ADMIN_THEME_ENTRY));

    // The panel registers render hooks for page actions in the top bar (TOPBAR_END);
    // none of them may draw into the head, where an inline stylesheet would go.
    expect(resource_path('views/filament/admin/styles.blade.php'))->not->toBeFile()
        ->and($provider)->not->toContain('PanelsRenderHook::HEAD_')
        ->and($provider)->not->toContain('PanelsRenderHook::STYLES_')
        ->and($provider)->not->toContain('<style')
        ->and($provider)->not->toContain('filament.admin.styles')
        // The fix the inline stylesheet carried, for the controls Filament
        // still draws, now lives in the theme.
        ->and($theme)->toContain("input[type='checkbox']:not(:disabled)")
        ->and($theme)->toContain("input[type='file']:not(:disabled)::file-selector-button");
});

it('loads the theme on admin pages through Vite', function () {
    // Feature tests render without a build (tests/Pest.php), so for this one
    // test Vite is put back and pointed at a dev server, which needs no
    // manifest: the page must ask it for the theme entry, and carry none of
    // the theme's rules inline. That the entry compiles and styles the panel is
    // the Browser suite's to prove, against the built assets.
    throughViteDevServer(fn () => $this->actingAs(User::factory()->admin()->create())
        ->get('/admin')
        ->assertOk()
        ->assertSee('http://vite.test/'.ADMIN_THEME_ENTRY, false)
        ->assertDontSee("input[type='file']:not(:disabled)::file-selector-button", false));
});

it('loads the admin\'s own scripts on every admin page through Vite', function () {
    // As the theme above: through a dev server the page names the entry it loads, and carries none of its code.
    $html = throughViteDevServer(fn (): string => $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk()->getContent());

    expect(substr_count($html, '<script type="module" src="http://vite.test/'.AdminPanelProvider::SCRIPTS.'"'))->toBe(1)
        ->and($html)->not->toContain("Alpine.data('rgAdminDateTimeField'");
});

it('loads a screen\'s own script on that screen alone, beside the admin\'s', function () {
    $admin = User::factory()->admin()->create();
    $scripts = fn (string $url): array => throughViteDevServer(function () use ($admin, $url): array {
        preg_match_all('#<script type="module" src="http://vite\.test/(resources/js/admin/[^"]+)"#', $this->actingAs($admin)->get($url)->assertOk()->getContent(), $found);

        return $found[1];
    });

    expect($scripts('/admin'))->toBe([AdminPanelProvider::SCRIPTS])
        ->and($scripts(TranslationCenterPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[TranslationCenterPage::class]])
        ->and($scripts(SiteTextsPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[SiteTextsPage::class]])
        ->and($scripts(StudioPlanResource::getUrl('create')))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[CreateStudioPlan::class]])
        ->and(AdminPanelProvider::PAGE_SCRIPTS[EditStudioPlan::class])->toBe(AdminPanelProvider::PAGE_SCRIPTS[CreateStudioPlan::class]);

    // Each is built.
    $config = (string) file_get_contents(base_path('vite.config.js'));

    foreach (array_unique(AdminPanelProvider::PAGE_SCRIPTS) as $entry) {
        expect($config)->toContain("'{$entry}'")
            ->and(base_path($entry))->toBeFile();
    }

    $group = RatingGroup::factory()->create();

    expect($scripts(RatingGroupResource::getUrl('edit', ['record' => $group])))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[EditRatingGroup::class]])
        ->and($scripts(PushNotificationsPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[PushNotificationsPage::class]])
        ->and($scripts(TrafficSourcesPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[TrafficSourcesPage::class]])
        ->and($scripts(GameResource::getUrl('flow', ['record' => publishableGameDraft(1)['game']])))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[EditGameFlow::class]])
        ->and($scripts(EngagementMedalsPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[EngagementMedalsPage::class]])
        ->and($scripts(CategoryResource::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[ManageCategories::class]])
        ->and($scripts(TagResource::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[ManageTags::class]])
        ->and($scripts(LanguagesPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[LanguagesPage::class]])
        // One search over the rows of all three.
        ->and(array_unique([AdminPanelProvider::PAGE_SCRIPTS[ManageCategories::class], AdminPanelProvider::PAGE_SCRIPTS[ManageTags::class], AdminPanelProvider::PAGE_SCRIPTS[LanguagesPage::class]]))->toHaveCount(1)
        ->and($scripts(EngagementSignalsPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[EngagementSignalsPage::class]])
        ->and($scripts(GameResource::getUrl('content', ['record' => publishableGameDraft(1)['game']])))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[EditGameContent::class]])
        ->and($scripts(GameResource::getUrl('preview', ['record' => publishableGameDraft(1)['game']])))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[PreviewGame::class]])
        ->and($scripts(ProjectSettingsPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[ProjectSettingsPage::class]])
        ->and($scripts(GrowthAnalyticsPage::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[GrowthAnalyticsPage::class]])
        ->and($scripts(ReportResource::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[ListReports::class]])
        ->and($scripts(StudioSampleLibrary::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[StudioSampleLibrary::class]])
        ->and($scripts(AdminUiKit::getUrl()))->toBe([AdminPanelProvider::SCRIPTS, AdminPanelProvider::PAGE_SCRIPTS[AdminUiKit::class]]);
});

it('registers every Alpine component an admin view names', function () {
    $sources = fn (string $directory, string $pattern): string => collect(Finder::create()->files()->in($directory)->name($pattern))
        ->map(fn (SplFileInfo $file): string => $file->getContents())->implode("\n");
    $views = $sources(resource_path('views'), '*.blade.php');

    preg_match_all('/x-data="(rgAdmin[A-Za-z]+)\b/', $views, $named);
    preg_match_all("/Alpine\\.data\\('(rgAdmin[A-Za-z]+)'/", $sources(resource_path('js/admin'), '*.js')."\n".$views, $registered);

    expect($named[1])->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($named[1]), $registered[1])))->toBe([]);
});

it('registers in the admin\'s scripts the components the kit\'s fields name', function () {
    expect((string) file_get_contents(base_path(AdminPanelProvider::SCRIPTS)))
        // What an editor page counts its unsaved changes with: its bindings call these by name.
        ->toContain('window.rgAdminEditorChanges = savedValuesChanged;')
        ->toContain('window.rgAdminEditorListChanges = valuesChanged;')
        ->toContain('registerEditorStore(Alpine);')
        ->toContain("Alpine.data('rgAdminDateTimeField', dateTimeField)")
        ->toContain("Alpine.data('rgAdminDateRangeField', dateRangeField)")
        ->and((string) file_get_contents(resource_path('views/components/admin/ui/date-time-field.blade.php')))->toContain('x-data="rgAdminDateTimeField({')
        ->and((string) file_get_contents(resource_path('views/components/admin/ui/date-range-field.blade.php')))->toContain('x-data="rgAdminDateRangeField({');
});

it('keeps the theme additive: Admin v2 rules never restyle Filament components', function () {
    $components = adminComponentRules();

    // Every selector in the component CSS starts from an Admin v2 class.
    preg_match_all('/^\s*([^@\s{}\/*][^{}]*)\{/m', $components, $rules);

    $selectors = collect($rules[1])
        // A nested rule's capture starts at the declarations before it; keep only the selector.
        ->map(fn (string $capture): string => str_contains($capture, ';') ? substr($capture, strrpos($capture, ';') + 1) : $capture)
        // Split selector lists, but not the commas inside :not(…).
        ->flatMap(fn (string $selector): array => preg_split('/,(?![^(]*\))/', $selector) ?: [])
        // A nested selector (& .child) hangs off a parent that is itself checked.
        ->map(fn (string $selector): string => preg_replace('/^&\s*/', '', trim($selector)) ?? '')
        // Keyframe steps are not selectors.
        ->reject(fn (string $selector): bool => preg_match('/^(\d+%|from|to)$/', $selector) === 1)
        ->filter();

    expect($selectors)->not->toBeEmpty()
        ->and($selectors->reject(fn (string $selector): bool => str_starts_with($selector, '.rg-admin'))->values()->all())->toBe([])
        ->and($components)->not->toContain('.fi-');
});

it('measures contrast the way WCAG does', function () {
    // The helper is only as good as its maths: pin it to known ratios.
    expect(round(wcagContrastRatio('#000000', '#ffffff'), 2))->toBe(21.0)
        ->and(round(wcagContrastRatio('#ffffff', '#ffffff'), 2))->toBe(1.0)
        ->and(round(wcagContrastRatio('#99a0ae', '#ffffff'), 2))->toBe(2.63)
        ->and(round(wcagContrastRatio('#68707d', '#f6f7fb'), 2))->toBe(4.67);
});

it('draws tertiary text with WCAG AA contrast on cards and on the app ground', function () {
    // The reference draws tertiary text in gray-400, 2.63:1 on white. The
    // admin deliberately departs from it for text people have to read.
    $tertiary = adminThemeTokenColour('--rg-admin-text-tertiary');

    foreach (['#ffffff', '#f6f7fb'] as $background) {
        expect(wcagContrastRatio($tertiary, $background))->toBeGreaterThanOrEqual(4.5);
    }

    foreach (['--rg-admin-surface-card', '--rg-admin-surface-app', '--rg-admin-surface-sunken'] as $surface) {
        expect(wcagContrastRatio($tertiary, adminThemeTokenColour($surface)))->toBeGreaterThanOrEqual(4.5);
    }

    expect($tertiary)->toBe('#68707d');
});

it('keeps strong, secondary and tertiary text readable and distinct', function () {
    $strong = adminThemeTokenColour('--rg-admin-text-strong');
    $secondary = adminThemeTokenColour('--rg-admin-text-secondary');
    $tertiary = adminThemeTokenColour('--rg-admin-text-tertiary');

    foreach ([$strong, $secondary, $tertiary] as $text) {
        expect(wcagContrastRatio($text, '#ffffff'))->toBeGreaterThanOrEqual(4.5)
            ->and(wcagContrastRatio($text, '#f6f7fb'))->toBeGreaterThanOrEqual(4.5);
    }

    // Each step of the hierarchy is lighter than the one above it.
    expect(wcagContrastRatio($tertiary, '#ffffff'))->toBeLessThan(wcagContrastRatio($secondary, '#ffffff'))
        ->and(wcagContrastRatio($secondary, '#ffffff'))->toBeLessThan(wcagContrastRatio($strong, '#ffffff'));
});

it('keeps the reference palette as delivered', function () {
    // Tertiary text departs from gray-400; gray-400 itself does not change.
    expect(adminThemeTokenColour('--rg-admin-gray-400'))->toBe('#99a0ae')
        ->and(adminThemeTokenColour('--rg-admin-gray-600'))->toBe('#525866')
        ->and(adminThemeTokenColour('--rg-admin-gray-50'))->toBe('#f6f7fb')
        ->and(adminThemeTokenColour('--rg-admin-text-tertiary'))->not->toBe(adminThemeTokenColour('--rg-admin-gray-400'));
});
