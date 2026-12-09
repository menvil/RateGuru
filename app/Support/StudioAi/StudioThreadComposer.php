<?php

namespace App\Support\StudioAi;

use App\Enums\StudioDiscussionGenerationError;

/**
 * Turns a thread's slots into its comments' texts (docs/architecture/
 * studio-plans.md, "Discussion generation"):
 *
 * 1. the model writes the words of every slot but those of emoji alone, in
 *    one request (StudioThreadWriter), given no longer than the job has left;
 * 2. the code checks each, in the thread's order (StudioRepetition): a text
 *    that shares a run of three words with a comment the model was told is
 *    already used — the site's, or one turned down for this thread — that
 *    opens with the same word as another
 *    comment of the thread, or that is a second rating, is turned down — as
 *    is a slot left without a text. Within the thread, words may repeat:
 *    plain compliments repeat between people, and a reply picks up the words
 *    of the comment it answers;
 * 3. the slots turned down — and the replies to a comment among them, which
 *    would otherwise answer words it no longer has — are asked for once more,
 *    alone, with the comments kept now part of the thread and the texts
 *    turned down told as already used, only while the job has
 *    LEAST_SECONDS_FOR_ANOTHER left. A text that still fails is kept, and its
 *    slot flagged for the editor; a slot still without a text fails the
 *    generation;
 * 4. every comment is typed as its Persona types (StudioTypingHabits), and
 *    a slot of emoji alone gets its emoji.
 */
final class StudioThreadComposer
{
    /** The least time a second request is made with, in seconds. */
    public const LEAST_SECONDS_FOR_ANOTHER = 25;

    public function __construct(
        private readonly StudioThreadWriter $writer,
        private readonly StudioTypingHabits $typing,
    ) {}

    /**
     * @param  float  $secondsLeft  how long the job may still take to write the thread
     *
     * @throws StudioDiscussionGenerationFailedException when the first request fails, or a slot has no text after the second
     */
    public function compose(StudioDiscussionPrompt $prompt, StudioThreadBrief $brief, float $secondsLeft): StudioDiscussionGenerationResult
    {
        $started = hrtime(true);
        $call = null;
        $texts = [];

        if ($brief->slots !== []) {
            $first = $this->writer->write($brief, $secondsLeft);
            $call = $first->call;
            [$texts, $turnedDown] = $this->checked($brief->slots, $first->texts, $brief);

            $left = $secondsLeft - (hrtime(true) - $started) / 1e9;

            if ($turnedDown !== [] && $left >= self::LEAST_SECONDS_FOR_ANOTHER) {
                [$texts, $call] = $this->again($brief, $texts, $turnedDown, $first->texts, $call, $left - 5);
            }
        }

        $flagged = [];
        $typed = [];

        foreach ($prompt->slots as $slot) {
            $persona = $prompt->context->persona($slot->personaUserId);

            if ($slot->emojiOnly) {
                $typed[$slot->key] = $persona !== null ? $this->typing->emojiOnly($persona, $slot->intents) : '';

                continue;
            }

            [$text, $kept] = $texts[$slot->key] ?? [null, false];

            if ($text === null || $persona === null) {
                throw new StudioDiscussionGenerationFailedException(StudioDiscussionGenerationError::InvalidProviderResponse, $call);
            }

            if (! $kept) {
                $flagged[] = $slot->key;
            }

            $typed[$slot->key] = $this->typing->type($text, $persona, $slot->intents);
        }

        return new StudioDiscussionGenerationResult(
            $typed,
            $call ?? new StudioDiscussionGenerationCall((string) config('content_studio.discussion_generation.model'), 0),
            $flagged,
        );
    }

