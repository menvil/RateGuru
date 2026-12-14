<?php

use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextCatalog;

/**
 * Suggested changes to the site's own text: proposed by whoever translates,
 * held to what the line has to be (SiteTextProposal), and decided by an
 * administrator — accepted as proposed or edited, rejected with a reason,
 * taken back — or withdrawn by their author. Nothing here changes the site.
 */
function suggestFor(User $author, string $key, string $locale, string $kind, mixed $text, ?string $why = null, ?string $fingerprint = null): SiteTextSuggestion
{
    return app(SuggestSiteTextChangeAction::class)->handle(
        $author, $key, $locale, $kind, $text, $why,
        $fingerprint ?? app(SiteTextCatalog::class)->find($key, $locale)->fingerprint(),
    );
}

function refusalOf(Closure $attempt): string
{
    try {
        $attempt();
    } catch (CannotSuggestSiteTextChangeException $exception) {
        return $exception->reason;
    }

    return 'recorded';
}

it('records a translator\'s suggestion, with the line as it read and why, waiting for an administrator', function () {
    $translator = User::factory()->translator()->create();

    $suggestion = suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', '  Актуални ', 'Hot means now here.');

    expect($suggestion->only(['locale', 'key', 'current', 'proposed', 'why', 'author_id']))
        ->toBe(['locale' => 'bg', 'key' => 'ui.nav.hot', 'current' => trans('ui.nav.hot', [], 'bg'), 'proposed' => 'Актуални', 'why' => 'Hot means now here.', 'author_id' => $translator->id])
        ->and($suggestion->kind)->toBe(SiteTextSuggestionKind::Translation)
        ->and($suggestion->status)->toBe(SiteTextSuggestionStatus::Open)
        // Nothing the site reads changes.
        ->and(trans('ui.nav.hot', [], 'bg'))->not->toBe('Актуални');
});

it('records a suggestion for the English as the English, whichever language the page shows', function () {
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'english', 'Trending');

    expect($suggestion->only(['locale', 'current', 'proposed']))->toBe(['locale' => 'en', 'current' => trans('ui.nav.hot', [], 'en'), 'proposed' => 'Trending']);
});

