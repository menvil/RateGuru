<?php

use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\SuggestSiteTextChangeAction;
use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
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
        ->and(siteTextRefusal(fn () => suggestFor(User::factory()->translator()->create(), 'ui.voting.votes_count', 'uk', 'translation', [':count голос', ':count голоси'])))->toBe('forms')
        ->and(siteTextRefusal(fn () => suggestFor(User::factory()->translator()->create(), 'ui.voting.votes_count', 'uk', 'translation', [':count голос', '', ':count голосів'])))->toBe('forms')
        ->and(siteTextRefusal(fn () => suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Горещо|Популярни')))->toBe('forms');
});

it('holds a proposal to the line\'s placeholders, and to being a change at all', function (string $key, mixed $text, string $reason) {
    expect(siteTextRefusal(fn () => suggestFor(User::factory()->translator()->create(), $key, 'bg', 'translation', $text)))->toBe($reason);
})->with([
    'a placeholder lost' => ['auth.throttle', 'Твърде много опити.', 'placeholders'],
    'a placeholder added' => ['ui.nav.hot', 'Популярни :count', 'placeholders'],
    'empty' => ['ui.nav.hot', '   ', 'empty'],
    'not text' => ['ui.nav.hot', ['x' => ['y']], 'empty'],
    'too long' => ['ui.nav.hot', str_repeat('а', 2001), 'too_long'],
]);

it('refuses a proposal that is what the line says already', function () {
    expect(siteTextRefusal(fn () => suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', trans('ui.nav.hot', [], 'bg'))))->toBe('unchanged');
});

it('refuses a suggestion from anyone who does not translate, for a line or language there is not, or on a text changed since', function (string $role, string $key, string $locale, string $kind, ?string $fingerprint, string $reason) {
    $user = User::factory()->{$role}()->create();

    expect(siteTextRefusal(fn () => app(SuggestSiteTextChangeAction::class)->handle($user, $key, $locale, $kind, 'Актуални', null, $fingerprint ?? app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint())))->toBe($reason)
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

it('keeps one accepted change to a line: accepting another closes the earlier one, and Undo accept opens what it closed', function () {
    $admin = User::factory()->admin()->create();
    $decide = app(DecideSiteTextSuggestionAction::class);
    $first = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    $decide->accept($admin, $first->id);
    $second = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Горещи');
    $third = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Сега');

    $decide->accept($admin, $second->id);

    expect(SiteTextSuggestion::query()->where('status', SiteTextSuggestionStatus::Accepted)->pluck('id')->all())->toBe([$second->id])
        ->and($first->fresh()->only(['status', 'superseded_by']))->toBe(['status' => SiteTextSuggestionStatus::Superseded, 'superseded_by' => $second->id])
        ->and($third->fresh()->status)->toBe(SiteTextSuggestionStatus::Superseded);

    $decide->reopen($admin, $second->id);

    // What the second's acceptance closed waits again, with the second: none is accepted.
    expect(SiteTextSuggestion::query()->orderBy('id')->get()->map(fn (SiteTextSuggestion $suggestion) => $suggestion->status)->all())
        ->toBe([SiteTextSuggestionStatus::Open, SiteTextSuggestionStatus::Open, SiteTextSuggestionStatus::Open])
        ->and($first->fresh()->only(['reason', 'superseded_by', 'closed_at']))->toBe(['reason' => null, 'superseded_by' => null, 'closed_at' => null]);
});

it('makes a translation outdated once a release changes the English it translated, and the English once it changes', function () {
    $admin = User::factory()->admin()->create();
    $translation = SiteTextSuggestion::factory()->create(['english' => 'Hottest']);
    $english = SiteTextSuggestion::factory()->create(['locale' => 'en', 'kind' => SiteTextSuggestionKind::English, 'current' => 'Hottest', 'english' => null, 'proposed' => 'Trending']);

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept($admin, $translation->id)))->toBe('changed')
        ->and(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept($admin, $english->id)))->toBe('changed')
        ->and($translation->fresh()->status)->toBe(SiteTextSuggestionStatus::Outdated)
        ->and($english->fresh()->status)->toBe(SiteTextSuggestionStatus::Outdated);
});

it('gives a line\'s forms back the conditions it chooses them by, so the English as it is is no change', function () {
    $translator = User::factory()->translator()->create();

    expect(siteTextRefusal(fn () => suggestFor($translator, 'ui.waiting_votes.bar_waiting', 'bg', 'english', [':count vote waiting', ':count votes waiting'])))->toBe('unchanged')
        ->and(suggestFor($translator, 'ui.waiting_votes.bar_waiting', 'bg', 'english', [':count vote waits', ' :count votes wait '])->proposed)
        ->toBe('{1} :count vote waits|[2,*] :count votes wait');
});

it('takes a translation in as many forms as the line has now, or one, as well as every form the language has', function () {
    $translator = User::factory()->translator()->create();

    // Bulgarian says it in one form now; two, one for each kind of number, will do as well.
    expect(suggestFor($translator, 'ui.waiting_votes.bar_waiting', 'bg', 'translation', ['Чакащи: :count'])->proposed)->toBe('Чакащи: :count')
        ->and(suggestFor($translator, 'ui.waiting_votes.bar_waiting', 'bg', 'translation', [':count чакащ глас', ':count чакащи гласа'])->proposed)->toBe(':count чакащ глас|:count чакащи гласа')
        ->and(siteTextRefusal(fn () => suggestFor($translator, 'ui.waiting_votes.bar_waiting', 'bg', 'translation', ['a :count', 'b :count', 'c :count'])))->toBe('forms');
});

it('refuses a reason for rejecting that is too long, rather than cutting it short', function () {
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->reject(User::factory()->admin()->create(), $suggestion->id, str_repeat('a', DecideSiteTextSuggestionAction::REASON_LIMIT + 1))))->toBe('reason_too_long')
        ->and($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('keeps the English a translation was suggested on, for telling it outdated later', function () {
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');

    expect($suggestion->english)->toBe(trans('ui.nav.hot', [], 'en'))
        ->and(suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'english', 'Trending')->english)->toBeNull();
});

it('holds an administrator\'s edit to what the line has to be', function () {
    $suggestion = suggestFor(User::factory()->translator()->create(), 'auth.throttle', 'bg', 'translation', 'Твърде много опити. Опитайте след :seconds секунди.');

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept(User::factory()->admin()->create(), $suggestion->id, 'Твърде много опити.')))->toBe('placeholders')
        ->and($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('makes a suggestion outdated, not accepted, once a release has changed the line it was made on', function () {
    $suggestion = SiteTextSuggestion::factory()->create(['current' => 'An older text']);

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept(User::factory()->admin()->create(), $suggestion->id)))->toBe('changed')
        ->and($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Outdated)
        ->and($suggestion->fresh()->closed_at)->not->toBeNull();
});

