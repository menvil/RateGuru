<?php

namespace App\Support\StudioAi;

use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;

/**
 * How a Persona types a comment the model wrote as clean text: the code, not
 * the model, decides the surface, from the Persona's habits
 * (StudioDiscussionPersona) and what the comment does (its slot's intents).
 *
 * In this order:
 *
 * - a typo — a Persona with some leaves one in a fifth of its comments, one
 *   with many in nearly half: one natural slip that fits the text (an
 *   apostrophe left out, your for you're, a stretched word, a comma with no
 *   space after it, a lowercase i), never a double space;
 * - the full stop at the end left off, most of the time, as people type;
 * - its casing: all in lower case, or in capitals while the comment is short;
 * - emoji — none from a Persona that uses none, about a third of its
 *   comments from one that uses them now and then, about two thirds from
 *   one that uses them often: one of its favourites, else one that fits what
 *   the comment does, never 😂 on a compliment and none on a disagreement.
 */
final class StudioTypingHabits
{
    /** The share of its comments a Persona puts emoji in. */
    public const EMOJI_SHARE = [
        'none' => 0.0,
        'occasional' => 0.3,
        'frequent' => 0.65,
    ];

    /** The share of its comments a Persona leaves a typo in. */
    public const TYPO_SHARE = [
        'none' => 0.0,
        'some' => 0.2,
        'many' => 0.45,
    ];

    /** How often a full stop at the end is left off. */
    public const FULL_STOP_DROPPED = 0.85;

    /** The most words a comment in capitals has: a longer one is typed as it was written. */
    public const CAPS_WORDS = 5;

    /** The emoji that fit what a comment does, by its intent, the first intent that has some deciding. */
    public const POOLS = [
        'horny' => ['🥵', '🤤', '💦', '😏', '🫦', '😋', '🔥'],
        'proposal' => ['😍', '💍', '🥺', '😘', '❤️'],
        'compliment' => ['😍', '🔥', '❤️', '🥰', '😘', '👌', '🙌', '💯'],
        'confession' => ['😍', '❤️', '🥰', '😳'],
        'exaggeration' => ['🔥', '😵', '🤯', '😍'],
        'joke' => ['😂', '🤣', '😅', '😆', '💀'],
        'title_riff' => ['😂', '🤣', '😏', '😅'],
        'self_irony' => ['😅', '🙈', '😂'],
        'question' => ['🤔', '👀', '😏'],
        'rating' => ['🔥', '💯', '👌'],
        'observation' => ['👀', '😮', '👌'],
        'comparison' => ['🔥', '😍', '👀'],
        'sound' => ['😩', '🥵', '😍'],
        'to_poster' => ['🙏', '👏', '🔥', '❤️'],
        'reply_to_other' => ['😂', '👆', '💯', '😅'],
    ];

    /** The emoji for a comment whose intents name no pool. */
    public const DEFAULT_POOL = ['😍', '🔥', '👌', '❤️'];

    /** Laughing emoji, never put on a compliment. */
    public const LAUGHING = ['😂', '🤣'];

    /** Words a typist stretches, in the languages the site's Personas write most. */
    public const STRETCHABLE = [
        'so', 'wow', 'damn', 'hot', 'nice', 'yes', 'love', 'good', 'sexy', 'perfect', 'gorgeous', 'omg', 'god', 'yum',
        'cute', 'pretty', 'beautiful', 'oh', 'yeah', 'please', 'mmm', 'вау', 'ого', 'да', 'боже', 'класс', 'супер',
        'красота', 'ja', 'geil', 'schön', 'sí', 'qué', 'oui', 'bella', 'linda', 'bello',
    ];

    public function __construct(private readonly StudioRandom $random) {}

    /**
     * The comment as this Persona types it.
     *
     * @param  list<string>  $intents  what the comment does, as its slot says
     */
    public function type(string $text, StudioDiscussionPersona $persona, array $intents): string
    {
        $text = self::singleSpaced(trim($text));

        if ($this->random->chance(self::TYPO_SHARE[$persona->typos->value])) {
            $text = $this->slip($text);
        }

        if (str_ends_with($text, '.') && ! str_ends_with($text, '..') && $this->random->chance(self::FULL_STOP_DROPPED)) {
            $text = rtrim(mb_substr($text, 0, -1));
        }

        $text = match ($persona->casing) {
            PersonaCasing::Lower => mb_strtolower($text),
            PersonaCasing::Caps => count(StudioRepetition::words($text)) <= self::CAPS_WORDS ? mb_strtoupper($text) : $text,
            PersonaCasing::Normal => $text,
        };

        if (! $this->random->chance(self::EMOJI_SHARE[$persona->emojiFrequency->value])) {
            return $text;
        }

        $emoji = $this->emoji($persona, $intents);

        if ($emoji === '') {
            return $text;
        }

        return $text.($this->random->chance(0.25) ? '' : ' ').$emoji;
    }

