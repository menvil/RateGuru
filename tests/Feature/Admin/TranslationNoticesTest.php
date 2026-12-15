<?php

use App\Actions\Translations\AnswerSiteTextQuestionAction;
use App\Actions\Translations\AskAboutSiteTextAction;
use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\SettleSiteTextSuggestionsAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Enums\UserRole;
use App\Livewire\Admin\TranslationNotices;
use App\Livewire\Notifications\NotificationBell;
use App\Models\ProjectSettings;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Translation notices: a translator is told, in the admin panel, what became
 * of their suggestions and questions — accepted, not accepted, answered, on
 * the site — and never in the site's own bell.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

function suggestionBy(User $translator, string $text = 'Актуални'): SiteTextSuggestion
{
    return app(SuggestSiteTextChangeAction::class)->handle($translator, 'ui.nav.hot', 'bg', 'translation', $text, null, siteText('ui.nav.hot', 'bg')->fingerprint());
}

function noticesOf(User $user): array
{
    return $user->notifications()->where('type', SiteTextReviewNotice::class)->get()->map(fn ($notice): string => $notice->data['event'])->all();
}

it('tells a translator their suggestion was accepted, not accepted, answered, and on the site', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();
    $accepted = suggestionBy($translator);
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $accepted->id);
    $rejected = app(SuggestSiteTextChangeAction::class)->handle($translator, 'ui.nav.top', 'bg', 'translation', 'Върхът', null, siteText('ui.nav.top', 'bg')->fingerprint());
    app(DecideSiteTextSuggestionAction::class)->reject($admin, $rejected->id, 'One word.');
    $question = app(AskAboutSiteTextAction::class)->handle($translator, 'ui.nav.new', 'bg', 'Newest or new?', siteText('ui.nav.new', 'bg')->fingerprint());
    app(AnswerSiteTextQuestionAction::class)->handle($admin, $question->id, 'Newest.');
    // As if a release had brought it.
    SiteTextSuggestion::query()->whereKey($accepted->id)->update(['accepted' => trans('ui.nav.hot', [], 'bg'), 'current' => 'Горещи']);
    app(SettleSiteTextSuggestionsAction::class)->handle();

    expect(noticesOf($translator))->toEqualCanonicalizing(['accepted', 'rejected', 'answered', 'live'])
        ->and($translator->notifications()->where('data->event', 'rejected')->sole()->data['reason'])->toBe('One word.')
        ->and(noticesOf($admin))->toBe([]);
});

it('tells nobody of a decision rolled back, of their own decision, or once they no longer translate', function () {
    $translator = User::factory()->translator()->create();
    $admin = User::factory()->admin()->create();

    $suggestion = suggestionBy($translator);

    try {
        DB::transaction(function () use ($suggestion, $admin): void {
            app(DecideSiteTextSuggestionAction::class)->accept($admin, $suggestion->id);

            throw new RuntimeException('Something after it failed.');
        });
    } catch (RuntimeException) {
    }

    $own = app(SuggestSiteTextChangeAction::class)->handle($admin, 'ui.nav.new', 'bg', 'translation', 'Нови', null, siteText('ui.nav.new', 'bg')->fingerprint());
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $own->id);

    $former = User::factory()->translator()->create();
    $suggestion = app(SuggestSiteTextChangeAction::class)->handle($former, 'ui.nav.top', 'bg', 'translation', 'Върхът', null, siteText('ui.nav.top', 'bg')->fingerprint());
    $former->update(['role' => UserRole::User]);
    app(DecideSiteTextSuggestionAction::class)->reject($admin, $suggestion->id, 'No.');

    expect(noticesOf($translator))->toBe([])
        ->and(noticesOf($admin))->toBe([])
        ->and(noticesOf($former))->toBe([]);
});

it('shows a translator\'s notices in the panel\'s bell, read once the list is opened, and never in the site\'s', function () {
    $translator = User::factory()->translator()->create();
    app(DecideSiteTextSuggestionAction::class)->reject(User::factory()->admin()->create(), suggestionBy($translator)->id, 'One word.');
    $this->actingAs($translator);

    $bell = Livewire::test(TranslationNotices::class);

    expect($bell->html())->toContain('Translation notices, 1 not read');

    $bell->call('openNotices');

    expect($bell->html())->toContain('Your suggestion for ui.nav.hot (Bulgarian) was not accepted.')->toContain('One word.')->toContain('Open the line')
        ->and($translator->unreadNotifications()->count())->toBe(0)
        ->and(Livewire::test(NotificationBell::class)->get('notifications'))->toHaveCount(0);
});

it('draws no bell for anyone who does not translate', function () {
    $this->actingAs(User::factory()->moderator()->create());

    expect(Livewire::test(TranslationNotices::class)->html())->not->toContain('Translation notices');
});
