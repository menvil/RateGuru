<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Exceptions\Translations\CannotSuggestTranslationException;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\TranslationEngine\Data\TranslationProviderCall;
use App\Support\TranslationEngine\Enums\TranslationErrorCode;
use App\Support\TranslationEngine\Exceptions\InvalidTranslationRequestException;
use App\Support\TranslationEngine\Exceptions\TranslationConfigurationException;
use App\Support\TranslationEngine\TranslationService;
use App\Support\Translations\SiteTextAiDraft;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextTranslationRequestFactory;
use App\Support\Translations\Telemetry\TranslationAiCallRecorder;
use App\Support\Translations\Telemetry\TranslationAiConsumer;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\Gate;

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
 * and asking again is the translator's choice.
 *
 * Whatever the provider answered, its call is recorded as Translation AI
 * telemetry (interactive_ai) before the draft or the refusal goes back.
 */
final class DraftSiteTextTranslationAction
{
    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextTranslationRequestFactory $requests,
        private readonly TranslationService $translations,
        private readonly LocaleManager $locales,
        private readonly TranslationAiCallRecorder $telemetry,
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

        try {
            $request = $this->requests->make($text, $locale);
            $result = $this->translations->translate($request);
        } catch (TranslationConfigurationException $exception) {
            throw self::failed($exception->errorCode);
        } catch (InvalidTranslationRequestException) {
            // The line cannot be described within the engine's contract or limits.
            throw self::failed(TranslationErrorCode::RequestTooLarge);
        }

        $this->telemetry->record($request, $result, TranslationAiConsumer::InteractiveAi, $locale);

        $forms = [];

        foreach ($request->itemIds() as $id) {
            $item = $result->item($id);

            if ($item === null || ! $item->isSuccessful() || $item->text === null) {
                throw self::failed($item->errorCode ?? TranslationErrorCode::InvalidProviderResponse);
            }

            $forms[] = $item->text;
        }

        $call = $this->callFor($result->calls, $request->itemIds()[0]);

        return new SiteTextAiDraft($text->key, $locale, $forms, $call->provider ?? '', $call->model ?? '', now()->toImmutable());
    }

    /** The failure said as Translation Center says it for project content. */
    private static function failed(TranslationErrorCode $code): CannotSuggestSiteTextChangeException
    {
        return CannotSuggestSiteTextChangeException::becauseTheAiFailed(CannotSuggestTranslationException::becauseTheEngineFailed($code)->getMessage());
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