    /**
     * A comment of emoji alone, as this Persona sends one: one to three of
     * its favourites, or of those that fit what the comment does.
     *
     * @param  list<string>  $intents
     */
    public function emojiOnly(StudioDiscussionPersona $persona, array $intents): string
    {
        $emoji = $this->chosen($persona, array_values(array_diff($intents, ['emoji_only', 'disagreement']))) ?? self::DEFAULT_POOL[0];

        return str_repeat($emoji, $this->random->int(1, 3));
    }

    /**
     * One natural slip that fits the text, or the text as it was: an
     * apostrophe left out, your for you're, a stretched word, no space
     * after a comma, a lowercase i. Never a double space.
     */
    public function slip(string $text): string
    {
        $slips = $this->random->shuffled([
            fn (string $text): string => preg_replace("/(?<=\\p{L})['’](?=\\p{L})/u", '', $text) ?? $text,
            fn (string $text): string => preg_replace("/\\b([Yy])ou['’]re\\b/u", '$1our', $text) ?? $text,
            fn (string $text): string => $this->stretched($text),
            fn (string $text): string => preg_replace('/,\s+(?=\S)/u', ',', $text, 1) ?? $text,
            fn (string $text): string => preg_replace('/(?<![\p{L}\p{N}])I(?![\p{L}\p{N}])/u', 'i', $text) ?? $text,
        ]);

        foreach ($slips as $slip) {
            $slipped = self::singleSpaced($slip($text));

            if ($slipped !== $text) {
                return $slipped;
            }
        }

        return $text;
    }

    /**
     * The emoji a comment gets: one, or for a Persona that uses them often
     * now and then two or three of the same; none on a disagreement.
     *
     * @param  list<string>  $intents
     */
    private function emoji(StudioDiscussionPersona $persona, array $intents): string
    {
        if (in_array('disagreement', $intents, true)) {
            return '';
        }

        $emoji = $this->chosen($persona, $intents);

        if ($emoji === null) {
            return '';
        }

        $count = $persona->emojiFrequency === PersonaEmojiFrequency::Frequent && $this->random->chance(0.5) ? $this->random->int(2, 3) : 1;

        return str_repeat($emoji, $count);
    }

    /**
     * One of the Persona's favourites that fits the comment, else one of the
     * pool its intents choose — never a laughing one on a compliment.
     *
     * @param  list<string>  $intents
     */
    private function chosen(StudioDiscussionPersona $persona, array $intents): ?string
    {
        $compliment = in_array('compliment', $intents, true);
        $fits = fn (string $emoji): bool => ! ($compliment && in_array($emoji, self::LAUGHING, true));

        $favourites = array_values(array_filter($persona->favouriteEmoji, $fits));

        if ($favourites !== []) {
            return $this->random->pick($favourites);
        }

        $pool = self::DEFAULT_POOL;

        foreach ($intents as $intent) {
            if (isset(self::POOLS[$intent])) {
                $pool = self::POOLS[$intent];

                break;
            }
        }

        return $this->random->pick(array_values(array_filter($pool, $fits)));
    }

    /** A word people stretch, stretched at its last vowel — or, with none, its last letter. */
    private function stretched(string $text): string
    {
        $words = explode(' ', $text);
        $candidates = [];

        foreach ($words as $index => $word) {
            // Punctuation trimmed by character, never by byte: `…` shares a byte with Cyrillic letters.
            $bare = mb_strtolower(preg_replace('/^[\p{P}\s]+|[\p{P}\s]+$/u', '', $word) ?? $word);

            if (in_array($bare, self::STRETCHABLE, true)) {
                $candidates[] = $index;
            }
        }

        $index = $this->random->pick($candidates);

        if ($index === null) {
            return $text;
        }

        $extra = $this->random->int(2, 4);
        $stretched = preg_replace_callback(
            '/([aeiouyäöüéíóúаеёиоуыэюя])(?!.*[aeiouyäöüéíóúаеёиоуыэюя])/iu',
            fn (array $vowel): string => $vowel[1].str_repeat($vowel[1], $extra),
            $words[$index],
            1,
        );

        $words[$index] = $stretched !== null && $stretched !== $words[$index]
            ? $stretched
            : (preg_replace_callback('/(\p{L})(?!.*\p{L})/u', fn (array $letter): string => $letter[1].str_repeat($letter[1], $extra), $words[$index], 1) ?? $words[$index]);

        return implode(' ', $words);
    }

    private static function singleSpaced(string $text): string
    {
        return preg_replace('/ {2,}/u', ' ', $text) ?? $text;
    }
}
