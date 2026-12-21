<?php

namespace App\Enums;

/**
 * What a suggestion is about: a change to a line's translation into one
 * language, or to its English, which every language translates — or a
 * question about the line, which changes nothing and is answered.
 */
enum SiteTextSuggestionKind: string
{
    case Translation = 'translation';
    case English = 'english';
    case Question = 'question';
}
