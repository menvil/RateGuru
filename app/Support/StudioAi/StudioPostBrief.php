<?php

namespace App\Support\StudioAi;

use App\Support\Posts\PostContentRules;

/**
 * Everything the post's one request carries, as the code decided it
 * (StudioPostBriefs): the photo — or a video's frames, with what the clip
 * is (StudioAnalysisMedia) — the site and its profile, the post's language,
 * the title slots — each on the profile of a real title of the library —
 * the description slots and their lengths, real titles of the library to
 * show how people here write, and what the site already says
 * (StudioSiteMemory).
 *
 * What comes back is made into options here (options()): each title typed
 * as its slot's sample was typed, and a title the site already has a phrase
 * of, or one the batch has already, left out — the model is never asked
 * again for a title, a batch being ten options of which one is chosen.
 */
final readonly class StudioPostBrief
{
    /**
     * @param  list<StudioTitleSlot>  $titleSlots
     * @param  list<array{slot: string, words: int}>  $descriptionSlots
     * @param  list<string>  $realTitles
     */
    public function __construct(
        public StudioAnalysisMedia $media,
        public StudioProjectProfile $profile,
        public string $language,
        public array $titleSlots,
        public array $descriptionSlots,
        public array $realTitles,
        public StudioSiteMemory $memory,
    ) {}

    /**
     * What the model reads as data besides the photo or the frames — for a
     * clip, first what it is (`media`).
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $media = $this->media->data();

        return [
            ...($media !== null ? ['media' => $media] : []),
            'title_slots' => array_map(fn (StudioTitleSlot $slot): array => $slot->toPrompt(), $this->titleSlots),
            'description_slots' => array_map(fn (array $slot): array => ['slot' => $slot['slot'], 'length' => StudioTitleSlot::length($slot['words'])], $this->descriptionSlots),
            'real_titles' => $this->realTitles,
            'recently_used_titles' => $this->memory->titlesTold(),
        ];
    }

    /** @return list<string> */
    public function titleKeys(): array
    {
        return array_map(fn (StudioTitleSlot $slot): string => $slot->key, $this->titleSlots);
    }

    /** @return list<string> */
    public function descriptionKeys(): array
    {
        return array_map(fn (array $slot): string => $slot['slot'], $this->descriptionSlots);
    }

    /**
     * The options what the model wrote makes: each title, in its slot's
     * order, typed as its sample was, within a post title's bounds, and not
     * one the site or the batch already has a phrase of — unless every title
     * has, when they are kept rather than none; each description within a
     * post description's bounds, once.
     *
     * @param  array<string, string>  $titles  by slot
     * @param  array<string, string>  $descriptions  by slot
     * @return array{titles: list<string>, descriptions: list<string>}
     */
    public function options(array $titles, array $descriptions): array
    {
        $fresh = [];
        $repeated = [];
        $runs = [];

        foreach ($this->titleSlots as $slot) {
            $text = isset($titles[$slot->key]) && trim($titles[$slot->key]) !== '' ? $slot->surface($titles[$slot->key]) : '';

            if (! self::isText($text) || str_contains($text, "\n")
                || mb_strlen($text) < PostContentRules::TITLE_MIN_LENGTH || mb_strlen($text) > PostContentRules::TITLE_LIMIT
                || in_array(mb_strtolower($text), array_map(mb_strtolower(...), [...$fresh, ...$repeated]), true)) {
                continue;
            }

            if ($this->memory->repeatsTitle($text) || StudioRepetition::sharesRun($text, $runs)) {
                $repeated[] = $text;

                continue;
            }

            $fresh[] = $text;
            $runs += StudioRepetition::runs($text);
        }

        $kept = [];

        foreach ($this->descriptionSlots as $slot) {
            $text = trim((string) ($descriptions[$slot['slot']] ?? ''));

            if (self::isText($text) && $text !== '' && mb_strlen($text) <= PostContentRules::DESCRIPTION_LIMIT && ! in_array($text, $kept, true)) {
                $kept[] = $text;
            }
        }

        return ['titles' => $fresh !== [] ? $fresh : $repeated, 'descriptions' => $kept];
    }

    /** Valid UTF-8 with no control character but a line feed. */
    private static function isText(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}]/u', $value) === 0;
    }
}
