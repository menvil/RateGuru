<?php

namespace App\Support\Votes;

use App\Models\User;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Http\Request;

/**
 * Who votes on this request and has their vote wait, while Settings → Guest
 * votes is on: a guest, or an account whose address is not confirmed yet and
 * that may otherwise vote. A member whose votes count, an account not allowed
 * to vote, or anybody at all while guest votes are off, has none.
 */
final class WaitingVoters
{
    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly GameVisitorResolver $visitors,
        private readonly Request $request,
    ) {}

    public function enabled(): bool
    {
        return $this->settings->current()->guestVotes()->enabled;
    }

    public function settings(): GuestVoteSettings
    {
        return $this->settings->current()->guestVotes();
    }

    /**
     * Whether this viewer's votes wait instead of counting: a guest, or an account that may vote once it is
     * confirmed, while guest votes are on.
     */
    public function waits(?User $viewer): bool
    {
        // The account first: a member whose votes count never needs the settings read.
        return ($viewer === null || self::accountWaits($viewer)) && $this->enabled();
    }

    /**
     * The voter whose votes wait, for reading them: null when this viewer's votes do not wait, or for a guest
     * whose browser has no visitor cookie yet — no vote of theirs can be waiting.
     */
    public function current(?User $viewer): ?WaitingVoter
    {
        if (! $this->waits($viewer)) {
            return null;
        }

        if ($viewer !== null) {
            return WaitingVoter::account($viewer, $this->visitors->browserHash() ?? '');
        }

        $browser = $this->visitors->browserHash();

        return $browser === null ? null : WaitingVoter::guest($browser);
    }

    /**
     * The voter whose vote is about to wait, giving a guest's browser its visitor cookie when it has none:
     * null when this viewer's votes do not wait.
     */
    public function casting(?User $viewer): ?WaitingVoter
    {
        if (! $this->waits($viewer)) {
            return null;
        }

        $browser = $this->visitors->ensureBrowserHash();

        return $viewer === null ? WaitingVoter::guest($browser, $this->request->ip()) : WaitingVoter::account($viewer, $browser);
    }

    /**
     * Whether an account's votes would wait: it may vote, all but its address confirmed — never confirmed at all.
     * A member who changed their address and has not confirmed the new one keeps the votes they cast, and votes
     * again once it is confirmed, as before.
     */
    public static function accountWaits(User $user): bool
    {
        return ($user->status?->canVote() ?? false) && ! $user->hasConfirmedIdentity() && $user->email_first_verified_at === null;
    }
}
