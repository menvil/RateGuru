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
 *   on the post before it, with a move: agree and add, tease, push back,
 *   ask, or a word or two.
 * - A slot about her is hooked on one of the things the analysis says a
 *   visitor notices first, each used once before any repeats; one about
 *   the setting on a thing around her.
 * - Every new comment, and every reply to one, is in the post's language, so
 *   the thread reads as the post's own language's. Personas who write it come
 *   first; once none is left, a comment goes to another Persona, who writes
 *   it in the post's language all the same.
 * - Each carries up to two real comments of the library that do the same
 *   thing, when it has them.
 * - Comments on the post come minutes to hours after it, closer together
 *   at first; a reply after the comment it answers and the replies before
 *   it, with a live gap; none past the latest moment the plan's date leaves.
 *
 * While the library has no comment, the built-in profiles stand in
 * (StudioBuiltInProfiles), with no examples — and once it has nothing left
 * to draw but a second rating, they carry the thread on.
 *
 * For a post already published (boost()), the comments already under it are
 * part of the thread: a reply may answer one of them — in that comment's
 * language when the site knows it, given to a Persona who writes that one
 * first, or, once the comment has a reply of somebody else's, now and then
 * to the Persona that wrote it, answering in its own branch — and the
 * timeline places the new comments around them (StudioThreadTimeline).
 *
 * Content Studio's own media are always of verified adults, so a thread for
 * them draws the library as it is. For a member's post, whether everyone
 * shown is a verified adult is the administrator's answer for that request
 * (`$adults`); unless they checked it, no slot is horny, a proposal or about
 * her body: a neutral built-in profile stands in for each such sample, and
 * such a slot of a whole thread decided before is not written on again.
 */
final class StudioThreadPlanner
{
    /** How many of the library's comments a thread is drawn from. */
    public const POOL = 60;

    /** How many real comments a slot carries as examples. */
    public const EXAMPLES = 2;

    /**
     * How often a boost's reply in the branch of a comment already on the
     * post, once that comment has a reply of somebody else's, goes to the
     * Persona that wrote it, when it may answer there.
     */
    public const OWN_BRANCH_SHARE = 0.5;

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
        // A whole thread of a publication: Content Studio's own media, always of verified adults.
        $thread = $this->drafted($language, $analysis, $count, $mood, $leftOut, [], adults: true);

