<?php

namespace App\Support\StudioAi;

/**
 * What one plan's post and thread came to in a dry run
 * (StudioGenerationDryRun): the options the post's request wrote, the thread
 * written for the first title, the calls that wrote them and why a step
 * wrote nothing. Never kept anywhere: what `studio:generation:measure` prints
 * and counts.
 */
final readonly class StudioGenerationSample
{
    /**
     * @param  list<string>  $titles
     * @param  list<string>  $descriptions
     * @param  list<array{key: string, reply_to: string|null, persona_user_id: int, language: string, text: string, flagged: bool, offset_seconds: int}>  $comments  in the thread's order
     */
    public function __construct(
        public int $planId,
        public string $language,
        public array $titles = [],
        public array $descriptions = [],
        public ?StudioImageAnalysisCall $postCall = null,
        public ?string $postError = null,
        public ?string $mood = null,
        public array $comments = [],
        public ?StudioDiscussionGenerationCall $threadCall = null,
        public ?string $threadError = null,
    ) {}

    /** @return list<string> */
    public function commentTexts(): array
    {
        return array_column($this->comments, 'text');
    }

    /**
     * The thread's comments by when they come, the newest first — a reply
     * may come after a later comment on the post — as the site's memory
     * holds them.
     *
     * @return list<string>
     */
    public function commentTextsNewestFirst(): array
    {
        $comments = $this->comments;
        $order = array_keys($comments);

        // By time, the later in the thread first among those of one moment.
        usort($order, fn (int $a, int $b): int => [$comments[$b]['offset_seconds'], $b] <=> [$comments[$a]['offset_seconds'], $a]);

        return array_map(fn (int $index): string => $comments[$index]['text'], $order);
    }

    public function flagged(): int
    {
        return count(array_filter($this->comments, fn (array $comment): bool => $comment['flagged']));
    }

    public function ratings(): int
    {
        return count(array_filter($this->commentTexts(), StudioRepetition::isRating(...)));
    }
}
