<?php

namespace App\Support\StudioAi;

use App\Enums\PersonaEmojiFrequency;
use App\Enums\StudioSampleKind;
use App\Enums\StudioThreadMood;
use App\Models\StudioPlanDiscussionGeneration;
use App\Models\StudioSample;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Queries\Studio\StudioSamplesQuery;
use App\Support\Studio\StudioBoostThread;
use App\Support\Studio\StudioThreadTimeline;
use App\Support\Studio\StudioVerifiedAdults;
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
 * - Each carries up to two real comments of the library that do the same
 *   thing, when it has them.
 * - Comments on the post come minutes to hours after it, closer together
 *   at first; a reply after the comment it answers and the replies before
 *   it, with a live gap; none past the latest moment the plan's date leaves.
 *
 * While the library has no comment, the built-in profiles stand in
 * (StudioBuiltInProfiles), with no examples — and once it has nothing left
 * to draw but a second rating, they carry the thread on. Until an administrator has
 * confirmed that everyone in the photos is a verified adult, no slot is
 * horny, a proposal or about her body: a neutral built-in profile stands in
 * for each such sample, and a slot of a whole thread decided before is not
 * written on again.
 *
 * For a post already published (boost()), the comments already under it are
 * part of the thread: a reply may answer one of them, and the timeline
 * places the new comments around them (StudioThreadTimeline). For a member's
 * post, whether everyone shown is a verified adult is the administrator's
 * answer for that request (`$adults`), never the project's confirmation,
 * which covers Content Studio's own media only.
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
     * @param  bool|null  $adults  whether everyone shown was confirmed an adult for this request — a member's post; none for the project's confirmation
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    public function boost(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, StudioBoostThread $posted, CarbonImmutable $start, int $latestOffset, ?bool $adults = null): array
    {
        $latest = $start->addSeconds(max(0, $latestOffset - StudioThreadTimeline::REPLY_GAP[1] - StudioThreadTimeline::PERSONA_GAP));
        $parents = array_map(
            fn (array $comment): array => ['key' => $comment['alias'], 'language' => self::knownLanguage($comment['language']) ?? $language],
            array_values(array_filter($posted->repliable(), fn (array $comment): bool => $comment['created_at']->lessThanOrEqualTo($latest))),
        );
        $thread = $this->drafted($language, $analysis, $count, $mood, $leftOut, $parents, $adults);
        $offsets = StudioThreadTimeline::place(
            $start,
            $posted->anchors(),
            array_map(fn (StudioThreadSlot $slot): array => ['key' => $slot->key, 'parent' => $slot->replyTo, 'persona' => $slot->personaUserId], $thread['slots']),
            $this->random,
            max(0, (int) config('content_studio.boost.spread_seconds', 21600)),
            $latestOffset,
        );

        // A comment that would come past the latest moment is left out, never moved before what it answers.
        $kept = array_values(array_filter($thread['slots'], fn (StudioThreadSlot $slot): bool => array_key_exists($slot->key, $offsets)));

        return ['mood' => $thread['mood'], 'slots' => array_map(fn (StudioThreadSlot $slot): StudioThreadSlot => $slot->at($offsets[$slot->key]), $kept)];
    }

    /**
     * The slots of a whole thread, untimed: as many as asked for, by as many
     * different Personas, none of those left out; a reply under one of the
     * thread's own comments on the post before it, or one of these.
     *
     * @param  list<int>  $leftOut
     * @param  list<array{key: string, language: string}>  $posted  comments already under the post a reply may answer
     * @param  bool|null  $adults  whether everyone shown was confirmed an adult for this request; none for the project's confirmation
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    private function drafted(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, array $posted, ?bool $adults = null): array
    {
        $mood ??= $this->random->pick(StudioThreadMood::cases()) ?? StudioThreadMood::Mixed;
        $picker = new StudioPersonaPicker($this->personas, $this->random);
        $adults ??= self::adultsConfirmed();
        $pool = $this->pool($language, $count, $adults);
        $withBuiltIn = false;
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

                // Nothing left but ratings, and the thread has one: the built-in profiles carry on.
                if ($index === null && ! $withBuiltIn) {
                    $pool = [...$pool, ...self::builtIn($adults)];
                    $withBuiltIn = true;
                    $remaining = $pool;
                    $index = $this->draw($remaining, $mood, $rating);
                }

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
                // A reply drawn before there is a comment to answer is a comment on the post.
                profile: $parent === null ? $profile->onThePost() : $profile,
                language: $parent !== null ? $this->replyLanguage($persona, $parent['language']) : $this->languageOf($persona, $language),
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
     * now, in that comment's language, by its Persona, at its time — or else
     * a new one, of the library's comments or replies as it is one, in the
     * language of the comment it answers, or of the post. Either is in a
     * language its Persona writes now.
     *
     * @param  string|null  $replyTo  the comment it answers, as the thread names it (`existing_2`)
     * @param  int|null  $parentPersonaUserId  that comment's Persona
     * @param  bool|null  $adults  whether everyone shown was confirmed an adult for this request — a member's post; none for the project's confirmation
     * @param  string|null  $answeredLanguage  the language a comment already under a boost's post it answers was read as, when it was
     */
    public function again(int $planId, string $language, StudioImageDescription $analysis, int $personaUserId, ?string $replyTo, ?int $parentPersonaUserId, int $offsetSeconds, ?bool $adults = null, ?string $answeredLanguage = null): StudioThreadSlot
    {
        $last = StudioPlanDiscussionGeneration::lastTreeTakenIn($planId);
        $slots = StudioThreadSlot::listFrom($last?->parameters['slots'] ?? null) ?? [];
        $isReply = $replyTo !== null;
        $adults ??= self::adultsConfirmed();

        $account = User::query()->with('personaProfile')->find($personaUserId);
        $persona = $account !== null ? StudioDiscussionPersona::of($account) : null;

        // A comment already under the post is answered in its own language, when the site knows it.
        $parentLanguage = $isReply ? self::knownLanguage($answeredLanguage) : null;

        foreach ($slots as $slot) {
            if ($isReply && $answeredLanguage === null && $slot->personaUserId === $parentPersonaUserId && ! $slot->isReply()) {
                $parentLanguage = $slot->language;
            }
        }

        foreach ($slots as $slot) {
            if ($slot->personaUserId !== $personaUserId || $slot->isReply() !== $isReply) {
                continue;
            }

            // A slot decided while verified adults were confirmed is not written on once they are not.
            if (! $adults && StudioSlotProfile::labelsNeedVerifiedAdults($slot->intents, $slot->abouts)) {
                break;
            }

            $emojiOnly = $slot->emojiOnly && ! self::typesNoEmoji($persona);
            $wordsInstead = $slot->emojiOnly && ! $emojiOnly;
            $intents = $wordsInstead ? self::withoutEmojiOnly($slot->intents) : $slot->intents;
            // A reply is in the language of the comment it answers now, as a new one would be,
            // and no comment is in a language its Persona has stopped writing.
            $slotLanguage = $parentLanguage ?? $slot->language;

            if ($persona !== null && ! $persona->writes($slotLanguage)) {
                $slotLanguage = $isReply ? $this->replyLanguage($persona, $slotLanguage) : $this->languageOf($persona, $language);
            }

            return new StudioThreadSlot(
                'c1', $replyTo, $isReply ? ($slot->move ?? $this->random->pick(StudioThreadSlot::MOVES)) : null, $slotLanguage,
                $intents, $slot->abouts, $wordsInstead ? ['one_word'] : $slot->forms, $slot->tones,
                $wordsInstead ? $this->random->int(1, 2) : $slot->length,
                $slot->hook,
                // Its examples drawn afresh from what may be written now.
                $adults ? $slot->examples : $this->examples(
                    new StudioSlotProfile($isReply ? StudioSampleKind::Reply : StudioSampleKind::Comment, $intents, $slot->abouts, $slot->forms, $slot->tones, $slot->length),
                    $this->pool($language, 1, $adults),
                ),
                $personaUserId, $offsetSeconds, $emojiOnly,
            );
        }

        $pool = $this->pool($language, 1, $adults);
        $kind = $isReply ? StudioSampleKind::Reply : StudioSampleKind::Comment;
        $ofKind = array_values(array_filter($pool, fn (array $sample): bool => $sample['profile']->kind === $kind));
        $candidates = $ofKind !== [] ? $ofKind : $pool;
        $index = $this->draw($candidates, StudioThreadMood::Mixed, false) ?? 0;
        $profile = $candidates[$index]['profile'];
        $language = $parentLanguage ?? $language;

        return $this->slot(
            key: 'c1',
            profile: $isReply ? $profile : $profile->onThePost(),
            language: $persona !== null ? $this->replyLanguage($persona, $language) : $language,
            parent: null,
            persona: $persona,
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
        // A Persona that types no emoji writes a word or two where the sample was emoji alone.
        $emojiOnly = $profile->has('emoji_only') && ! self::typesNoEmoji($persona);
        $wordsInstead = $profile->has('emoji_only') && ! $emojiOnly;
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
            intents: $wordsInstead ? self::withoutEmojiOnly($profile->intents) : ($profile->intents !== [] ? $profile->intents : ['compliment']),
            abouts: $profile->abouts !== [] ? $profile->abouts : ['nothing_specific'],
            forms: $wordsInstead ? ['one_word'] : $profile->forms,
            tones: $profile->tones,
            length: $wordsInstead ? $this->random->int(1, 2) : $profile->lengthIn($this->random),
            hook: $hook,
            examples: $this->examples($profile, $pool),
            personaUserId: $persona->userId ?? (int) $personaUserId,
            offsetSeconds: $offsetSeconds,
            emojiOnly: $emojiOnly,
        );
    }

    /**
     * The language a reply is in: the comment's it answers, or — given to a
     * Persona that does not write it, nobody left who does — its own.
     */
    private function replyLanguage(StudioDiscussionPersona $persona, string $language): string
    {
        return $persona->writes($language) ? $language : ($persona->languages[0] ?? $language);
    }

    /** Whether a Persona types no emoji at all. */
    private static function typesNoEmoji(?StudioDiscussionPersona $persona): bool
    {
        return $persona !== null && $persona->emojiFrequency === PersonaEmojiFrequency::None;
    }

    /**
     * What a comment of emoji alone does, said in a word or two instead.
     *
     * @param  list<string>  $intents
     * @return list<string>
     */
    private static function withoutEmojiOnly(array $intents): array
    {
        $left = array_values(array_diff($intents, ['emoji_only']));

        return $left !== [] ? $left : ['compliment'];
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
     * library has none. Until an administrator has confirmed that everyone
     * in the photos is a verified adult, each that is horny, a proposal or
     * about her body (StudioSlotProfile::needsVerifiedAdults()) is replaced
     * by a neutral built-in profile of its kind, so neither it nor its text
     * as an example reaches the model.
     *
     * @return list<array{profile: StudioSlotProfile, id: int|null}>
     */
    private function pool(string $language, int $least, bool $adults): array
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

        if ($samples === []) {
            return self::builtIn($adults);
        }

        $neutral = [];
        $turns = [];
        $pool = [];

        foreach ($samples as $sample) {
            $profile = StudioSlotProfile::ofSample($sample);

            if ($adults || ! $profile->needsVerifiedAdults()) {
                $pool[] = ['profile' => $profile, 'id' => $sample->id];

                continue;
            }

            $kind = $profile->kind->value;
            $neutral[$kind] ??= $this->random->shuffled(StudioBuiltInProfiles::neutral($profile->kind));
            $turns[$kind] = ($turns[$kind] ?? -1) + 1;

            if ($neutral[$kind] !== []) {
                $pool[] = ['profile' => $neutral[$kind][$turns[$kind] % count($neutral[$kind])], 'id' => null];
            }
        }

        return $pool;
    }

    /**
     * The built-in comments and replies, as a pool: only the neutral ones
     * until verified adults are confirmed.
     *
     * @return list<array{profile: StudioSlotProfile, id: int|null}>
     */
    private static function builtIn(bool $adults): array
    {
        $profiles = $adults
            ? StudioBuiltInProfiles::of(StudioSampleKind::Comment)
            : [...StudioBuiltInProfiles::neutral(StudioSampleKind::Comment), ...StudioBuiltInProfiles::neutral(StudioSampleKind::Reply)];

        return array_map(fn (StudioSlotProfile $profile): array => ['profile' => $profile, 'id' => null], $profiles);
    }

    /** Whether an administrator has confirmed that everyone in the photos is a verified adult, read afresh. */
    private static function adultsConfirmed(): bool
    {
        return app(StudioVerifiedAdults::class)->confirmed();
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