        return ['mood' => $thread['mood'], 'slots' => $this->timed($thread['slots'], $latestOffset)];
    }

    /**
     * A whole thread of up to `$count` new comments for a post already
     * published, written beside the comments already under it (a boost's):
     * a reply slot may answer one of those comments on the post as well as
     * a new one — one posted too late for a reply to fit before the latest
     * moment is never answered — in that comment's language when it is
     * known. No Persona that already commented on the post, nor the post's
     * author, is given one — but a reply under a comment on the post that
     * has a reply of somebody else's, already there or of the thread before
     * it, may go to the Persona that wrote that comment, answering in its own
     * branch (`$ownBranch`, OWN_BRANCH_SHARE of the time), once in the thread
     * and never as a comment on the post. The site has two levels, so it is a
     * reply to that same comment, coming after the replies before it in the
     * branch. When each comes is the timeline's (StudioThreadTimeline), in
     * seconds after the start, around the comments already there, which
     * never move.
     *
     * @param  list<int>  $leftOut  Personas that write none of it: the post's author, and those who already commented on it
     * @param  bool  $adults  whether everyone shown is a verified adult: always for Content Studio's own post; for a member's post, the administrator's answer for this request
     * @param  list<int>  $ownBranch  Personas left out that may still answer in the branch of a comment on the post they wrote (StudioBoostThread::personasAnsweringInOwnBranch())
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    public function boost(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, StudioBoostThread $posted, CarbonImmutable $start, int $latestOffset, bool $adults, array $ownBranch = []): array
    {
        $latest = $start->addSeconds(max(0, $latestOffset - StudioThreadTimeline::REPLY_GAP[1] - StudioThreadTimeline::PERSONA_GAP));
        $parents = array_map(
            fn (array $comment): array => [
                'key' => $comment['alias'],
                'language' => self::knownLanguage($comment['language']) ?? $language,
                // Its writer, when it may answer in its own branch, and whether somebody else answered it already.
                'writer' => in_array($comment['user_id'], $ownBranch, true) ? $comment['user_id'] : null,
                'answered' => array_filter($posted->comments, fn (array $reply): bool => $reply['parent_id'] === $comment['id'] && $reply['user_id'] !== $comment['user_id']) !== [],
            ],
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
     * @param  list<array{key: string, language: string, writer?: int|null, answered?: bool}>  $posted  comments already under the post a reply may answer: `writer` the Persona that wrote it when it may answer in its own branch, `answered` whether somebody else replied to it already
     * @param  bool  $adults  whether everyone shown is a verified adult
     * @return array{mood: StudioThreadMood, slots: list<StudioThreadSlot>}
     */
    private function drafted(string $language, StudioImageDescription $analysis, int $count, ?StudioThreadMood $mood, array $leftOut, array $posted, bool $adults): array
    {
        $mood ??= $this->random->pick(StudioThreadMood::cases()) ?? StudioThreadMood::Mixed;
        $picker = new StudioPersonaPicker($this->personas, $this->random);
        $pool = $this->pool($language, $count, $adults);
        $withBuiltIn = false;
        $remaining = $pool;
        $hooks = new StudioHooks($analysis->aboutHer(), $this->random);
        $taken = $leftOut;
        $given = [];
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
            // The post's language — the thread's own comments are all in it — or that of a comment already under the post.
            $slotLanguage = $parent['language'] ?? $language;
            $writer = $parent['writer'] ?? null;
            // In the branch of a comment already on the post that somebody else answered — already, or earlier in the
            // thread, so it comes after that reply — now and then its own writer answers, once in the thread.
            $persona = $writer !== null && ! in_array($writer, $given, true)
                && (($parent['answered'] ?? false) || array_filter($slots, fn (StudioThreadSlot $slot): bool => $slot->replyTo === $parent['key'] && $slot->personaUserId !== $writer) !== [])
                && $this->random->chance(self::OWN_BRANCH_SHARE)
                ? $picker->active($writer)
                : null;
            $persona ??= $picker->pick($slotLanguage, $taken, $language);

            if ($persona === null) {
                break;
            }

            $slots[] = $this->slot(
                key: 'c'.(count($slots) + 1),
                // A reply drawn before there is a comment to answer is a comment on the post.
                profile: $parent === null ? $profile->onThePost() : $profile,
                language: $slotLanguage,
                parent: null,
                persona: $persona,
                hooks: $hooks,
                analysis: $analysis,
                pool: $pool,
                replyTo: $parent['key'] ?? null,
            );
            $taken[] = $persona->userId;
            $given[] = $persona->userId;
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
     * comments or replies as it is one. Either is in the post's language, as
     * a new comment would be — whatever language the slot was decided in, and
     * whatever its Persona writes — or, answering a comment already under a
     * boost's post, in that comment's when the site knows it.
     *
     * @param  string|null  $replyTo  the comment it answers, as the thread names it (`existing_2`)
     * @param  bool  $adults  whether everyone shown is a verified adult: always for Content Studio's own media; for a member's post, the answer its tree was written with
     * @param  string|null  $answeredLanguage  the language a comment already under a boost's post it answers was read as, when it was
     */
    public function again(int $planId, string $language, StudioImageDescription $analysis, int $personaUserId, ?string $replyTo, int $offsetSeconds, bool $adults, ?string $answeredLanguage = null): StudioThreadSlot
    {
        $last = StudioPlanDiscussionGeneration::lastTreeTakenIn($planId);
        $slots = StudioThreadSlot::listFrom($last?->parameters['slots'] ?? null) ?? [];
        $isReply = $replyTo !== null;

        $account = User::query()->with('personaProfile')->find($personaUserId);
        $persona = $account !== null ? StudioDiscussionPersona::of($account) : null;

        // A comment already under the post is answered in its own language, when the site knows it; anything else is in the post's.
        $slotLanguage = ($isReply ? self::knownLanguage($answeredLanguage) : null) ?? $language;

        foreach ($slots as $slot) {
            if ($slot->personaUserId !== $personaUserId || $slot->isReply() !== $isReply) {
                continue;
            }

            // A slot decided for verified adults is not written on for a request that has not confirmed them.
            if (! $adults && StudioSlotProfile::labelsNeedVerifiedAdults($slot->intents, $slot->abouts)) {
                break;
            }

            $emojiOnly = $slot->emojiOnly && ! self::typesNoEmoji($persona);
            $wordsInstead = $slot->emojiOnly && ! $emojiOnly;
            $intents = $wordsInstead ? self::withoutEmojiOnly($slot->intents) : $slot->intents;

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

        return $this->slot(
            key: 'c1',
            profile: $isReply ? $profile : $profile->onThePost(),
            language: $slotLanguage,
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
     * library has none. For a request not confirmed to show verified adults
     * — a member's post no administrator checked — each that is horny, a
     * proposal or about her body (StudioSlotProfile::needsVerifiedAdults())
     * is replaced by a neutral built-in profile of its kind, so neither it
     * nor its text as an example reaches the model.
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
     * for a request not confirmed to show verified adults.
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