it('rejects a suggestion only with a reason the translator reads', function () {
    $admin = User::factory()->admin()->create();
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');

    expect(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->reject($admin, $suggestion->id, '  ')))->toBe('no_reason');

    $rejected = app(DecideSiteTextSuggestionAction::class)->reject($admin, $suggestion->id, 'Our menu says it in one word.');

    expect($rejected->status)->toBe(SiteTextSuggestionStatus::Rejected)
        ->and($rejected->only(['reason', 'decided_by']))->toBe(['reason' => 'Our menu says it in one word.', 'decided_by' => $admin->id])
        ->and(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->accept($admin, $suggestion->id)))->toBe('decided');
});

it('takes an acceptance back, the suggestion waiting again', function () {
    $admin = User::factory()->admin()->create();
    $suggestion = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $suggestion->id);

    $reopened = app(DecideSiteTextSuggestionAction::class)->reopen($admin, $suggestion->id);

    expect($reopened->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and($reopened->only(['accepted', 'decided_by', 'decided_at']))->toBe(['accepted' => null, 'decided_by' => null, 'decided_at' => null])
        ->and(siteTextRefusal(fn () => app(DecideSiteTextSuggestionAction::class)->reopen($admin, $suggestion->id)))->toBe('decided');
});

it('leaves deciding to administrators, and withdrawing to the suggestion\'s author', function () {
    $author = User::factory()->translator()->create();
    $suggestion = suggestFor($author, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    $decide = app(DecideSiteTextSuggestionAction::class);

    expect(siteTextRefusal(fn () => $decide->accept($author, $suggestion->id)))->toBe('not_allowed')
        ->and(siteTextRefusal(fn () => $decide->reject(User::factory()->moderator()->create(), $suggestion->id, 'No')))->toBe('not_allowed')
        ->and(siteTextRefusal(fn () => $decide->withdraw(User::factory()->translator()->create(), $suggestion->id)))->toBe('not_allowed')
        ->and(siteTextRefusal(fn () => $decide->accept(User::factory()->admin()->create(), 'nope')))->toBe('unknown_suggestion');

    expect($decide->withdraw($author, $suggestion->id)->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});

it('closes the line\'s others in one write, and gives back undecided those an undone acceptance reopens', function () {
    $admin = User::factory()->admin()->create();
    $decide = app(DecideSiteTextSuggestionAction::class);
    $first = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    $decide->accept($admin, $first->id, 'Актуални сега');
    $second = suggestFor(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', 'translation', 'Горещи');

    $decide->accept($admin, $second->id);
    $decide->reopen($admin, $second->id);

    // The first waits again, undecided: no trace of the edited acceptance it once had.
    expect($first->fresh()->only(['accepted', 'decided_by', 'decided_at']))->toBe(['accepted' => null, 'decided_by' => null, 'decided_at' => null])
        ->and($first->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('keeps one suggestion of an author waiting on a line when an undone acceptance brings an older one back', function () {
    $admin = User::factory()->admin()->create();
    $author = User::factory()->translator()->create();
    $older = suggestFor($author, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    app(DecideSiteTextSuggestionAction::class)->accept($admin, $older->id);
    $newer = suggestFor($author, 'ui.nav.hot', 'bg', 'translation', 'Горещи');

    app(DecideSiteTextSuggestionAction::class)->reopen($admin, $older->id);

    expect($newer->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and($older->fresh()->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});
