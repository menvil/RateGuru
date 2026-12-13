<?php

namespace App\Actions\Engagement;

use App\Exceptions\Engagement\CannotJoinChallengeException;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Support\Engagement\ChallengeAudience;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A member joins a challenge (docs/architecture/engagement.md, "Challenges"),
 * its rules accepted and their age said: while it takes entries, it is for
 * them and they were shown it, and a seat is left — its prizes, and as many
 * more as it is overbooked by, counting those doing its tasks and those who
 * did them — and a prize. They are due its days from now.
 */
final class JoinChallengeAction
{
    public function __construct(private readonly OfferChallengesAction $offers) {}

    /** @throws CannotJoinChallengeException */
    public function handle(User $member, EngagementChallenge $challenge, bool $accepted, CarbonImmutable $now): EngagementChallengeEntry
    {
        if (! $accepted) {
            throw CannotJoinChallengeException::rulesNotAccepted();
        }

        // A member still — address confirmed, not staff, not deleted — whenever they were first shown it.
        if (! ChallengeAudience::member($member)) {
            throw CannotJoinChallengeException::notForThem();
        }

        // Entered before anything is decided — shown it, or kept out in its control group — so a refusal keeps that.
        $found = $this->offers->entryFor($member, $challenge, $now);

        return DB::transaction(function () use ($challenge, $now, $found): EngagementChallengeEntry {
            // The challenge held while its seats are counted: two members joining at once never take its last seat both.
            $current = EngagementChallenge::query()->whereKey($challenge->id)->lockForUpdate()->first();

            if ($current === null || ! $current->takesEntries($now)) {
                throw CannotJoinChallengeException::closed();
            }

            $entry = $found === null ? null : EngagementChallengeEntry::query()->whereKey($found->id)->lockForUpdate()->first();

            if ($entry === null || $entry->group !== EngagementChallengeEntry::SHOWN) {
                throw CannotJoinChallengeException::notForThem();
            }

            if ($entry->joined_at !== null) {
                throw CannotJoinChallengeException::joinedAlready();
            }

            $seats = $current->seats();

            if ($seats !== null) {
                $entries = fn () => EngagementChallengeEntry::query()->where('challenge_id', $current->id);

                if ($entries()->seated()->count() >= $seats || $entries()->whereIn('prize', EngagementChallengeEntry::CLAIMED)->count() >= $current->prizes) {
                    throw CannotJoinChallengeException::full();
                }
            }

            $entry->forceFill(['joined_at' => $now->utc(), 'consented_at' => $now->utc(), 'due_at' => $now->addDays($current->days)->utc()])->save();

            return $entry->setRelation('challenge', $current);
        });
    }
}
