<?php

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\AdminUiKit;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Livewire\Admin\UserEditor;
use App\Models\Comment;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\Report;
use App\Models\Tag;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/**
 * The Translator role: let into the panel to translate, in Translation
 * Center's two lists and in every language, and refused everywhere else —
 * a moderator, for its part, translating nothing.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

it('lets a translator into the panel while in good standing, as it does staff', function (UserStatus $status, bool $allowed) {
    $translator = User::factory()->translator()->create(['status' => $status]);

    expect($translator->canAccessPanel(Filament::getPanel('admin')))->toBe($allowed)
        ->and(Gate::forUser($translator)->allows('translate-content'))->toBe($allowed)
        ->and($translator->isStaff())->toBeFalse();
})->with([
    'active' => [UserStatus::Active, true],
    'limited' => [UserStatus::Limited, false],
    'banned' => [UserStatus::Banned, false],
    'shadowbanned' => [UserStatus::Shadowbanned, false],
]);

it('gives translating to an administrator and a translator, never to a moderator or a member', function () {
    expect(Gate::forUser(User::factory()->admin()->create())->allows('translate-content'))->toBeTrue()
        ->and(Gate::forUser(User::factory()->translator()->create())->allows('translate-content'))->toBeTrue()
        ->and(Gate::forUser(User::factory()->moderator()->create())->allows('translate-content'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('translate-content'))->toBeFalse();
});

it('opens Translation Center\'s two lists to a translator, and no other page or resource of the panel', function () {
    $this->actingAs(User::factory()->translator()->create());

    $panel = Filament::getPanel('admin');
    $open = [];

    foreach ($panel->getPages() as $page) {
        // The design kit is served only where the code is worked on, never on a server.
        if ($page::canAccess() && $page !== AdminUiKit::class) {
            $open[] = $page;
        }
    }

    foreach ($panel->getResources() as $resource) {
        if ($resource::canAccess()) {
            $open[] = $resource;
        }
    }

    // The dashboard lets it in only to send it on (below).
    expect($open)->toEqualCanonicalizing([TranslationCenterPage::class, SiteTextsPage::class, Dashboard::class]);

    $this->get(TranslationCenterPage::getUrl())->assertOk();
    $this->get(SiteTextsPage::getUrl())->assertOk();

    foreach ($panel->getPages() as $page) {
        /** @var class-string<Page> $page */
        if (! in_array($page, [...$open, AdminUiKit::class], true) && ! str_contains($page::getSlug(), '{')) {
            $this->get($page::getUrl())->assertForbidden();
        }
    }

    foreach ($panel->getResources() as $resource) {
        if ($resource::hasPage('index')) {
            $this->get($resource::getUrl('index'))->assertForbidden();
        }
    }
});

it('opens the panel on Translation Center for a translator, and on the dashboard for staff', function () {
    $this->actingAs(User::factory()->translator()->create())
        ->get(Dashboard::getUrl())
        ->assertRedirect(TranslationCenterPage::getUrl());

    $this->actingAs(User::factory()->admin()->create())->get(Dashboard::getUrl())->assertOk();
    $this->actingAs(User::factory()->moderator()->create())->get(Dashboard::getUrl())->assertOk();
});

it('shows a translator a sidebar with Translation Center alone, no search and its role', function () {
    $html = $this->actingAs(User::factory()->translator()->create())->get(TranslationCenterPage::getUrl())->assertOk()->getContent();

    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $labels = array_map(
        fn (DOMElement $label): string => trim((string) $label->textContent),
        iterator_to_array($xpath->query('//nav[@aria-label="Admin navigation"]//span[contains(@class, "rg-admin-nav-item__label")]')),
    );

    expect($labels)->toBe(['Translation Center'])
        ->and($html)->not->toContain('rg-admin-global-search')
        ->and($html)->toContain('Translator');
});

it('lets a translator save the project\'s translations, as an administrator does', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    $this->actingAs(User::factory()->translator()->create());

    $page = Livewire::withQueryParams(['locale' => $target])->test(TranslationCenterPage::class);
    $unit = "categories:{$category->id}:name";

    $page->call('save', $unit, $target, 'Грузинская кухня', translationCenterFingerprint($page, $unit))
        ->assertReturned(['saved' => true, 'value' => 'Грузинская кухня']);

    expect($category->fresh()->name_translations[$target] ?? null)->toBe('Грузинская кухня');
});

it('shows a translator no way to change the English it translates from, which stays the administrator\'s', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    $unit = "categories:{$category->id}:name";

    $this->actingAs(User::factory()->translator()->create());
    $page = Livewire::withQueryParams(['locale' => $target])->test(TranslationCenterPage::class);

    expect($page->html())->not->toContain('Edit source<span');
    $page->call('context', $unit, $target)->assertReturned(fn (array $context): bool => $context['sourceUrl'] === null);

    $this->actingAs(User::factory()->admin()->create());
    $admin = Livewire::withQueryParams(['locale' => $target])->test(TranslationCenterPage::class);

    expect($admin->html())->toContain('Edit source<span');
    $admin->call('context', $unit, $target)->assertReturned(fn (array $context): bool => is_string($context['sourceUrl']));
});

it('refuses a translator who loses the role, saves included', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    $translator = User::factory()->translator()->create();
    $this->actingAs($translator);

    $page = Livewire::withQueryParams(['locale' => $target])->test(TranslationCenterPage::class);

    $translator->update(['role' => UserRole::User]);

    $page->call('save', "categories:{$category->id}:name", $target, 'Text')->assertForbidden();

    expect($category->fresh()->name_translations)->toBeNull();
});

it('lets an administrator make a member a translator, saying what the role does first', function () {
    $this->actingAs(User::factory()->admin()->create());
    $person = User::factory()->create();

    $page = Livewire::test(UserEditor::class, ['userId' => $person->id])
        ->set('role', 'translator')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('confirmingRole', true)
        ->assertSeeHtml('Change role to Translator?')
        ->assertSeeHtml('Translates in Translation Center, every language. No other admin access.');

    expect($person->fresh()->role)->toBe(UserRole::User);

    $page->call('save')->assertSet('confirmingRole', false);

    expect($person->fresh()->role)->toBe(UserRole::Translator);
});

it('keeps the panel\'s lists of posts, comments, reports, tags and people to staff', function () {
    foreach ([Post::class, Comment::class, Report::class, Tag::class, User::class] as $model) {
        expect(Gate::forUser(User::factory()->admin()->create())->allows('viewAny', $model))->toBeTrue()
            ->and(Gate::forUser(User::factory()->moderator()->create())->allows('viewAny', $model))->toBeTrue()
            ->and(Gate::forUser(User::factory()->translator()->create())->allows('viewAny', $model))->toBeFalse()
            ->and(Gate::forUser(User::factory()->create())->allows('viewAny', $model))->toBeFalse();
    }
});
