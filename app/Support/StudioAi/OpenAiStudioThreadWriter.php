<?php

namespace App\Support\StudioAi;

use App\Enums\StudioDiscussionGenerationError;

/**
 * Writes the words of a thread's comments with OpenAI's Responses API: one
 * stateless request — `store` false, no conversation, tool or web search —
 * carrying the instructions and the brief as data (StudioResponsesApi),
 * never the photo. The answer is required as strict Structured Output
 * against schema(): one text for each slot, named by its slot.
 *
 * The instructions are the agreed text (INSTRUCTIONS) with the site's name
 * and its profile (StudioProjectProfile) filled in, the site's register said
 * for a photo of verified adults — Content Studio's own media always, a
 * member's post only when an administrator checked it for the request;
 * otherwise they say plainly that nothing about the person shown is sexual,
 * and the slots and the real comments shown are neutral too
 * (StudioThreadPlanner, StudioThreadBriefs).
 * Under a video or GIF whose analysis says what moves, either way, they say
 * what its media says (CLIP_NOTE). There is no list of words and no number of words in them:
 * a comment's length is its slot's. The model is never told of a Persona or
 * a time; who writes what, when, and how it is typed are the code's
 * (StudioThreadPlanner, StudioTypingHabits).
 */
final class OpenAiStudioThreadWriter implements StudioThreadWriter
{
    private const SCHEMA_NAME = 'studio_thread';

    public const INSTRUCTIONS = <<<'TEXT'
        You write the comments people leave under one post on {site}.
        {project_profile}

        How comments here really are:
        - Most comments are reactions to the photo; some answer another comment. People do not know each other.
        - Most people are not witty; one or two in a thread are. Plain compliments repeat between people, and that is normal.
        - The poster shared the photo: comments talk about her — she, her — or to the poster, the way people comment on a shared photo.
        {clip}{register}
        You get as data: the post (title, description, language), the photo analysis, the comments already under the post with their times, the slots to fill, real comments from this site's library, and comments recently used under other posts.

        Write exactly one comment for each slot. A slot says its language, intent, what it is about, form, tone and length — from one word to a short paragraph; a reply slot also says which comment it answers and how — agree and add, tease, push back, ask, or a word or two.
        - Write in the slot's language as native speakers type on such sites, never a translation of the examples.
        - The comments already there are part of the thread: do not repeat them; a reply picks up the words of the comment it answers.
        - No two comments in the thread start with the same word, and at most one is a rating.
        - Do not reuse a phrase from recently_used_comments.
        - Clean text only: no emoji and no hashtags — emoji, casing and typos are added afterwards.

        Always:
        {nothing_sexual}- Never sexualise a minor, or anyone the photo or the data suggests may be one.
        - Nothing about force or lack of consent.
        TEXT;

    /** What a clip's media says, and how people comment under a clip: only beside an analysis that says what moves. */
    public const CLIP_NOTE = '- The post is a clip: its media says whether it is a video or a GIF, how long it plays and whether it has sound, and the analysis says what moves; some comments under a clip speak of what moves or how it plays.';

    public function __construct(private readonly StudioResponsesApi $api) {}

    public function isConfigured(): bool
    {
        return $this->api->isConfigured()
            && $this->model() !== null
            && $this->seconds('connect_timeout') !== null
            && $this->seconds('timeout') !== null
            && $this->positive('max_output_tokens') !== null;
    }

    /** The most comments a thread has: the setting, or forty without one. */
    public function maxNodes(): int
    {
        return $this->positive('max_nodes') ?? 40;
    }

    public function write(StudioThreadBrief $brief, ?float $timeout = null): StudioThreadWriting
    {
        $model = $this->model();
        $connectTimeout = $this->seconds('connect_timeout');
        $configured = $this->seconds('timeout');
        $maxOutputTokens = $this->positive('max_output_tokens');

        if (! $this->isConfigured() || $model === null || $connectTimeout === null || $configured === null || $maxOutputTokens === null) {
            throw new StudioDiscussionGenerationFailedException(StudioDiscussionGenerationError::NotConfigured);
        }

        $outcome = $this->api->send(
            $this->body($brief, $model, $maxOutputTokens),
            $connectTimeout,
            $timeout !== null ? max(1.0, min($configured, $timeout)) : $configured,
        );
        $call = new StudioDiscussionGenerationCall(
            $outcome->model,
            $outcome->latencyMs,
            $outcome->requestId,
            $outcome->httpStatus,
            $outcome->inputTokens,
            $outcome->outputTokens,
            $outcome->totalTokens,
        );

        if ($outcome->answer === null) {
            throw new StudioDiscussionGenerationFailedException(
                StudioDiscussionGenerationError::tryFrom((string) $outcome->error) ?? StudioDiscussionGenerationError::InvalidProviderResponse,
                $outcome->wasSent() ? $call : null,
            );
        }

        $comments = $outcome->answer['comments'] ?? null;

        if (! is_array($comments) || ! array_is_list($comments)) {
            throw new StudioDiscussionGenerationFailedException(StudioDiscussionGenerationError::InvalidProviderResponse, $call);
        }

        $keys = $brief->keys();
        $texts = [];

        foreach ($comments as $comment) {
            $slot = is_array($comment) ? ($comment['slot'] ?? null) : null;
            $text = is_array($comment) ? ($comment['text'] ?? null) : null;

            if (is_string($slot) && is_string($text) && in_array($slot, $keys, true) && ! isset($texts[$slot])) {
                $texts[$slot] = $text;
            }
        }

        return new StudioThreadWriting($texts, $call);
    }

    /** The instructions as this site's request carries them — for a video's or a GIF's post, with what its media says. */
    public static function instructions(StudioProjectProfile $profile, bool $clip = false): string
    {
        return strtr(self::INSTRUCTIONS, [
            '{site}' => $profile->site,
            '{project_profile}' => $profile->text,
            '{clip}' => $clip ? self::CLIP_NOTE."\n" : '',
            '{register}' => $profile->adultsConfirmed ? '- '.StudioProjectProfile::REGISTER."\n" : '',
            '{nothing_sexual}' => $profile->adultsConfirmed ? '' : '- '.StudioProjectProfile::NOTHING_SEXUAL."\n",
        ]);
    }

    /**
     * The strict schema of the answer: one text for each slot, named by its
     * slot.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function schema(array $keys): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'comments' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'slot' => ['type' => 'string', 'enum' => $keys],
                            'text' => ['type' => 'string'],
                        ],
                        'required' => ['slot', 'text'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['comments'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function body(StudioThreadBrief $brief, string $model, int $maxOutputTokens): array
    {
        $data = json_encode($brief->data(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);

        return [
            'model' => $model,
            'store' => false,
            'instructions' => self::instructions($brief->profile, $brief->media !== null),
            'max_output_tokens' => $maxOutputTokens,
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'input_text', 'text' => "<data>\n{$data}\n</data>"],
                    ],
                ],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => self::SCHEMA_NAME,
                    'strict' => true,
                    'schema' => self::schema($brief->keys()),
                ],
            ],
        ];
    }

    // Each setting is read on its own, never a section as an array.

    private function model(): ?string
    {
        $model = config('content_studio.discussion_generation.model');

        return is_string($model) && trim($model) !== '' ? trim($model) : null;
    }

    private function seconds(string $key): ?float
    {
        $value = config("content_studio.discussion_generation.{$key}");

        return (is_int($value) || is_float($value)) && $value > 0 ? (float) $value : null;
    }

    private function positive(string $key): ?int
    {
        $value = config("content_studio.discussion_generation.{$key}");

        return is_int($value) && $value > 0 ? $value : null;
    }
}
