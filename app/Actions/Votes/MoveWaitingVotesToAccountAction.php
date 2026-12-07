<?php

namespace App\Actions\Votes;

use App\Models\Concerns\LocksActorForWrite;
use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Votes\WaitingVoter;
use App\Support\Votes\WaitingVoters;
use Illuminate\Support\Facades\DB;

/**
 * A guest's waiting votes become an unconfirmed account's when they sign up
 * or sign in from that browser (docs/architecture/guest-votes.md): they then
 * wait for the account to be confirmed, wherever that happens. Where the
 * account has a vote waiting for the same post or question already, the
 * later of the two stays.
 */
final class MoveWaitingVotesToAccountAction
{
    use LocksActorForWrite;

    /** @return int the votes the account has waiting now that were the browser's */
    public function handle(User $user, string $browserHash): int
    {
        $account = WaitingVoter::ownerOfAccount((int) $user->id);
        $browser = WaitingVoter::ownerOfBrowser($browserHash);

        return DB::transaction(function () use ($user, $account, $browser): int {
            // The account's row first, as every write about an account locks it: one confirmed, claimed or removed
            // meanwhile takes nothing over.
            $locked = $this->lockActor($user);

            if ($locked === null || ! WaitingVoters::accountWaits($locked)) {
                return 0;
            }

            $moved = 0;
            $guests = WaitingVote::query()->where('owner', $browser)->orderBy('id')->lockForUpdate()->get();

            foreach ($guests as $vote) {
                $theirs = WaitingVote::query()
                    ->where('owner', $account)
                    ->where('post_id', $vote->post_id)
                    ->where('target', $vote->target)
                    ->lockForUpdate()
                    ->first();

                // The later of the two stays; cast in the same second, the later written.
                if ($theirs !== null && $theirs->updated_at !== null && $vote->updated_at !== null
                    && ($theirs->updated_at->greaterThan($vote->updated_at) || ($theirs->updated_at->equalTo($vote->updated_at) && $theirs->id > $vote->id))) {
                    $vote->delete();

                    continue;
                }

                $theirs?->delete();
                // Waiting for the account from now — an account is kept a week from its sign-up, and so are its votes —
                // and still cast when it was: `updated_at` says which of two votes is the later.
                $vote->timestamps = false;
                $vote->forceFill(['owner' => $account, 'user_id' => $user->id, 'created_at' => now()])->save();
                $moved++;
            }

            return $moved;
        });
    }
}
