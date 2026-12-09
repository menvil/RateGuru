<?php

namespace App\Support\StudioAi;

use App\Enums\StudioImageAnalysisError;

/**
 * Writes a plan's post from its photo with OpenAI's Responses API: one
 * stateless request — `store` false, no conversation, tool or web search —
 * carrying the instructions, the brief's data and the photo itself as a
 * base64 data URL, never a link to it (StudioResponsesApi). A video or GIF
 * is shown as its frames, in the order they play, after a line that says
 * what they are (StudioAnalysisMedia). The answer is required as strict
 * Structured Output against schema(): the analysis of the photo with what a
 * visitor notices (StudioImageDescription) — for a clip, what moves too —
 * and one text for each title and description slot.
 *
 * The instructions are the agreed text (INSTRUCTIONS) with the site's name,
 * its profile (StudioProjectProfile) and the post's language filled in. For
 * a photo of verified adults — Content Studio's own media always, with no
 * setting to say so — they say the site's register and title posts as adult
 * forums do; for a member's post they title them as forums do and say
 * plainly that nothing about the person shown is sexual — the brief's slots
 * are neutral then too (StudioPostBriefs). For a clip, either way, they say what motion
 * is (MOTION_NOTE) and what its media says (CLIP_NOTE), in words that hold
 * under both. There is no list of words and no number of words in them: a
 * title's length is its slot's, and the code types it as its sample was
 * (StudioTitleSlot::surface()).
 *
 * An answer whose analysis is not a valid description, or with no usable
 * title, is refused whole; a title the site already has a phrase of is left
 * out of the options (StudioPostBrief::options()).
 */
final class OpenAiStudioPostWriter implements StudioPostWriter
{
    private const SCHEMA_NAME = 'studio_post';

    public const INSTRUCTIONS = <<<'TEXT'
        You look at one photo, or a few frames of one video, that is about to be posted on {site}.
        {project_profile}

        First describe it for the editors, in plain English:
        - summary, subjects, actions, setting, composition, notable_details, visible_text, uncertainties;
        - viewer_notes: what a visitor of this site notices — how the person presents, body and figure, face, expression and where she looks, hair, makeup, clothes and accessories, pose and mood; about_her: the things about her a visitor notices first; in_scene: the things around her that stand out{motion}.

        Then write the post's texts as its poster. The poster is a regular of the site who found this photo and shares it — not the person in it — so a title talks about her, to the visitors, or just labels the photo.
        {register}- Titles: one for each of title_slots, in {language}, the way people really title posts on {forums}. Each slot says its kind, what it is about, its form, its tone and its length; a slot with a hook is built on that detail.
        - Descriptions: one for each of description_slots, at its length — most posts on such sites have none, so they read as something the poster added in passing.
        - real_titles come from this site's library and show how people here write: write new ones in that spirit, natively in {language}, never a copy or a translation of one.
        - recently_used_titles are already on the site: do not reuse one or open the same way.
        {clip}- Clean text only: no emoji, emoticons, hashtags or quotation marks — they are added afterwards.

        Always:
        {nothing_sexual}- Never sexualise a minor, or anyone the photo or the data suggests may be one.
        - Nothing about force or lack of consent.
        TEXT;

    /** The viewer notes' motion, described for a clip's request only. */
    public const MOTION_NOTE = '; motion: what moves across the frames, and how';

    /** What a clip's media says, and how people title a clip, for a clip's request only. */
    public const CLIP_NOTE = '- media says whether the clip is a video or a GIF, how long it plays and whether it has sound; people titling a clip now and then speak of what moves or how it plays.';

    public function __construct(private readonly StudioResponsesApi $api) {}

    public function isConfigured(): bool
    {
        return $this->api->isConfigured()
            && $this->model() !== null
            && $this->seconds('connect_timeout') !== null
            && $this->seconds('timeout') !== null
            && $this->maxOutputTokens() !== null;
    }

    public function write(StudioPostBrief $brief, ?float $timeout = null): StudioPostDraft
    {
        $model = $this->model();
        $connectTimeout = $this->seconds('connect_timeout');
        $configured = $this->seconds('timeout');
        $maxOutputTokens = $this->maxOutputTokens();

        if (! $this->isConfigured() || $model === null || $connectTimeout === null || $configured === null || $maxOutputTokens === null) {
            throw new StudioImageAnalysisFailedException(StudioImageAnalysisError::NotConfigured);
        }

        $outcome = $this->api->send(
            $this->body($brief, $model, $maxOutputTokens),
            $connectTimeout,
            $timeout !== null ? max(1.0, min($configured, $timeout)) : $configured,
        );
        $call = new StudioImageAnalysisCall(
            $outcome->model,
            $outcome->latencyMs,
            $outcome->requestId,
            $outcome->httpStatus,
            $outcome->inputTokens,
            $outcome->outputTokens,
            $outcome->totalTokens,
        );

        if ($outcome->answer === null) {
            throw new StudioImageAnalysisFailedException(
                StudioImageAnalysisError::tryFrom((string) $outcome->error) ?? StudioImageAnalysisError::InvalidProviderResponse,
                $outcome->wasSent() ? $call : null,
            );
        }

        $draft = self::draftFrom($brief, $outcome->answer, $call);

        if ($draft === null) {
            throw new StudioImageAnalysisFailedException(StudioImageAnalysisError::InvalidProviderResponse, $call);
        }

        return $draft;
    }

