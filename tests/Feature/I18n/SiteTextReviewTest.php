<?php

use App\Actions\Translations\MarkSiteTextReviewedAction;
use App\Exceptions\Translations\CannotReviewSiteTextException;
use App\Models\SiteTextReview;
use App\Models\User;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextReviewStatus;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Carbon;

/**
 * Looks right: one language's check of one line of the site's own text
 * (MarkSiteTextReviewedAction), and what that check says about the line once
 * a release has changed it, or not (SiteTextReviewStatus). Read from catalogs
 * each test writes.
 */
afterEach(fn () => removeCatalogScratchDirectory($this));

/** Catalogs with a line in English and Bulgarian, and one Bulgarian lacks, given to every reader. */
function reviewCatalogs(string $bulgarian = 'Популярни', string $english = 'Hot'): void
{
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => $english, 'new' => 'New']]],
        'bg' => ['ui' => ['nav' => ['hot' => $bulgarian]]],
    ]));
}

it('records who checked a line, on the English and the text the page showed', function () {
    reviewCatalogs();
    $translator = User::factory()->translator()->create();
    Carbon::setTestNow('2026-12-15 10:00:00');

    $review = app(MarkSiteTextReviewedAction::class)->handle($translator, 'ui.nav.hot', 'bg', siteText('ui.nav.hot', 'bg')->fingerprint());

    expect($review->only(['locale', 'key', 'english', 'translation', 'reviewed_by']))->toBe(['locale' => 'bg', 'key' => 'ui.nav.hot', 'english' => 'Hot', 'translation' => 'Популярни', 'reviewed_by' => $translator->id])
        ->and($review->reviewed_at->toDateTimeString())->toBe('2026-12-15 10:00:00')
        ->and($review->reviewer?->is($translator))->toBeTrue();
});

it('keeps one check of a line, the latest, whoever makes it', function () {
    reviewCatalogs();
    $first = User::factory()->translator()->create();
    $second = User::factory()->admin()->create();

    app(MarkSiteTextReviewedAction::class)->handle($first, 'ui.nav.hot', 'bg', siteText('ui.nav.hot', 'bg')->fingerprint());
    app(MarkSiteTextReviewedAction::class)->handle($second, 'ui.nav.hot', 'bg', siteText('ui.nav.hot', 'bg')->fingerprint());

    expect(SiteTextReview::query()->where('locale', 'bg')->where('key', 'ui.nav.hot')->pluck('reviewed_by')->all())->toBe([$second->id]);
});

it('refuses a check from anyone who does not translate', function (string $role) {
    reviewCatalogs();
    $user = User::factory()->{$role}()->create();

    expect(fn () => app(MarkSiteTextReviewedAction::class)->handle($user, 'ui.nav.hot', 'bg', siteText('ui.nav.hot', 'bg')->fingerprint()))
        ->toThrow(CannotReviewSiteTextException::class, 'You may not check translations.');

    expect(SiteTextReview::query()->count())->toBe(0);
})->with(['moderator', 'persona']);

it('refuses a check that names no line, no language translated into, or one the language lacks', function (mixed $key, mixed $locale, string $reason) {
    reviewCatalogs();

    try {
        app(MarkSiteTextReviewedAction::class)->handle(User::factory()->translator()->create(), $key, $locale, 'anything');
        $this->fail('The check was recorded.');
    } catch (CannotReviewSiteTextException $exception) {
        expect($exception->reason)->toBe($reason);
    }

    expect(SiteTextReview::query()->count())->toBe(0);
})->with([
    'an unknown key' => ['ui.nav.cold', 'bg', CannotReviewSiteTextException::REASON_UNKNOWN_TEXT],
    'not a key' => [['ui.nav.hot'], 'bg', CannotReviewSiteTextException::REASON_UNKNOWN_TEXT],
    'English, the reference' => ['ui.nav.hot', 'en', CannotReviewSiteTextException::REASON_UNKNOWN_LOCALE],
    'an unknown language' => ['ui.nav.hot', 'xx', CannotReviewSiteTextException::REASON_UNKNOWN_LOCALE],
    'no language' => ['ui.nav.hot', null, CannotReviewSiteTextException::REASON_UNKNOWN_LOCALE],
    'a line the language lacks' => ['ui.nav.new', 'bg', CannotReviewSiteTextException::REASON_MISSING],
]);

it('refuses a check of a text a release has changed since the page showed it', function (mixed $fingerprint) {
    reviewCatalogs();

    expect(fn () => app(MarkSiteTextReviewedAction::class)->handle(User::factory()->translator()->create(), 'ui.nav.hot', 'bg', $fingerprint))
        ->toThrow(CannotReviewSiteTextException::class, 'A release changed this text since the page was opened.');
})->with([
    'another text' => [fn () => (new SiteText('ui.nav.hot', 'ui', 'Hot', 'Горещо'))->fingerprint()],
    'none' => [null],
    'not a string' => [['x']],
]);

it('fingerprints a line in sixteen characters, which change with its key, its English or its text', function () {
    $fingerprint = (new SiteText('ui.nav.hot', 'ui', 'Hot', 'Популярни'))->fingerprint();

    expect($fingerprint)->toMatch('/^[0-9a-f]{16}$/')
        ->and((new SiteText('ui.nav.new', 'ui', 'Hot', 'Популярни'))->fingerprint())->not->toBe($fingerprint)
        ->and((new SiteText('ui.nav.hot', 'ui', 'Trending', 'Популярни'))->fingerprint())->not->toBe($fingerprint)
        ->and((new SiteText('ui.nav.hot', 'ui', 'Hot', 'Горещо'))->fingerprint())->not->toBe($fingerprint)
        ->and((new SiteText('ui.nav.hot', 'ui', 'Hot', null))->fingerprint())->not->toBe($fingerprint);
});

it('tells a line checked and unchanged, changed since in its English, its text or both, never checked, and missing', function () {
    $review = new SiteTextReview(['english' => 'Hot', 'translation' => 'Популярни']);
    $status = fn (string $english, ?string $translation, ?SiteTextReview $check) => SiteTextReviewStatus::of(new SiteText('ui.nav.hot', 'ui', $english, $translation), $check);

    expect($status('Hot', 'Популярни', $review))->toMatchArray(['state' => 'reviewed', 'englishChanged' => false, 'translationChanged' => false])
        ->and($status('Trending', 'Популярни', $review))->toMatchArray(['state' => 'changed', 'englishChanged' => true, 'translationChanged' => false])
        ->and($status('Hot', 'Горещо', $review))->toMatchArray(['state' => 'changed', 'englishChanged' => false, 'translationChanged' => true])
        ->and($status('Trending', 'Горещо', $review))->toMatchArray(['state' => 'changed', 'englishChanged' => true, 'translationChanged' => true])
        ->and($status('Hot', 'Популярни', null))->toMatchArray(['state' => 'unreviewed', 'review' => null])
        ->and($status('Hot', null, $review)->state)->toBe('missing');
});
