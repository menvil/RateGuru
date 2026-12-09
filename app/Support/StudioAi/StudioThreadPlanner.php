<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;
use App\Enums\StudioThreadMood;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioSample;
use App\Queries\Personas\PersonasQuery;
use App\Queries\Studio\StudioSamplesQuery;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioThreadTimeline;
use Carbon\CarbonImmutable;

/**
 * Decides a thread before a word of it is written (docs/architecture/
 * studio-plans.md, "Discussion generation"): its slots — each the profile of a random
 * real comment of the sample library in the post's language, drawn as the
 * thread's mood weights them (StudioThreadMood), at most one of them a
 * rating — which of them answer an earlier comment and how, the language of
 * each, the Persona that writes it (StudioPersonaPicker), and when it comes.
 *
 * - A sample that was a reply makes a reply slot, under one of the comments
 *   on the post before it, in that comment's language, with a move: agree
 *   and add, tease, push back, ask, or a word or two.
 * - A slot about her is hooked on one of the things the analysis says a
 *   visitor notices first, each used once before any repeats; one about
 *   the setting on a thing around her.
 * - A comment on the post is in the post's language, or — about one in
 *   OTHER_LANGUAGE_SHARE — in another language its Persona writes, English
 *   when it writes English more often than not. Personas who write the
 *   post's language come first; once none is left, a comment goes to
 *   another Persona, in its own language.
 * - Each carries two real comments of the library that do the same thing.
 * - Comments on the post come minutes to hours after it, closer together
 *   at first; a reply after the comment it answers and the replies before
 *   it, with a live gap; none past the latest moment the plan's date leaves.
 *
 * While the library has no comment, the built-in profiles stand in
 * (StudioBuiltInProfiles), with no examples.
 *
 * For a post already published (boost()), the comments already under it are
 * part of the thread: a reply may answer one of them, and the timeline
 * places the new comments around them (StudioThreadTimeline).
 */
final class StudioThreadPlanner
{
    /** How many of a thread's comments on the post are in another language its Persona writes. */
    public const OTHER_LANGUAGE_SHARE = 0.15;

    /** How often such a comment is in English, when its Persona writes English. */
    public const ENGLISH_SHARE = 0.7;

    /** How many of the library's comments a thread is drawn from. */
    public const POOL = 60;

    /** How many real comments a slot carries as examples. */
    public const EXAMPLES = 2;

    public function __construct(
        private readonly StudioSamplesQuery $samples,
        private readonly PersonasQuery $personas,
        private readonly StudioRandom $random,
    ) {}

