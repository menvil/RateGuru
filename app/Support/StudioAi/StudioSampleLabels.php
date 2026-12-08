<?php

namespace App\Support\StudioAi;

/**
 * The labels a writing sample in the sample library carries, on four axes —
 * what it does (intent), what it is about (about), its shape (form) and its
 * tone — in one place, so the model that reads files, the library's filters
 * and statistics, and the generation that imitates the samples read the very
 * same lists (docs/architecture/studio-sample-library.md).
 *
 * A sample carries every value that fits, from these lists only; a value the
 * model gives that is not on its list is dropped. Changing a list changes
 * what new files are read with — samples already kept keep their labels.
 */
final class StudioSampleLabels
{
    public const INTENTS = [
        'compliment', 'horny', 'rating', 'question', 'joke', 'observation', 'disagreement', 'sound', 'emoji_only',
        'to_poster', 'confession', 'proposal', 'exaggeration', 'comparison', 'self_irony', 'title_riff', 'reply_to_other',
    ];

    public const ABOUTS = [
        'face', 'eyes', 'lips', 'smile', 'hair', 'breasts', 'butt', 'legs', 'figure', 'skin_tan', 'tattoo_piercing',
        'clothing_lingerie', 'pose', 'gaze', 'setting', 'title', 'other_commenter', 'nothing_specific',
    ];

    public const FORMS = [
        'one_word', 'exclamation', 'fragment', 'sentence', 'question', 'two_sentences', 'sound', 'emoji',
    ];

    public const TONES = [
        'tender', 'enthusiastic', 'crude', 'playful', 'dry', 'sarcastic', 'funny', 'naive',
    ];

    /**
     * Each axis by the name the model's answer gives it, and the sample's
     * column that keeps it.
     */
    public const AXES = [
        'intent' => 'intents',
        'about' => 'abouts',
        'form' => 'forms',
        'tone' => 'tones',
    ];

    /**
     * The values of one axis, by its name in the answer (`intent`) or its
     * column (`intents`).
     *
     * @return list<string>
     */
    public static function of(string $axis): array
    {
        return match ($axis) {
            'intent', 'intents' => self::INTENTS,
            'about', 'abouts' => self::ABOUTS,
            'form', 'forms' => self::FORMS,
            'tone', 'tones' => self::TONES,
            default => [],
        };
    }

    /**
     * Only the values of the axis that are on its list, each once, in the
     * order given.
     *
     * @return list<string>
     */
    public static function only(string $axis, mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $allowed = self::of($axis);

        return array_values(array_unique(array_filter(
            array_map(fn (mixed $value): string => is_string($value) ? strtolower(trim($value)) : '', $values),
            fn (string $value): bool => in_array($value, $allowed, true),
        )));
    }

    /** A label value in the admin's words: `self_irony` is “Self irony”. */
    public static function label(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }
}
