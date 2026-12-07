<?php

namespace App\Actions\Votes;

use App\Models\User;
use App\Models\WaitingVote;
use App\Support\Votes\WaitingVoter;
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
    /** @return int the votes the account has waiting now that were the browser's */
    public function handle(User $user, string $browserHash): int
    {
        $account = WaitingVoter::ownerOfAccount((int) $user->id);
        $browser = WaitingVoter::ownerOfBrowser($browserHash);

        return DB::transaction(function () use ($user, $account, $browser): int {
            $moved = 0;
            $guests = WaitingVote::query()->where('owner', $browser)->orderBy('id')->lockForUpdate()->get();

            foreach ($guests as $vote) {
                $theirs = WaitingVote::query()
                    ->where('owner', $account)
                    ->where('post_id', $vote->post_id)
                    ->where('target', $vote->target)
                    ->lockForUpdate()
                    ->first();

                if ($theirs !== null && $theirs->updated_at !== null && $vote->updated_at !== null && $theirs->updated_at->greaterThan($vote->updated_at)) {
                    $vote->delete();

                    continue;
                }

                $theirs?->delete();
                // Waiting for the account from now: an account is kept a week from its sign-up, and so are its votes.
                $vote->forceFill(['owner' => $account, 'user_id' => $user->id, 'created_at' => now()])->save();
                $moved++;
            }

            return $moved;
        });
    }
}