    /**
     * A whole thread of up to `$count` comments, by as many different
     * Personas — fewer when fewer active Personas are left — none of those
     * left out.
     *
     * @param  list<int>  $leftOut  Personas that write none of it: the post's author
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    public function whole(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, int $latestOffset): array
    {
        $thread = $this->drafted($language, $analysis, $count, $mood, $leftOut, []);

        return ['mood' => $thread['mood'], 'slots' => $this->timed($thread['slots'], $latestOffset)];
    }

    /**
     * A whole thread of up to `$count` new comments for a post already
     * published, written beside the comments already under it (a boost's):
     * a reply slot may answer one of those comments on the post as well as
     * a new one — one posted too late for a reply to fit before the latest
     * moment is never answered — in that comment's language when it is
     * known. No Persona that already commented on the post, nor the post's
     * author, is given one. When each comes is the timeline's
     * (StudioThreadTimeline), in seconds after the start, around the
     * comments already there, which never move.
     *
     * @param  list<int>  $leftOut  Personas that write none of it: the post's author, and those who already commented on it
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    public function boost(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, StudioBoostThread $posted, CarbonImmutable $start, int $latestOffset): array
    {
        $latest = $start->addSeconds(max(0, $latestOffset - StudioThreadTimeline::REPLY_GAP[1] - StudioThreadTimeline::PERSONA_GAP));
        $parents = array_map(
            fn (array $comment): array => ['key' => $comment['alias'], 'language' => self::knownLanguage($comment['language']) ?? $language],
            array_values(array_filter($posted->repliable(), fn (array $comment): bool => $comment['created_at']->lessThanOrEqualTo($latest))),
        );
        $thread = $this->drafted($language, $analysis, $count, $mood, $leftOut, $parents);
        $offsets = StudioThreadTimeline::place(
            $start,
            $posted->anchors(),
            array_map(fn (StudioThreadSlot $slot): array => ['key' => $slot->key, 'parent' => $slot->replyTo, 'persona' => $slot->personaUserId], $thread['slots']),
            $this->random,
            max(0, (int) config('content_studio.boost.spread_seconds', 21600)),
            $latestOffset,
        );

        return ['mood' => $thread['mood'], 'slots' => array_map(fn (StudioThreadSlot $slot): StudioThreadSlot => $slot->at($offsets[$slot->key] ?? 0), $thread['slots'])];
    }

    /**
     * The slots of a whole thread, untimed: as many as asked for, by as many
     * different Personas, none of those left out; a reply under one of the
     * thread's own comments on the post before it, or one of these.
     *
     * @param  list<int>  $leftOut
     * @param  list<array{key: string, language: string}>  $posted  comments already under the post a reply may answer
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    private function drafted(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, array $posted): array
    {
        $mood ??= $this->random->pick(StudioThreadMood::cases()) ?? StudioThreadMood::Mixed;
        $picker = new StudioPersonaPicker($this->personas, $this->random);
        $pool = $this->pool($language, $count);
        $remaining = $pool;
        $hooks = new StudioHooks($analysis->aboutHer(), $this->random);
        $taken = $leftOut;
        $slots = [];
        $rating = false;

        while (count($slots) < $count) {
            if ($remaining === []) {
                $remaining = $pool;
            }

            $index = $this->draw($remaining, $mood, $rating);

            if ($index === null) {
                $remaining = $pool;
                $index = $this->draw($remaining, $mood, $rating);

                if ($index === null) {
                    break;
                }
            }

            $sample = $remaining[$index];
            array_splice($remaining, $index, 1);
            $profile = $sample['profile'];

            $parents = [
                ...array_map(
                    fn (StudioThreadSlot $slot): array => ['key' => $slot->key, 'language' => $slot->language],
                    array_values(array_filter($slots, fn (StudioThreadSlot $slot): bool => ! $slot->isReply() && ! $slot->emojiOnly)),
                ),
                ...$posted,
            ];
            $parent = $profile->kind === StudioSampleKind::Reply ? $this->random->pick($parents) : null;
            $persona = $picker->pick($parent['language'] ?? $language, $taken);

            if ($persona === null) {
                break;
            }

            $slots[] = $this->slot(
                key: 'c'.(count($slots) + 1),
                profile: $profile,
                language: $parent['language'] ?? $this->languageOf($persona, $language),
                parent: null,
                persona: $persona,
                hooks: $hooks,
                analysis: $analysis,
                pool: $pool,
                replyTo: $parent['key'] ?? null,
            );
            $taken[] = $persona->userId;
            $rating = $rating || $profile->has('rating');
        }

        return ['mood' => $mood, 'slots' => $slots];
    }

    /** A site language a comment was read as, or none. */
    private static function knownLanguage(?string $language): ?string
    {
        return $language !== null && is_array(config("locales.supported.{$language}")) ? $language : null;
    }

