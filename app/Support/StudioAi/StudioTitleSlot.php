<?php

namespace App\Support\StudioAi;

/**
 * One title the post's request asks for, on the profile of a real title
 * (StudioSlotProfile): its kind, what it is about, its form, its tone and
 * its length, and — when it is about her — a hook on a detail of her the
 * model noticed itself. The model writes the words; the surface comes from
 * the sample the slot was made from (surface()).
 */
final readonly class StudioTitleSlot
{
    /** A title's trailing emoticons the surface takes from its sample. */
    public const EMOTICONS = [';)', ':3', '<3', ':)', ':P', ':p', 'xD', 'XD'];

    public const HOOK = 'a detail about her you noticed — a different one for each such slot';

    public function __construct(
        public string $key,
        public StudioSlotProfile $profile,
        public int $length,
    ) {}

    /**
     * As the model reads it: data, never instructions.
     *
     * @return array<string, mixed>
     */
    public function toPrompt(): array
    {
        return [
            'slot' => $this->key,
            'intent' => $this->profile->intents,
            'about' => $this->profile->abouts,
            'form' => $this->profile->forms,
            'tone' => $this->profile->tones,
            'length' => self::length($this->length),
            ...($this->profile->isAboutHer() ? ['hook' => self::HOOK] : []),
        ];
    }

    /**
     * The title as the sample it was made from was typed: starting in lower
     * case when the sample did, ending in the sample's emoticon when it had
     * one, never ending in a full stop, and one space between words. A text
     * with nothing left in it stays empty.
     */
    public function surface(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if (str_ends_with($text, '.') && ! str_ends_with($text, '..')) {
            $text = rtrim(mb_substr($text, 0, -1));
        }

        // No title is an emoticon alone.
        if ($text === '') {
            return '';
        }

        $sample = trim((string) $this->profile->text);
        $first = mb_substr($sample, 0, 1);

        if ($first !== '' && $first !== mb_strtoupper($first) && $first === mb_strtolower($first)) {
            $text = mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1);
        }

        foreach (self::EMOTICONS as $emoticon) {
            if ($sample !== '' && str_ends_with($sample, $emoticon) && ! str_ends_with($text, $emoticon)) {
                return $text.' '.$emoticon;
            }
        }

        return $text;
    }

    public static function length(int $words): string
    {
        return $words === 1 ? 'about 1 word' : "about {$words} words";
    }
}
