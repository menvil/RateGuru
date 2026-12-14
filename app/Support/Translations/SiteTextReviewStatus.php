<?php

namespace App\Support\Translations;

use App\Models\SiteTextReview;

/**
 * What a language's check of a site text says about it now: checked, and
 * still the English and the text it was checked on; checked, but a release
 * has changed the English, the language's text or both since; never checked;
 * or missing, a line the language has not got, which there is nothing in to
 * check. Pure: given the line and its check, never reads either.
 */
final readonly class SiteTextReviewStatus
{
    public const string REVIEWED = 'reviewed';

    public const string CHANGED = 'changed';

    public const string UNREVIEWED = 'unreviewed';

    public const string MISSING = 'missing';

    private function __construct(
        public string $state,
        public ?SiteTextReview $review,
        public bool $englishChanged,
        public bool $translationChanged,
    ) {}

    /** A check just made: the line reads as it was checked. */
    public static function reviewed(SiteTextReview $review): self
    {
        return new self(self::REVIEWED, $review, false, false);
    }

    public static function of(SiteText $text, ?SiteTextReview $review): self
    {
        if ($text->isMissing()) {
            return new self(self::MISSING, $review, false, false);
        }

        if ($review === null) {
            return new self(self::UNREVIEWED, null, false, false);
        }

        $englishChanged = $review->english !== $text->english;
        $translationChanged = $review->translation !== $text->translation;

        return new self($englishChanged || $translationChanged ? self::CHANGED : self::REVIEWED, $review, $englishChanged, $translationChanged);
    }
}
