<?php

use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextMailPreview;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * An email that carries a line of the site's own text, drawn in one language
 * with that line marked (SiteTextMailPreview): built by the code that sends
 * it, for a sample reader, and never sent.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

afterEach(fn () => removeCatalogScratchDirectory($this));

function mailLine(string $key, string $locale): SiteText
{
    return app(SiteTextCatalog::class)->find($key, $locale);
}

it('draws the email a line belongs to in the language, the line marked where it stands', function () {
    $preview = app(SiteTextMailPreview::class)->render(mailLine('mail.verify.action', 'bg'), 'bg');
    $action = trans('mail.verify.action', [], 'bg');

    expect($preview['marked'])->toBeTrue()
        ->and($preview['subject'])->toBe(trans('mail.verify.subject', [], 'bg'))
        ->and($preview['html'])->toContain('<mark class="rg-mail-preview-mark">'.e($action).'</mark>')
        ->and($preview['html'])->toContain('.rg-mail-preview-mark{')
        ->and($preview['html'])->toContain(e(trans('mail.verify.line', [], 'bg')));
});

it('marks a subject line in the subject, and gives the line back as it was', function () {
    $preview = app(SiteTextMailPreview::class)->render(mailLine('mail.reset.subject', 'uk'), 'uk');

    expect($preview['marked'])->toBeTrue()
        ->and($preview['subject'])->toBe(trans('mail.reset.subject', [], 'uk'))
        ->and($preview['subject'])->not->toContain("\u{E000}")
        // Nothing else reads the marked line afterwards, nor the language the email was drawn in.
        ->and(trans('mail.reset.subject', [], 'uk'))->not->toContain("\u{E000}")
        ->and(app()->getLocale())->toBe('en');
});

it('draws each line of mail text in the email that reads it', function () {
    $missing = [];

    foreach (app(SiteTextCatalog::class)->texts('uk') as $text) {
        if (str_starts_with($text->key, 'mail.') && ! app(SiteTextMailPreview::class)->render($text, 'uk')['marked']) {
            $missing[] = $text->key;
        }
    }

    // An error notice's greeting, and a line nothing reads any more.
    expect($missing)->toBe(['mail.error_greeting', 'mail.contact.body']);
});

it('sends nothing and writes nothing while drawing an email', function () {
    Mail::fake();
    Notification::fake();

    app(SiteTextMailPreview::class)->render(mailLine('mail.email_changed.line', 'bg'), 'bg');
    app(SiteTextMailPreview::class)->render(mailLine('mail.contact.heading', 'bg'), 'bg');

    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    expect(User::query()->count())->toBe(0);
});

it('draws a line a language lacks as its readers get it, in English, marking nothing', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['mail' => require lang_path('en/mail.php')],
        'bg' => ['mail' => array_diff_key(require lang_path('bg/mail.php'), ['verify' => true])],
    ]));

    $text = app(SiteTextCatalog::class)->find('mail.verify.action', 'bg');

    expect($text->isMissing())->toBeTrue()
        ->and(app(SiteTextMailPreview::class)->render($text, 'bg')['marked'])->toBeFalse();
});

it('draws no email for a line that is not mail text', function () {
    expect(app(SiteTextMailPreview::class)->render(mailLine('ui.nav.hot', 'bg') ?? new SiteText('ui.nav.hot', 'ui', 'Hot', 'Популярни'), 'bg'))->toBeNull()
        ->and(app(SiteTextMailPreview::class)->supports('ui.nav.hot'))->toBeFalse();
});
