<?php

namespace App\Actions\Engagement;

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Support\Engagement\ChallengeAudience;
use Carbon\CarbonImmutable;

/**
 * The challenges a member is shown (docs/architecture/engagement.md,
 * "Challenges"): those taking entries that are for them. The first time one
 * is, the member is entered as shown it — or kept out, in its control group,
 * the same answer from then on — so a challenge is measured against the
 * members it was for who never saw it.
 */
final class OfferChallengesAction
{
    /** @return list<EngagementChallengeEntry> the member's entries of the challenges they are shown, each with its challenge */
    public function handle(User $member, CarbonImmutable $now): array
    {
        if (! ChallengeAudience::member($member)) {
            return [];
        }

        $challenges = EngagementChallenge::query()->takingEntries($now)->orderBy('opens_at')->orderBy('id')->get();
        // The member's entries of them in one read: a page shown asks again for none it has.
        $entries = $challenges->isEmpty() ? collect() : EngagementChallengeEntry::query()->where('user_id', $member->id)
            ->whereIn('challenge_id', $challenges->modelKeys())->get()->keyBy('challenge_id');
        $shown = [];

        foreach ($challenges as $challenge) {
            $entry = $entries->get($challenge->id) ?? $this->enter($member, $challenge, $now);

            if ($entry?->group === EngagementChallengeEntry::SHOWN) {
                $shown[] = $entry->setRelation('challenge', $challenge);
            }
        }

        return $shown;
    }

    /** The member's entry of a challenge: the one there is, or one made now while it takes entries and is for them. */
    public function entryFor(User $member, EngagementChallenge $challenge, CarbonImmutable $now): ?EngagementChallengeEntry
    {
        return EngagementChallengeEntry::query()->where('challenge_id', $challenge->id)->where('user_id', $member->id)->first()
            ?? $this->enter($member, $challenge, $now);
    }

    /** A member entered in a challenge taking entries that is for them — shown it, or kept out — and none otherwise. */
    private function enter(User $member, EngagementChallenge $challenge, CarbonImmutable $now): ?EngagementChallengeEntry
    {
        if (! $challenge->takesEntries($now) || ! ChallengeAudience::includes($challenge, $member, $now)) {
            return null;
        }

        // Entered once: a second page shown at the same moment finds it made.
        EngagementChallengeEntry::query()->insertOrIgnore([
            'challenge_id' => $challenge->id,
            'user_id' => $member->id,
            'group' => $challenge->keepsOut((int) $member->id) ? EngagementChallengeEntry::CONTROL : EngagementChallengeEntry::SHOWN,
            'seen_at' => $now->utc(),
            'prize' => EngagementChallengeEntry::NO_PRIZE,
            'created_at' => $now->utc(),
            'updated_at' => $now->utc(),
        ]);

        return EngagementChallengeEntry::query()->where('challenge_id', $challenge->id)->where('user_id', $member->id)->first();
    }
}
