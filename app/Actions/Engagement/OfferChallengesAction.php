<?php

namespace App\Actions\Engagement;

use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Support\Engagement\ChallengeAudience;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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

    /**
     * A member entered in a challenge taking entries that is for them — shown it, or kept out — and none otherwise. The
     * challenge is read again under a shared lock while they are entered, so an administrator's save of what members
     * are entered on (SaveEngagementChallengeAction) and an entry never cross: one waits for the other.
     */
    private function enter(User $member, EngagementChallenge $challenge, CarbonImmutable $now): ?EngagementChallengeEntry
    {
        // A member it is not for — nothing kept of them, so asked on every page — is told so before anything is held: no
        // transaction, no lock on the challenge an administrator's save waits behind.
        if (! $challenge->takesEntries($now) || ! ChallengeAudience::includes($challenge, $member, $now)) {
            return null;
        }

        return DB::transaction(function () use ($member, $challenge, $now): ?EngagementChallengeEntry {
            // The member as they are now, held before the challenge as an account's cleanup takes them: an account
            // deleted meanwhile is entered in nothing again.
            $holder = User::query()->whereKey($member->id)->sharedLock()->first();
            $current = EngagementChallenge::query()->whereKey($challenge->id)->sharedLock()->first();

            if ($holder === null || $current === null || ! $current->takesEntries($now) || ! ChallengeAudience::includes($current, $holder, $now)) {
                return null;
            }

            // Entered once: a second page shown at the same moment finds it made.
            EngagementChallengeEntry::query()->insertOrIgnore([
                'challenge_id' => $current->id,
                'user_id' => $member->id,
                'group' => $current->keepsOut((int) $member->id) ? EngagementChallengeEntry::CONTROL : EngagementChallengeEntry::SHOWN,
                'seen_at' => $now->utc(),
                'prize' => EngagementChallengeEntry::NO_PRIZE,
                'created_at' => $now->utc(),
                'updated_at' => $now->utc(),
            ]);

            return EngagementChallengeEntry::query()->where('challenge_id', $current->id)->where('user_id', $member->id)->first();
        });
    }
}
