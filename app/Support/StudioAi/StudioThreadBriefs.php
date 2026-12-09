<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;
use App\Models\MediaAsset;
use App\Models\StudioSample;
use App\Queries\Studio\StudioSamplesQuery;
use App\Queries\Studio\StudioSiteMemoryQuery;

/**
 * Makes the brief of a thread's request (StudioThreadBrief) from what the
 * generation asks (StudioDiscussionPrompt): for a whole thread no comment is
 * there yet, since it takes the place of the plan's; for one comment written
 * again, every other comment of the plan's discussion is, and the text it
 * replaces is told as already used. Real comments of the library in the
 * post's language — of any language when it has too few — and what the site
 * already says, the plan itself left out. For a video or GIF whose analysis
 * says what moves, what the clip is: its kind, its length and whether it has
 * sound.
 *
 * For a boost, the comments already under its post come first, each by the
 * name the generation kept for it, its writer by an alias
 * (StudioBoostThread::forRequest()); a whole thread is written beside them,
 * never in their place.
 *
 * Whether everyone shown is a verified adult is the prompt's
 * (StudioDiscussionPrompt::$adultsConfirmed): always so for Content Studio's
 * own media, for a member's post as the administrator answered. Not so, the
 * site's register is not said, and no real comment that is horny, a proposal
 * or about her body (StudioSlotProfile::needsVerifiedAdults()) is shown, as
 * no slot of the thread is one. What the site already says
 * (`recently_used_comments`) is a list not to repeat, never an example, and
 * goes as it is.
 */
final class StudioThreadBriefs
{
    /** How many real comments of the library a request shows. */
    public const REAL_COMMENTS = 15;

    public function __construct(
        private readonly StudioSamplesQuery $samples,
        private readonly StudioSiteMemoryQuery $memory,
    ) {}

    /** @param  StudioSiteMemory|null  $memory  what the site already says, when the caller read it already; the site's own otherwise */
    public function for(StudioDiscussionPrompt $prompt, int $planId, ?StudioSiteMemory $memory = null): StudioThreadBrief
    {
        $context = $prompt->context;
        $labels = $context->labels();
        $existing = $context->thread?->forRequest() ?? [];
        $replaced = [];

        if ($prompt->mode->isTargeted()) {
            // A reply to the comment written again answers the slot it is written on.
            foreach ($prompt->scope as $id) {
                $labels[$id] = $prompt->slots[0]->key ?? $labels[$id];
            }

            foreach ($context->nodes as $node) {
                if (in_array($node->id, $prompt->scope, true)) {
                    $replaced[] = $node->body;

                    continue;
                }

                $answers = $node->parent_id !== null ? ($labels[$node->parent_id] ?? null) : $context->postedNameOf($node);
                $existing[] = [
                    'comment' => $labels[$node->id],
                    ...($answers !== null ? ['reply_to' => $answers] : []),
                    // Counted from the post, as the comments already there are: a boost's from its start, after the post.
                    'seconds_after_post' => $context->startAfterPost + $node->offset_seconds,
                    'text' => $node->body,
                ];
            }
        }

        return new StudioThreadBrief(
            profile: StudioProjectProfile::current($prompt->adultsConfirmed),
            title: $context->title,
            description: $context->description,
            language: $context->language,
            analysis: $context->image->toArray(),
            existing: $existing,
            slots: array_values(array_filter($prompt->slots, fn (StudioThreadSlot $slot): bool => ! $slot->emojiOnly)),
            realComments: $this->realComments($context->language, $prompt->adultsConfirmed),
            memory: $memory ?? $this->memory->recall($planId, $context->thread?->postId),
            turnedDown: $replaced,
            // What the clip is, only beside an analysis that says what moves:
            // one written from the poster alone, or before clips were shown
            // as frames, is a photo's to the thread.
            media: $context->image->motion() !== null ? self::clipOf($context->imageAssetId) : null,
            startAfterPost: $context->startAfterPost,
        );
    }

    /**
     * What the post's video or GIF is; none for a photo.
     *
     * @return array{kind: string, seconds: int|null, sound: bool}|null
     */
    private static function clipOf(int $assetId): ?array
    {
        $asset = MediaAsset::query()->find($assetId);

        return $asset !== null ? StudioAnalysisMedia::clipOf($asset) : null;
    }

    /**
     * Real comments of the library: in the post's language, then of any
     * language while it has too few — for a photo not known to show verified
     * adults, none that is horny, a proposal or about her body, left out by
     * the draw itself, so the language's own neutral comments come first.
     *
     * @return list<string>
     */
    private function realComments(string $language, bool $adults): array
    {
        $samples = $this->samples->pick(StudioSampleKind::Comment, $language, [], self::REAL_COMMENTS, neutralOnly: ! $adults);

        if (count($samples) < self::REAL_COMMENTS) {
            $taken = array_map(fn (StudioSample $sample): int => $sample->id, $samples);

            // As many more as were taken already: those of the language drawn again are skipped, the rest fill up.
            foreach ($this->samples->pick(StudioSampleKind::Comment, null, [], self::REAL_COMMENTS + count($taken), neutralOnly: ! $adults) as $sample) {
                if (count($samples) < self::REAL_COMMENTS && ! in_array($sample->id, $taken, true)) {
                    $samples[] = $sample;
                    $taken[] = $sample->id;
                }
            }
        }

        return array_map(fn (StudioSample $sample): string => $sample->text, $samples);
    }
}
