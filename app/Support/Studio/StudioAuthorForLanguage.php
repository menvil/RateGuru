<?php

namespace App\Support\Studio;

use App\Enums\StudioActionType;
use App\Models\StudioPlanVote;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;

/**
 * Who a publication plan's author is to be once its post is given another
 * language (docs/architecture/studio-personas.md, "How a Persona is used"):
 * the editor asks when the language changes and shows and says what it is
 * told (EditsStudioPlan::updatedPostLanguage()). It only reads.
 *
 * An author whose own — first-listed — language the new one is stays, and so
 * does one the administrator chose by hand on the page that writes it at
 * all. Any other gives way: to the plan's saved author when the language is
 * that one's own, so going back to a language restores the author; or else
 * to an active Persona whose own language it is, drawn at random, one that
 * writes it besides only once none of those is left — within each, one with
 * no vote saved on the post first, so the votes already prepared need not be
 * made again for an author among their voters. An author that writes the
 * language besides is never swapped for another that only writes it
 * besides, and with nobody writing it the author stays.
 */
final class StudioAuthorForLanguage
{
    public function __construct(
        private readonly PersonasQuery $personas,
    ) {}

    /**
     * The Persona to take the author's place, or none when the author stays.
     *
     * @param  bool  $chosenByHand  whether the administrator chose this author by hand on the page — never the saved one
     * @param  int|null  $savedAuthorId  the plan's author as saved, if it has one
     * @param  int|null  $planId  the plan whose post votes an author is better kept out of, once there is one
     */
    public function replacement(int $authorId, string $language, bool $chosenByHand, ?int $savedAuthorId, ?int $planId): ?User
    {
        $writes = $this->personas->writes($authorId, $language);

        if ($this->personas->writesAsOwn($authorId, $language) || ($writes && $chosenByHand)) {
            return null;
        }

        $id = $savedAuthorId !== null && $this->personas->writesAsOwn($savedAuthorId, $language)
            ? $savedAuthorId
            : $this->personas->randomActiveId($language, [$authorId], $this->postVoters($planId));

        // None whose own language it is left: an author that writes it besides is as good as any other who does.
        if ($id === null || ($writes && ! $this->personas->writesAsOwn($id, $language))) {
            return null;
        }

        return $this->personas->choosable($id);
    }

    /**
     * The Personas with a vote saved on the plan's post or its rating
     * questions: an author among them has its votes made again
     * (StudioPlanPostVotesEditor::followAuthor()).
     *
     * @return list<int>
     */
    private function postVoters(?int $planId): array
    {
        if ($planId === null) {
            return [];
        }

        return StudioPlanVote::query()
            ->where('studio_plan_id', $planId)
            ->whereIn('type', [StudioActionType::VotePost, StudioActionType::VoteRating])
            ->distinct()
            ->pluck('persona_user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
