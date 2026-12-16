<?php

namespace App\Enums;

/** What a suggestion changes: a line's translation into one language, or its English, which every language translates. */
enum SiteTextSuggestionKind: string
{
    case Translation = 'translation';
    case English = 'english';
}
