<?php

namespace App\Support\StudioAi;

use App\Enums\PersonaActivity;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;

/**
 * Gives a thread's comments their Personas, in code: for a comment in a
 * language, an active Persona — never a deleted, limited or banned one —
 * that writes it, in the language's tiers as every Studio draw takes them
 * (PersonasQuery::activeCohort()): one whose own — first-listed — language
 * it is, then one that writes it besides only once none of those is left;
 * within a tier a regular three times as often as one who turns up now and
 * then; and none the thread has given a comment already. When nobody left
 * writes the language, any active Persona the thread has not had yet, whose
 * comment is in that language all the same (StudioThreadPlanner): the
 * language is the post's, never the Persona's. A boost's reply to a comment
 * in another language than the post's tries the post language's tiers, in
 * the same order, before anyone else.
 *
 * One picker for one thread: what it read of a language it keeps.
 */
final class StudioPersonaPicker
{
    /** How much more often a regular is picked than one who turns up now and then. */
    public const REGULAR_WEIGHT = 3;

    /** @var array<string, list<StudioDiscussionPersona>> */
    private array $writers = [];

    /** @var list<StudioDiscussionPersona>|null */
    private ?array $anyone = null;

    /** @var array<int, StudioDiscussionPersona|null> */
    private array $byId = [];

    public function __construct(
        private readonly PersonasQuery $personas,
        private readonly StudioRandom $random,
    ) {}

    /**
     * A Persona for a comment in this language, none of those taken; none
     * when there is no active Persona left at all. A reply to a comment
     * already under a boost's post, in that comment's language, falls back on
     * the writers of the post's language (`$postLanguage`) before anyone
     * else, so the thread stays the post cohort's.
     *
     * @param  list<int>  $taken  the Personas the thread has given comments, and any it must leave out
     */
    public function pick(string $language, array $taken, ?string $postLanguage = null): ?StudioDiscussionPersona
    {
        $free = fn (array $personas): array => array_values(array_filter(
            $personas,
            fn (StudioDiscussionPersona $persona): bool => ! in_array($persona->userId, $taken, true),
        ));
        $writersOf = function (string $language) use ($free): array {
            $writers = $free($this->writers[$language] ??= $this->read($language));
            $own = array_values(array_filter($writers, fn (StudioDiscussionPersona $persona): bool => $persona->isOwn($language)));

            return $own !== [] ? $own : $writers;
        };

        $pool = $writersOf($language);

        if ($pool === [] && $postLanguage !== null && $postLanguage !== $language) {
            $pool = $writersOf($postLanguage);
        }

        if ($pool === []) {
            $pool = $free($this->anyone ??= $this->read(null));
        }

        $index = $this->random->weightedIndex(array_map(
            fn (StudioDiscussionPersona $persona): int => $persona->activity === PersonaActivity::Regular ? self::REGULAR_WEIGHT : 1,
            $pool,
        ));

        return $index !== null ? $pool[$index] : null;
    }

    /**
     * This Persona, while it is an active one — a boost's reply in the branch
     * of the comment on the post it wrote itself; none for one deleted,
     * limited or banned since, or no Persona at all. Read by its id, with its
     * profile, once for the thread: never looked for among the few drawn at
     * random that a comment falls back on, which may well leave it out.
     */
    public function active(int $userId): ?StudioDiscussionPersona
    {
        if (! array_key_exists($userId, $this->byId)) {
            $persona = $this->personas->active($userId)?->loadMissing('personaProfile');
            $this->byId[$userId] = $persona !== null ? StudioDiscussionPersona::of($persona) : null;
        }

        return $this->byId[$userId];
    }

    /**
     * The active Personas that write a language — or any, when none is
     * given — in the order of their ids, so the draw is the generation's
     * alone and a seeded one repeats.
     *
     * @return list<StudioDiscussionPersona>
     */
    private function read(?string $language): array
    {
        $personas = array_values($this->personas->activeWriting($language)
            ->map(fn (User $persona): StudioDiscussionPersona => StudioDiscussionPersona::of($persona))
            ->all());

        usort($personas, fn (StudioDiscussionPersona $a, StudioDiscussionPersona $b): int => $a->userId <=> $b->userId);

        return $personas;
    }
}
