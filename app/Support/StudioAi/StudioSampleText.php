<?php

namespace App\Support\StudioAi;

/**
 * What the sample library works out from a sample's text by itself: the hash
 * that tells the same writing kept twice, how many words it has and whether
 * it has an emoji. The text itself is kept exactly as written.
 */
final class StudioSampleText
{
    /** The longest text a sample keeps, in characters; a longer one is not a sample of how people write here. */
    public const MAX_LENGTH = 5000;

    /**
     * sha256 of the text lowercased with its whitespace collapsed, so the
     * same writing with other spacing or casing is the same sample.
     */
    public static function hash(string $text): string
    {
        return hash('sha256', self::normalised($text));
    }

    public static function normalised(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /** Words separated by whitespace — an emoji alone counts as one — at most what the column holds. */
    public static function wordCount(string $text): int
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return min(65535, $words === false ? 0 : count($words));
    }

    /** Whether the text has an emoji: a pictograph, a symbol of the emoji blocks, or a flag. */
    public static function hasEmoji(string $text): bool
    {
        return preg_match('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{1F1E6}-\x{1F1FF}\x{3030}\x{303D}\x{3297}\x{3299}]/u', $text) === 1;
    }
}
