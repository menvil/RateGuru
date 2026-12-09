<?php

namespace App\Support\StudioAi;

/**
 * Everything a thread's request carries (StudioThreadBriefs): the site and
 * its profile; the post — its title, its description, its language and,
 * for a video or GIF analysed as one, what the clip is
 * (StudioAnalysisMedia::clipOf()); the analysis of its photo; the comments
 * already under it, with their times, each named as the request names it
 * (`existing_2`); the slots to write; real comments of the library; and
 * what the site already says — with the texts the thread no longer wants.
 */
final readonly class StudioThreadBrief
{
    /**
     * @param  array<string, mixed>  $analysis
     * @param  list<array{comment: string, reply_to?: string, by?: string, seconds_after_post: int, text: string}>  $existing
     * @param  list<StudioThreadSlot>  $slots  those the model writes: never one of emoji alone
     * @param  list<string>  $realComments
     * @param  list<string>  $turnedDown  texts the thread no longer wants, told as already used: those of the comments written again, and those the checks turned down
     * @param  array{kind: string, seconds: int|null, sound: bool}|null  $media  what the post's video or GIF is, beside an analysis that says what moves; none otherwise
     * @param  int  $startAfterPost  how long after the post a boost's comments start: what a slot's time is counted on from, so every moment the request carries is counted from the post
     */
    public function __construct(
        public StudioProjectProfile $profile,
        public string $title,
        public ?string $description,
        public string $language,
        public array $analysis,
        public array $existing,
        public array $slots,
        public array $realComments,
        public StudioSiteMemory $memory,
        public array $turnedDown = [],
        public ?array $media = null,
        public int $startAfterPost = 0,
    ) {}

    /**
     * What the model reads as data.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return [
            'post' => [
                'title' => $this->title,
                'description' => $this->description,
                'language' => StudioLanguage::name($this->language),
                ...($this->media !== null ? ['media' => $this->media] : []),
            ],
            'photo_analysis' => $this->analysis,
            'existing_comments' => $this->existing,
            'slots' => array_map(fn (StudioThreadSlot $slot): array => $slot->toPrompt(), $this->slots),
            'real_comments' => $this->realComments,
            'recently_used_comments' => array_values(array_unique([...$this->turnedDown, ...$this->memory->commentsTold()])),
        ];
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(fn (StudioThreadSlot $slot): string => $slot->key, $this->slots);
    }

    /**
     * The second request: only these slots, the comments kept from the first
     * now part of the thread, and the texts turned down told as already used.
     *
     * @param  list<StudioThreadSlot>  $slots
     * @param  list<array{comment: string, reply_to?: string, by?: string, seconds_after_post: int, text: string}>  $kept
     * @param  list<string>  $turnedDown
     */
    public function again(array $slots, array $kept, array $turnedDown): self
    {
        return new self(
            $this->profile,
            $this->title,
            $this->description,
            $this->language,
            $this->analysis,
            [...$this->existing, ...$kept],
            $slots,
            $this->realComments,
            $this->memory,
            array_values(array_unique([...$this->turnedDown, ...$turnedDown])),
            $this->media,
            $this->startAfterPost,
        );
    }
}
