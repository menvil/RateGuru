<?php

use App\Actions\Analytics\RecordUserActivityAction;
use App\Enums\UserActivity;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\AdminUiKit;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Filament\Resources\Games\GameResource;
use App\Filament\Resources\Personas\PersonaResource;
use App\Filament\Resources\RatingGroups\RatingGroupResource;
use App\Filament\Resources\StudioPlans\StudioPlanResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\PendingPostsWidget;
use App\Filament\Widgets\ReportedCommentsWidget;
use App\Filament\Widgets\ReportedPostsWidget;
use App\Filament\Widgets\SuspiciousUsersWidget;
use App\Livewire\Admin\UserEditor;
use App\Models\Comment;
use App\Models\Game;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\Report;
use App\Models\StudioPlan;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Support\Engagement\EngagementOnSite;
use Carbon\CarbonImmutable;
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

    expect(adminShellNavigation($html))->toBe(['Localization' => ['Translation Center' => TranslationCenterPage::getUrl()]])
        ->and($html)->not->toContain('rg-admin-global-search')
        ->and($html)->toContain('<span class="rg-admin-account__role">Translator</span>');
});

it('refuses a translator every record page of the panel, as its lists', function () {
    $this->actingAs(User::factory()->translator()->create());
    $game = Game::factory()->create();
    $records = [
        GameResource::getUrl('edit', ['record' => $game]),
        GameResource::getUrl('content', ['record' => $game]),
        GameResource::getUrl('flow', ['record' => $game]),
        GameResource::getUrl('analytics', ['record' => $game]),
        GameResource::getUrl('versions', ['record' => $game]),
        RatingGroupResource::getUrl('edit', ['record' => RatingGroup::factory()->create()]),
        StudioPlanResource::getUrl('edit', ['record' => StudioPlan::factory()->create()]),
        PersonaResource::getUrl('edit', ['record' => User::factory()->persona()->create()]),
        UserResource::getUrl('edit', ['record' => User::factory()->create()]),
    ];

    foreach ($records as $url) {
        expect($this->get($url)->status())->toBe(403, $url);
    }
});

it('lets a translator ask the AI and generate in the background, as an administrator does', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    useScriptedTranslationProvider(ScriptedTranslationProvider::translating());
    $this->actingAs(User::factory()->translator()->create());

    $page = Livewire::withQueryParams(['locale' => $target])->test(TranslationCenterPage::class);

    $page->call('suggest', "categories:{$category->id}:name", $target)
        ->assertReturned(fn (array $answer): bool => $answer['generated'] === true && $answer['text'] !== '');
    $page->call('startGeneration', $target)
        ->assertReturned(fn (array $answer): bool => $answer['started'] === true);
});

it('counts a translator, an account of the project\'s own, among no members: no level, no activity days', function () {
    $translator = User::factory()->translator()->create();

    expect(app(EngagementOnSite::class)->isForMember($translator))->toBeFalse();

    app(RecordUserActivityAction::class)->handle($translator, UserActivity::Voted, null, null, CarbonImmutable::now());

    expect(UserActivityDay::query()->where('user_id', $translator->id)->exists())->toBeFalse();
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
            ->and(Gate::forUser(User::factory()->create())->allows('viewAny', $model))->toBeFalse()
            // Role and standing, as every other question of these policies.
            ->and(Gate::forUser(User::factory()->moderator()->create(['status' => UserStatus::Limited]))->allows('viewAny', $model))->toBeFalse();
    }
});

it('draws the moderation counts only for whoever may moderate, a role changed on an open dashboard included', function () {
    $widgets = [PendingPostsWidget::class, ReportedPostsWidget::class, ReportedCommentsWidget::class, SuspiciousUsersWidget::class];
    $moderator = User::factory()->moderator()->create();

    $this->actingAs($moderator);

    expect(collect($widgets)->every(fn (string $widget): bool => $widget::canView()))->toBeTrue();

    $moderator->update(['role' => UserRole::Translator]);
    $this->actingAs($moderator->fresh());

    expect(collect($widgets)->contains(fn (string $widget): bool => $widget::canView()))->toBeFalse();
});