    /**
     * The slot one comment of the plan's discussion is written again on:
     * the one it was written on, when the last whole thread taken in gave
     * its Persona a comment at its level — answering the comment it answers
     * now, by its Persona, at its time — or else a new one, of the library's
     * comments or replies as it is one, in the language of the comment it
     * answers, or of the post.
     *
     * @param  string|null  $replyTo  the comment it answers, as the thread names it (`existing_2`)
     * @param  int|null  $parentPersonaUserId  that comment's Persona
     */
    public function again(int $planId, string $language, StudioImageDescription $analysis, int $personaUserId, ?string $replyTo, ?int $parentPersonaUserId, int $offsetSeconds): StudioThreadSlot
    {
        $last = StudioPlanDiscussionGeneration::lastTreeTakenIn($planId);
        $slots = StudioThreadSlot::listFrom($last?->parameters['slots'] ?? null) ?? [];
        $isReply = $replyTo !== null;

        foreach ($slots as $slot) {
            if ($slot->personaUserId === $personaUserId && $slot->isReply() === $isReply) {
                return new StudioThreadSlot(
                    'c1', $replyTo, $isReply ? ($slot->move ?? $this->random->pick(StudioThreadSlot::MOVES)) : null, $slot->language,
                    $slot->intents, $slot->abouts, $slot->forms, $slot->tones, $slot->length, $slot->hook, $slot->examples,
                    $personaUserId, $offsetSeconds, $slot->emojiOnly,
                );
            }
        }

        $parentLanguage = null;

        foreach ($slots as $slot) {
            if ($isReply && $slot->personaUserId === $parentPersonaUserId && ! $slot->isReply()) {
                $parentLanguage = $slot->language;
            }
        }

        $pool = $this->pool($language, 1);
        $kind = $isReply ? StudioSampleKind::Reply : StudioSampleKind::Comment;
        $ofKind = array_values(array_filter($pool, fn (array $sample): bool => $sample['profile']->kind === $kind));
        $candidates = $ofKind !== [] ? $ofKind : $pool;
        $index = $this->draw($candidates, StudioThreadMood::Mixed, false) ?? 0;

        return $this->slot(
            key: 'c1',
            profile: $candidates[$index]['profile'],
            language: $parentLanguage ?? $language,
            parent: null,
            persona: null,
            hooks: new StudioHooks($analysis->aboutHer(), $this->random),
            analysis: $analysis,
            pool: $pool,
            replyTo: $replyTo,
            personaUserId: $personaUserId,
            offsetSeconds: $offsetSeconds,
        );
    }

    /**
     * @param  list<array{profile: StudioSlotProfile, id: int|null}>  $pool
     */
    private function slot(
        string $key,
        StudioSlotProfile $profile,
        string $language,
        ?StudioThreadSlot $parent,
        ?StudioDiscussionPersona $persona,
        StudioHooks $hooks,
        StudioImageDescription $analysis,
        array $pool,
        ?string $replyTo = null,
        ?int $personaUserId = null,
        int $offsetSeconds = 0,
    ): StudioThreadSlot {
        $replyTo ??= $parent?->key;
        $hook = match (true) {
            $profile->isAboutHer() => $hooks->next(),
            $profile->isAboutSetting() => $this->random->pick($analysis->inScene()),
            default => null,
        };

        return new StudioThreadSlot(
            key: $key,
            replyTo: $replyTo,
            move: $replyTo !== null ? $this->random->pick(StudioThreadSlot::MOVES) : null,
            language: $language,
            intents: $profile->intents !== [] ? $profile->intents : ['compliment'],
            abouts: $profile->abouts !== [] ? $profile->abouts : ['nothing_specific'],
            forms: $profile->forms,
            tones: $profile->tones,
            length: $profile->lengthIn($this->random),
            hook: $hook,
            examples: $this->examples($profile, $pool),
            personaUserId: $persona->userId ?? (int) $personaUserId,
            offsetSeconds: $offsetSeconds,
            emojiOnly: $profile->has('emoji_only'),
        );
    }

    /**
     * The language a comment on the post is in: the post's, or now and then
     * another its Persona writes — English when it writes English, most of
     * the time. A Persona given a comment when nobody left writes the post's
     * language writes its own.
     */
    private function languageOf(StudioDiscussionPersona $persona, string $language): string
    {
        if (! $persona->writes($language)) {
            return $persona->languages[0] ?? $language;
        }

        $others = array_values(array_diff($persona->languages, [$language]));

        if ($others === [] || ! $this->random->chance(self::OTHER_LANGUAGE_SHARE)) {
            return $language;
        }

        return in_array('en', $others, true) && $this->random->chance(self::ENGLISH_SHARE) ? 'en' : (string) $this->random->pick($others);
    }

