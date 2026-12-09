<?php

namespace App\Support\StudioAi;

/**
 * What the site already says: the titles and the comments of its latest
 * posts — published ones and Studio plans not posted yet — newest first
 * (StudioSiteMemoryQuery). The model is told the newest of them as already
 * used, and the code holds what it wrote against exactly those
 * (StudioRepetition) — never against more than it was told, so a text is
 * turned down only for repeating something the model could see — since
 * each request is new to the model and it reaches for the same phrases from
 * post to post.
 */
final class StudioSiteMemory
{
    /** The most titles, and comments, the model is told. */
    public const TITLES_TOLD = 100;

    public const COMMENTS_TOLD = 150;

    /** The fewest words of a comment the model is told: a plain one-word compliment may repeat. */
    public const LEAST_WORDS_TOLD = 2;

    /** @var array<string, true>|null */
    private ?array $titleRuns = null;

    /** @var array<string, true>|null */
    private ?array $commentRuns = null;

    /**
     * @param  list<string>  $titles  newest first
     * @param  list<string>  $comments  newest first
     */
    public function __construct(
        public readonly array $titles = [],
        public readonly array $comments = [],
    ) {}

    /**
     * This memory with texts newer than any of it in front of it, newest
     * first — what a run that keeps nothing (StudioGenerationDryRun) has
     * written before, so the posts it writes later are held against them as
     * the site would hold them once kept.
     *
     * @param  list<string>  $titles  newest first
     * @param  list<string>  $comments  newest first
     */
    public function withNewer(array $titles, array $comments): self
    {
        return new self([...$titles, ...$this->titles], [...$comments, ...$this->comments]);
    }

    /**
     * The newest titles, each once, as the model is told them.
     *
     * @return list<string>
     */
    public function titlesTold(): array
    {
        return self::told($this->titles, self::TITLES_TOLD, 1);
    }

    /**
     * The newest comments of more than one word, each once, as the model is
     * told them: a plain one-word compliment may repeat, a phrase may not.
     *
     * @return list<string>
     */
    public function commentsTold(): array
    {
        return self::told($this->comments, self::COMMENTS_TOLD, self::LEAST_WORDS_TOLD);
    }

    /** Whether a title shares a run of three words with a title the model was told is already used. */
    public function repeatsTitle(string $title): bool
    {
        return StudioRepetition::sharesRun($title, $this->titleRuns ??= StudioRepetition::runsOf($this->titlesTold()));
    }

    /** Whether a comment shares a run of three words with a comment the model was told is already used. */
    public function repeatsComment(string $comment): bool
    {
        return StudioRepetition::sharesRun($comment, $this->commentRuns ??= StudioRepetition::runsOf($this->commentsTold()));
    }

    /**
     * @param  list<string>  $texts
     * @return list<string>
     */
    private static function told(array $texts, int $limit, int $leastWords): array
    {
        $told = [];

        foreach ($texts as $text) {
            $text = trim($text);

            if ($text === '' || count(StudioRepetition::words($text)) < $leastWords || in_array($text, $told, true)) {
                continue;
            }

            $told[] = $text;

            if (count($told) === $limit) {
                break;
            }
        }

        return $told;
    }
}