    /**
     * The second request, for the slots turned down and the replies to a
     * comment among them: what it writes takes their place — kept, or
     * flagged when it fails too — checked with the texts it leaves as they
     * were as part of the thread. A failed request, or a slot it leaves out,
     * leaves the first text — flagged when it was turned down, or when it is
     * a reply to a comment the request did write again; kept as it was when
     * it was asked for again only for answering one that was, and that one
     * is as it was too.
     *
     * @param  array<string, array{0: string|null, 1: bool}>  $texts
     * @param  list<StudioThreadSlot>  $turnedDown
     * @param  array<string, string>  $first
     * @return array{0: array<string, array{0: string|null, 1: bool}>, 1: StudioDiscussionGenerationCall}
     */
    private function again(StudioThreadBrief $brief, array $texts, array $turnedDown, array $first, StudioDiscussionGenerationCall $call, float $timeout): array
    {
        $down = array_map(fn (StudioThreadSlot $slot): string => $slot->key, $turnedDown);
        // A reply to a comment written again answers its new words.
        $asked = array_values(array_filter($brief->slots, fn (StudioThreadSlot $slot): bool => in_array($slot->key, $down, true)
            || ($slot->replyTo !== null && in_array($slot->replyTo, $down, true))));
        $askedKeys = array_map(fn (StudioThreadSlot $slot): string => $slot->key, $asked);
        $kept = [];

        foreach ($brief->slots as $slot) {
            [$text] = $texts[$slot->key] ?? [null, false];

            if ($text !== null && ! in_array($slot->key, $askedKeys, true)) {
                $kept[] = [
                    'comment' => $slot->key,
                    ...($slot->replyTo !== null ? ['reply_to' => $slot->replyTo] : []),
                    'seconds_after_post' => $brief->startAfterPost + $slot->offsetSeconds,
                    'text' => $text,
                ];
            }
        }

        $refused = array_values(array_filter(array_map(fn (StudioThreadSlot $slot): ?string => $first[$slot->key] ?? null, $turnedDown), is_string(...)));
        $retry = $brief->again($asked, $kept, $refused);

        try {
            $second = $this->writer->write($retry, $timeout);
        } catch (StudioDiscussionGenerationFailedException $exception) {
            return [$texts, $exception->call !== null ? $call->and($exception->call) : $call];
        }

        // A slot the second answer leaves out keeps its first text, part of the thread the others are held against.
        $leftAsTheyWere = [];

        foreach ($asked as $slot) {
            [$text] = $texts[$slot->key] ?? [null, false];

            if ($text !== null && trim($second->texts[$slot->key] ?? '') === '') {
                $leftAsTheyWere[] = $text;
            }
        }

        [$rechecked] = $this->checked($asked, $second->texts, $retry, [...array_column($kept, 'text'), ...$leftAsTheyWere]);
        $rewritten = [];

        foreach ($asked as $slot) {
            [$text, $passed] = $rechecked[$slot->key] ?? [null, false];

            if ($text !== null) {
                $texts[$slot->key] = [$text, $passed];
                $rewritten[] = $slot->key;
            } elseif ($slot->replyTo !== null && in_array($slot->replyTo, $rewritten, true) && isset($texts[$slot->key])) {
                // A reply left as it was under a comment written again answers words that are gone.
                $texts[$slot->key][1] = false;
            }
        }

        return [$texts, $call->and($second->call)];
    }

    /**
     * Each slot's text, in the thread's order, and whether it passed; and
     * the slots turned down.
     *
     * @param  list<StudioThreadSlot>  $slots
     * @param  array<string, string>  $written
     * @param  list<string>  $alsoThere  comments kept from the first request, part of the thread
     * @return array{0: array<string, array{0: string|null, 1: bool}>, 1: list<StudioThreadSlot>}
     */
    private function checked(array $slots, array $written, StudioThreadBrief $brief, array $alsoThere = []): array
    {
        $openings = [];
        $ratings = 0;

        foreach ([...array_column($brief->existing, 'text'), ...$alsoThere] as $text) {
            $word = StudioRepetition::firstWord($text);

            if ($word !== null) {
                $openings[$word] = true;
            }

            $ratings += StudioRepetition::isRating($text) ? 1 : 0;
        }

        // The texts the request told as already used are held against as the site's are.
        $turnedDownRuns = StudioRepetition::runsOf($brief->turnedDown);
        $texts = [];
        $turnedDown = [];

        foreach ($slots as $slot) {
            $text = isset($written[$slot->key]) ? trim($written[$slot->key]) : '';

            if ($text === '') {
                $texts[$slot->key] = [null, false];
                $turnedDown[] = $slot;

                continue;
            }

            $word = StudioRepetition::firstWord($text);
            $rating = StudioRepetition::isRating($text);
            $passes = ! $brief->memory->repeatsComment($text)
                && ! StudioRepetition::sharesRun($text, $turnedDownRuns)
                && ($word === null || ! isset($openings[$word]))
                && ! ($rating && $ratings > 0);

            $texts[$slot->key] = [$text, $passes];

            if (! $passes) {
                $turnedDown[] = $slot;

                continue;
            }

            $ratings += $rating ? 1 : 0;

            if ($word !== null) {
                $openings[$word] = true;
            }
        }

        return [$texts, $turnedDown];
    }
}
