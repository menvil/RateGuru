<?php

namespace App\Support\View;

/**
 * How the site's button looks, by its variant and size: the classes
 * x-ui.button draws itself with, and what a list of many buttons draws its
 * own <button> with — a component for each costs a page of posts more than
 * all their words do (docs/architecture/performance.md, "Buttons in a list").
 * Tailwind reads the classes here (resources/css/app.css, @source).
 *
 * The answers to a rating question (x-voting.rating-options), a hundred and
 * more on a page of the feed, carry the secondary look at the answer sizes as
 * one class each instead (rg-answer, rg-answer-compact:
 * resources/css/site/rating-answers.css), which applies these same classes;
 * RatingAnswerLookTest keeps the two alike.
 */
final class ButtonLook
{
    private const string BASE = 'inline-flex cursor-pointer items-center justify-center gap-2 rounded-rgControl border font-semibold transition-colors '
        .'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg '
        .'disabled:cursor-not-allowed disabled:opacity-45';

    /** @var array<string, string> */
    private const array VARIANTS = [
        'primary' => 'border-transparent bg-rg-accent text-rg-onAccent hover:bg-rg-accentHover',
        'secondary' => 'border-rg-border2 bg-rg-card text-rg-text2 hover:bg-rg-card2 hover:text-rg-text',
        'ghost' => 'border-transparent bg-transparent text-rg-text2 hover:bg-rg-card2 hover:text-rg-text',
        'danger' => 'border-[rgba(239,68,68,0.45)] bg-[rgba(239,68,68,0.12)] text-[#fca5a5] hover:bg-[rgba(239,68,68,0.18)]',
    ];

    /** @var array<string, string> */
    private const array SIZES = [
        'sm' => 'h-8 px-3 text-xs',
        'md' => 'h-[38px] px-4 text-[13px]',
        'lg' => 'h-10 px-5 text-sm',
        // An answer to a rating question, sharing its row equally with the others: a few answers, or many in one
        // row, closer together and smaller on a phone so a score's numbers still fit (x-voting.rating-options).
        'answer' => 'min-h-[40px] min-w-0 flex-1 px-3 text-sm',
        'answer-compact' => 'rg-tap rg-tap-row h-8 min-w-0 flex-1 px-0 text-xs sm:px-1 sm:text-sm',
    ];

    /** An unknown variant is drawn as the primary one, an unknown size as the medium one. */
    public static function classes(string $variant = 'primary', string $size = 'md', bool $fullWidth = false, bool $elevated = false): string
    {
        return self::BASE
            .($fullWidth ? ' w-full' : '')
            .($elevated ? ' shadow-rgUpload' : '')
            .' '.(self::VARIANTS[$variant] ?? self::VARIANTS['primary'])
            .' '.(self::SIZES[$size] ?? self::SIZES['md']);
    }
}
