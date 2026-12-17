<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Exceptions\Translations\CannotSuggestTranslationException;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\Locale\PluralForms;
use App\Support\TranslationEngine\Data\TranslationProviderCall;
use App\Support\TranslationEngine\Enums\TranslationErrorCode;
use App\Support\TranslationEngine\Exceptions\InvalidTranslationRequestException;
use App\Support\TranslationEngine\Exceptions\TranslationConfigurationException;
use App\Support\TranslationEngine\TranslationService;
use App\Support\Translations\SiteTextAiDraft;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextProposal;
use App\Support\Translations\SiteTextTranslationRequestFactory;
use App\Support\Translations\Telemetry\TranslationAiCallRecorder;
use App\Support\Translations\Telemetry\TranslationAiConsumer;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Asks the translation engine for a draft of one line of the site's own text
 * in one language — Site texts' AI translate, for a line the language lacks,
 * and Suggest alternative, for one it has — and returns it, form by form. It
 * stores nothing: the draft goes anywhere only as a suggestion its reader
 * sends, held there to what the line has to be like any other.
 *
 * The caller names the line and the language and gives the fingerprint of the
 * text it shows. None of it is trusted: the line is found again in the
 * release's catalogs, everything sent for translation is theirs
 * (SiteTextTranslationRequestFactory), and a draft is made only while the line
 * reads as the page shows it. Every refusal happens before the engine is asked,
 * so it costs nothing. There is no retry — every request may be a paid one,
 * and asking again is the translator's choice, within PER_MINUTE a minute.
 *
 * The draft is held to what the line has to be (SiteTextProposal) before it
 * is shown: one that would not do, or that says what the line says already,
 * is said so, rather than failing only when it is sent.
 *
 * Whatever the provider answered, its call is recorded as Translation AI
 * telemetry (site_text_draft) before the draft or the refusal goes back.
 */
final class DraftSiteTextTranslationAction
{
    /** How many drafts one person may ask for in a minute: each may be a paid call. */
    public const int PER_MINUTE = 20;

    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextTranslationRequestFactory $requests,
        private readonly TranslationService $translations,
        private readonly LocaleManager $locales,
        private readonly TranslationAiCallRecorder $telemetry,
        private readonly SiteTextProposal $proposal,
        private readonly PluralForms $plurals,
    ) {}

    /** @throws CannotSuggestSiteTextChangeException */
    public function handle(User $actor, mixed $key, mixed $locale, mixed $fingerprint): SiteTextAiDraft
    {
        if (! Gate::forUser($actor)->allows('translate-content')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        if (! is_string($locale) || ! $this->locales->isSupported($locale) || $locale === TranslationCatalogInspector::REFERENCE_LOCALE) {
            throw CannotSuggestSiteTextChangeException::becauseLocaleIsNotATarget();
        }

        $text = $this->catalog->find($key, $locale);

        if ($text === null) {
            throw CannotSuggestSiteTextChangeException::becauseTheTextIsUnknown();
        }

        if (! is_string($fingerprint) || ! hash_equals($text->fingerprint(), $fingerprint)) {
            throw CannotSuggestSiteTextChangeException::becauseItChanged();
        }

        $limit = "site-text-draft:{$actor->id}";

        // Taken before the engine is asked, in one step: two drafts asked at once cannot both pass on the
        // same count. One over the limit counts too, and is refused.
        // The count read and written under a lock: a cache store whose increment is not atomic (the file
        // store) gives each of two drafts asked at once its own count too.
        try {
            $hits = Cache::lock("{$limit}:counting", 5)->block(5, fn (): int => RateLimiter::hit($limit, 60));
        } catch (LockTimeoutException) {
            $hits = self::PER_MINUTE + 1;
        }

        if ($hits > self::PER_MINUTE) {
            throw CannotSuggestSiteTextChangeException::becauseTheAiFailed('Too many drafts asked for in a minute. Wait a moment, then ask again.');
        }

        try {
            $request = $this->requests->make($text, $locale);
            $result = $this->translations->translate($request);
        } catch (TranslationConfigurationException $exception) {
            throw self::failed($exception->errorCode);
        } catch (InvalidTranslationRequestException) {
            throw CannotSuggestSiteTextChangeException::becauseTheAiFailed('This line cannot be sent to the AI as it is. Write the translation instead.');
        }

        $this->telemetry->record($request, $result, TranslationAiConsumer::SiteTextDraft, $locale);

        $forms = [];

        foreach ($request->itemIds() as $id) {
            $item = $result->item($id);

            if ($item === null || ! $item->isSuccessful() || $item->text === null) {
                throw self::failed($item->errorCode ?? TranslationErrorCode::InvalidProviderResponse);
            }

            $forms[] = $item->text;
        }

        // Held to what the line has to be as a suggestion would be — sent as the forms joined, in the
        // language's own order, so no condition of the line as it is now is put back on them.
        try {
            $this->proposal->normalize($text, SiteTextSuggestionKind::Translation, $locale, implode('|', $forms));
        } catch (CannotSuggestSiteTextChangeException $exception) {
            throw CannotSuggestSiteTextChangeException::becauseTheAiFailed($exception->reason === CannotSuggestSiteTextChangeException::REASON_UNCHANGED
                ? 'The AI suggested what the line says already.'
                : 'The AI’s draft does not fit the line: '.$exception->getMessage().' Ask again, or write it.');
        }

        $call = $this->callFor($result->calls, $request->itemIds()[0]);
        // Named from the draft itself: a form written for an exact number ("{2} …") is named for that number.
        $names = count($forms) > 1 ? $this->plurals->names($locale, implode('|', $forms)) : [];

        return new SiteTextAiDraft($locale, $forms, $names, $call->provider ?? '', $call->model ?? '');
    }

    /** The failure said as Translation Center says it for project content, about the site's texts where it differs. */
    private static function failed(TranslationErrorCode $code): CannotSuggestSiteTextChangeException
    {
        return CannotSuggestSiteTextChangeException::becauseTheAiFailed($code === TranslationErrorCode::ClassificationNotAllowed
            ? 'The configured translation provider may not receive the site’s texts.'
            : CannotSuggestTranslationException::messageFor($code));
    }

    /** @param  list<TranslationProviderCall>  $calls */
    private function callFor(array $calls, string $itemId): ?TranslationProviderCall
    {
        foreach ($calls as $call) {
            if (in_array($itemId, $call->itemIds, true)) {
                return $call;
            }
        }

        return null;
    }
}
