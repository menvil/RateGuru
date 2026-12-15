<?php

namespace App\Support\Translations;

use DateTimeImmutable;

/**
 * A machine translation of one line of the site's own text into one
 * language, form by form, offered to whoever translates and stored nowhere.
 *
 * It goes anywhere only as their suggestion, sent like any other
 * (SuggestSiteTextChangeAction), after they have read it; until then it is a
 * value handed to the browser and nothing more.
 */
final readonly class SiteTextAiDraft
{
    /** @param  list<string>  $forms */
    public function __construct(
        public string $key,
        public string $locale,
        public array $forms,
        public string $provider,
        public string $model,
        public DateTimeImmutable $generatedAt,
    ) {}
}