    /**
     * Two real comments that do what the profile does, its own sample left
     * out; none for a built-in profile's pool.
     *
     * @param  list<array{profile: StudioSlotProfile, id: int|null}>  $pool
     * @return list<string>
     */
    private function examples(StudioSlotProfile $profile, array $pool): array
    {
        $like = array_values(array_filter(
            $pool,
            fn (array $sample): bool => $sample['profile']->text !== null && $sample['profile']->text !== $profile->text
                && array_intersect($sample['profile']->intents, $profile->intents) !== [],
        ));

        return array_map(
            fn (array $sample): string => (string) $sample['profile']->text,
            array_slice($this->random->shuffled($like), 0, self::EXAMPLES),
        );
    }

    /**
     * One of the samples left, as the mood weights it: by its most boosted
     * intent; a rating not at all once the thread has one.
     *
     * @param  list<array{profile: StudioSlotProfile, id: int|null}>  $samples
     */
    private function draw(array $samples, StudioThreadMood $mood, bool $hasRating): ?int
    {
        $boosts = $mood->boosts();

        return $this->random->weightedIndex(array_map(function (array $sample) use ($boosts, $hasRating): float {
            $profile = $sample['profile'];

            if ($hasRating && $profile->has('rating')) {
                return 0.0;
            }

            return max([1.0, ...array_map(fn (string $intent): float => $boosts[$intent] ?? 1.0, $profile->intents)]);
        }, $samples));
    }

    /**
     * The library's comments and replies a thread in this language is drawn
     * from: in the language first, then of any language when it has fewer
     * than the thread has comments, then the built-in profiles when the
     * library has none.
     *
     * @return list<array{profile: StudioSlotProfile, id: int|null}>
     */
    private function pool(string $language, int $least): array
    {
        $samples = $this->samples->pick(StudioSampleKind::Comment, $language, [], self::POOL);

        if (count($samples) < $least) {
            $taken = array_map(fn (StudioSample $sample): int => $sample->id, $samples);

            foreach ($this->samples->pick(StudioSampleKind::Comment, null, [], self::POOL) as $sample) {
                if (count($samples) < self::POOL && ! in_array($sample->id, $taken, true)) {
                    $samples[] = $sample;
                    $taken[] = $sample->id;
                }
            }
        }

        if ($samples !== []) {
            return array_map(fn (StudioSample $sample): array => ['profile' => StudioSlotProfile::ofSample($sample), 'id' => $sample->id], $samples);
        }

        return array_map(fn (StudioSlotProfile $profile): array => ['profile' => $profile, 'id' => null], StudioBuiltInProfiles::of(StudioSampleKind::Comment));
    }

    /**
     * When each comment comes: the first on the post a few minutes after it,
     * each next one on the post a little further apart than the one before;
     * a reply after the comment it answers and the replies before it in its
     * branch, by a live gap; none past the latest moment.
     *
     * @param  list<StudioThreadSlot>  $slots
     * @return list<StudioThreadSlot>
     */
    private function timed(array $slots, int $latestOffset): array
    {
        $latest = max(0, $latestOffset);
        $next = $this->random->int(90, 600);
        $roots = 0;
        $times = [];
        $timed = [];

        foreach ($slots as $slot) {
            if ($slot->replyTo === null) {
                $offset = min($latest, $next);
                $next += (int) round($this->random->int(60, 900) * (1 + $roots / 4));
                $roots++;
            } else {
                $after = $times[$slot->replyTo] ?? 0;
                $offset = min($latest, $after + $this->random->int(120, 2700));
                // The next reply in the branch comes after this one.
                $times[$slot->replyTo] = $offset;
            }

            $times[$slot->key] = $offset;
            $timed[] = $slot->at($offset);
        }

        return $timed;
    }
}