    /** The instructions as this site's request carries them. */
    public static function instructions(StudioPostBrief $brief): string
    {
        return strtr(self::INSTRUCTIONS, [
            '{site}' => $brief->profile->site,
            '{project_profile}' => $brief->profile->text,
            '{language}' => StudioLanguage::name($brief->language),
            '{register}' => $brief->profile->adultsConfirmed ? StudioProjectProfile::REGISTER."\n" : '',
            '{forums}' => $brief->profile->adultsConfirmed ? 'adult forums' : 'forums',
            '{nothing_sexual}' => $brief->profile->adultsConfirmed ? '' : '- '.StudioProjectProfile::NOTHING_SEXUAL."\n",
            '{motion}' => $brief->media->isClip() ? self::MOTION_NOTE : '',
            '{clip}' => $brief->media->isClip() ? self::CLIP_NOTE."\n" : '',
        ]);
    }

    /**
     * The strict schema of the answer: the analysis — with motion when the
     * request shows a clip's frames — then one text for each title slot and
     * each description slot, named by its slot.
     *
     * @param  list<string>  $titleKeys
     * @param  list<string>  $descriptionKeys
     * @return array<string, mixed>
     */
    public static function schema(array $titleKeys, array $descriptionKeys, bool $motion = false): array
    {
        $texts = fn (array $keys): array => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'slot' => $keys === [] ? ['type' => 'string'] : ['type' => 'string', 'enum' => $keys],
                    'text' => ['type' => 'string'],
                ],
                'required' => ['slot', 'text'],
                'additionalProperties' => false,
            ],
        ];

        return [
            'type' => 'object',
            'properties' => [
                'analysis' => StudioImageDescription::schema($motion),
                'titles' => $texts($titleKeys),
                'descriptions' => $texts($descriptionKeys),
            ],
            'required' => ['analysis', 'titles', 'descriptions'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function body(StudioPostBrief $brief, string $model, int $maxOutputTokens): array
    {
        $data = json_encode($brief->data(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        $framesLine = $brief->media->framesLine();

        return [
            'model' => $model,
            'store' => false,
            'instructions' => self::instructions($brief),
            'max_output_tokens' => $maxOutputTokens,
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'input_text', 'text' => "<data>\n{$data}\n</data>"],
                        ...($framesLine !== null ? [['type' => 'input_text', 'text' => $framesLine]] : []),
                        ...array_map(fn (StudioAnalysisImage $image): array => ['type' => 'input_image', 'image_url' => $image->dataUrl()], $brief->media->images),
                    ],
                ],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => self::SCHEMA_NAME,
                    'strict' => true,
                    'schema' => self::schema($brief->titleKeys(), $brief->descriptionKeys(), $brief->media->isClip()),
                ],
            ],
        ];
    }

    /**
     * The draft an answer makes: a valid description — with motion exactly
     * when the request showed a clip — and at least one usable title; none
     * otherwise.
     *
     * @param  array<mixed>  $answer
     */
    private static function draftFrom(StudioPostBrief $brief, array $answer, StudioImageAnalysisCall $call): ?StudioPostDraft
    {
        $description = is_array($answer['analysis'] ?? null) ? StudioImageDescription::from($answer['analysis']) : null;

        if ($description === null || $description->viewerNotes === null || ($description->motion() !== null) !== $brief->media->isClip()) {
            return null;
        }

        $options = $brief->options(
            self::bySlot($answer['titles'] ?? null, $brief->titleKeys()),
            self::bySlot($answer['descriptions'] ?? null, $brief->descriptionKeys()),
        );

        return $options['titles'] === [] ? null : new StudioPostDraft($description, $options['titles'], $options['descriptions'], $call, $brief->language);
    }

    /**
     * The text written for each slot asked for, the first one for a slot
     * named twice; a slot never asked for is not one.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function bySlot(mixed $entries, array $keys): array
    {
        $texts = [];

        foreach (is_array($entries) && array_is_list($entries) ? $entries : [] as $entry) {
            $slot = is_array($entry) ? ($entry['slot'] ?? null) : null;
            $text = is_array($entry) ? ($entry['text'] ?? null) : null;

            if (is_string($slot) && is_string($text) && in_array($slot, $keys, true) && ! isset($texts[$slot])) {
                $texts[$slot] = $text;
            }
        }

        return $texts;
    }

    // Each setting is read on its own, never a section as an array.

    private function model(): ?string
    {
        $model = config('content_studio.post_generation.model');

        return is_string($model) && trim($model) !== '' ? trim($model) : null;
    }

    private function seconds(string $key): ?float
    {
        $value = config("content_studio.post_generation.{$key}");

        return (is_int($value) || is_float($value)) && $value > 0 ? (float) $value : null;
    }

    private function maxOutputTokens(): ?int
    {
        $value = config('content_studio.post_generation.max_output_tokens');

        return is_int($value) && $value > 0 ? $value : null;
    }
}
