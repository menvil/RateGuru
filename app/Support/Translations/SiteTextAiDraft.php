<?php

namespace App\Support\Translations;

/**
 * A machine translation of one line of the site's own text into one
 * language, form by form and each form named, offered to whoever translates
 * and stored nowhere.
 *
 * It goes anywhere only as their suggestion, sent like any other
 * (SuggestSiteTextChangeAction), after they have read it; until then it is a
 * value handed to the browser and nothing more.
 */
final readonly class SiteTextAiDraft
{
    /**
     * @param  list<string>  $forms
     * @param  list<string>  $names  the numbers each form is for, as Site texts names them
     */
    public function __construct(
        public string $locale,
        public array $forms,
        public array $names,
        public string $provider,
        public string $model,
    ) {}
}