it('takes a line with a number form by form, as many as the language needs', function () {
    $uk = suggestFor(User::factory()->translator()->create(), 'ui.voting.votes_count', 'uk', 'translation', [':count голос', ':count голоси', ':count голосів!']);

    expect($uk->proposed)->toBe(':count голос|:count голоси|:count голосів!')
        ->and(refusalOf(fn () => suggestFor(User::factory()->translator()->create(), 'ui.voting.votes_count', 'uk', 'translation', [':count голос', ':count голоси'])))->toBe('forms')
        ->and(refusalOf(fn () => suggestFor(User::factory()->translator()->create(), 'ui.voting.votes_count', 'uk', 'translation', [':count голос', '', ':count голосів'])))->toBe('forms')
        ->and(refusalOf(fn () => suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Горещо|Популярни')))->toBe('forms');
});

it('holds a proposal to the line\'s placeholders, and to being a change at all', function (string $key, mixed $text, string $reason) {
    expect(refusalOf(fn () => suggestFor(User::factory()->translator()->create(), $key, 'bg', 'translation', $text)))->toBe($reason);
})->with([
    'a placeholder lost' => ['auth.throttle', 'Твърде много опити.', 'placeholders'],
    'a placeholder added' => ['ui.nav.hot', 'Популярни :count', 'placeholders'],
    'empty' => ['ui.nav.hot', '   ', 'empty'],
    'not text' => ['ui.nav.hot', ['x' => ['y']], 'empty'],
    'too long' => ['ui.nav.hot', str_repeat('а', 2001), 'too_long'],
]);

it('refuses a proposal that is what the line says already', function () {
    expect(refusalOf(fn () => suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', trans('ui.nav.hot', [], 'bg'))))->toBe('unchanged');
});

it('refuses a suggestion from anyone who does not translate, for a line or language there is not, or on a text changed since', function (string $role, string $key, string $locale, string $kind, ?string $fingerprint, string $reason) {
    $user = User::factory()->{$role}()->create();

    expect(refusalOf(fn () => app(SuggestSiteTextChangeAction::class)->handle($user, $key, $locale, $kind, 'Актуални', null, $fingerprint ?? app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint())))->toBe($reason)
        ->and(SiteTextSuggestion::query()->count())->toBe(0);
})->with([
    'a moderator' => ['moderator', 'ui.nav.hot', 'bg', 'translation', null, 'not_allowed'],
    'an unknown line' => ['translator', 'ui.nav.cold', 'bg', 'translation', null, 'unknown_text'],
    'an unknown kind' => ['translator', 'ui.nav.hot', 'bg', 'question', null, 'unknown_text'],
    'English as the page' => ['translator', 'ui.nav.hot', 'en', 'translation', null, 'unknown_locale'],
    'a changed text' => ['translator', 'ui.nav.hot', 'bg', 'translation', 'stale', 'changed'],
]);

it('lets a new suggestion replace its author\'s earlier one still waiting, and nobody else\'s', function () {
    $translator = User::factory()->translator()->create();
    $first = suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    $other = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Горещи');
    $second = suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Сега популярни');

    expect($first->fresh()->status)->toBe(SiteTextSuggestionStatus::Withdrawn)
        ->and($other->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and($second->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('accepts a suggestion as proposed or as edited, closing the others for the same line', function () {
    $admin = User::factory()->admin()->create();
    $chosen = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    $other = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Горещи');
    $english = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'english', 'Trending');

    $accepted = app(DecideSiteTextSuggestionAction::class)->accept($admin, $chosen->id, 'Актуални сега');

    expect($accepted->only(['accepted', 'decided_by']))->toBe(['accepted' => 'Актуални сега', 'decided_by' => $admin->id])
        ->and($accepted->status)->toBe(SiteTextSuggestionStatus::Accepted)
        ->and($other->fresh()->status)->toBe(SiteTextSuggestionStatus::Superseded)
        // The English is another kind of change, decided on its own.
        ->and($english->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and(app(DecideSiteTextSuggestionAction::class)->accept($admin, $english->id)->accepted)->toBe('Trending');
});

it('holds an administrator\'s edit to what the line has to be', function () {
    $suggestion = suggestFor(User::factory()->translator()->create(), 'auth.throttle', 'bg', 'translation', 'Твърде много опити. Опитайте след :seconds секунди.');

    expect(refusalOf(fn () => app(DecideSiteTextSuggestionAction::class)->accept(User::factory()->admin()->create(), $suggestion->id, 'Твърде много опити.')))->toBe('placeholders')
        ->and($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('makes a suggestion outdated, not accepted, once a release has changed the line it was made on', function () {
    $suggestion = SiteTextSuggestion::factory()->create(['current' => 'An older text']);

    expect(refusalOf(fn () => app(DecideSiteTextSuggestionAction::class)->accept(User::factory()->admin()->create(), $suggestion->id)))->toBe('changed')
        ->and($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Outdated)
        ->and($suggestion->fresh()->closed_at)->not->toBeNull();
});

it('rejects a suggestion only with a reason the translator reads', function () {
    $admin = User::factory()->admin()->create();
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');

    expect(refusalOf(fn () => app(DecideSiteTextSuggestionAction::class)->reject($admin, $suggestion->id, '  ')))->toBe('no_reason');

    $rejected = app(DecideSiteTextSuggestionAction::class)->reject($admin, $suggestion->id, 'Our menu says it in one word.');

    expect($rejected->status)->toBe(SiteTextSuggestionStatus::Rejected)
        ->and($rejected->only(['reason', 'decided_by']))->toBe(['reason' => 'Our menu says it in one word.', 'decided_by' => $admin->id])
        ->and(refusalOf(fn () => app(DecideSiteTextSuggestionAction::class)->accept($admin, $suggestion->id)))->toBe('decided');
});

it('takes an acceptance back, the suggestion waiting again', function () {
    $admin = User::factory()->admin()->create();
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $suggestion->id);

    $reopened = app(DecideSiteTextSuggestionAction::class)->reopen($admin, $suggestion->id);

    expect($reopened->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and($reopened->only(['accepted', 'decided_by', 'decided_at']))->toBe(['accepted' => null, 'decided_by' => null, 'decided_at' => null])
        ->and(refusalOf(fn () => app(DecideSiteTextSuggestionAction::class)->reopen($admin, $suggestion->id)))->toBe('decided');
});

it('leaves deciding to administrators, and withdrawing to the suggestion\'s author', function () {
    $author = User::factory()->translator()->create();
    $suggestion = suggestFor($author, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    $decide = app(DecideSiteTextSuggestionAction::class);

    expect(refusalOf(fn () => $decide->accept($author, $suggestion->id)))->toBe('not_allowed')
        ->and(refusalOf(fn () => $decide->reject(User::factory()->moderator()->create(), $suggestion->id, 'No')))->toBe('not_allowed')
        ->and(refusalOf(fn () => $decide->withdraw(User::factory()->translator()->create(), $suggestion->id)))->toBe('not_allowed')
        ->and(refusalOf(fn () => $decide->accept(User::factory()->admin()->create(), 'nope')))->toBe('unknown_suggestion');

    expect($decide->withdraw($author, $suggestion->id)->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});
