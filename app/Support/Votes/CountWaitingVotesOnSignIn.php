<?php

namespace App\Support\Votes;

use App\Actions\Votes\CountWaitingVotesAction;
use App\Actions\Votes\MoveWaitingVotesToAccountAction;
use App\Models\User;
use App\Support\Games\Play\GameVisitorResolver;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Throwable;

/**
 * The votes that waited for an account, when somebody signs up, signs in or
 * confirms their address (docs/architecture/guest-votes.md). An account that
 * may vote has them counted at once — its own and the browser's it came from
 * — and is told so on the next page; an account not confirmed yet takes the
 * browser's over, to wait for its confirmation. Whatever goes wrong here is
 * reported, never allowed to stop anybody signing in.
 */
final class CountWaitingVotesOnSignIn
{
    /** The session key of the message the next page shows, beside any other. */
    public const TOAST = 'waiting_votes_toast';

    public function __construct(
        private readonly Request $request,
        private readonly AuthManager $auth,
        private readonly GameVisitorResolver $visitors,
        private readonly CountWaitingVotesAction $count,
        private readonly MoveWaitingVotesToAccountAction $move,
    ) {}

    public function handle(Registered|Login|Verified $event): void
    {
        if (($event instanceof Login && $event->guard !== 'web') || ! $event->user instanceof User) {
            return;
        }

        $user = $event->user;

        try {
            // The browser counts only on its own sign-in: a link confirming an address may be opened anywhere.
            $signedIn = $this->auth->guard()->id();
            $theirs = $signedIn !== null && (string) $signedIn === (string) $user->getAuthIdentifier();
            $browser = $event instanceof Verified && ! $theirs ? null : $this->visitors->browserHash();

            if (! $user->canVote()) {
                if ($browser !== null && WaitingVoters::accountWaits($user)) {
                    $this->move->handle($user, $browser);
                }

                // Confirmed meanwhile — while the take-over waited for the account's lock — it may vote now: its
                // votes and the browser's count below, as for any account that may vote.
                $user = $user->fresh();

                if (! $user instanceof User || ! $user->canVote()) {
                    return;
                }
            }

            $counted = $this->count->handle($user, $browser);

            // Told on the next page of whoever signed in or confirmed: never an administrator who confirmed someone else.
            if ($theirs || ! $event instanceof Verified) {
                $this->flash($counted);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** What became of the votes, told on the next page of the account signed in in this request, if it is this one. */
    public function tell(User $user, WaitingVotesCounted $counted): void
    {
        $signedIn = $this->auth->guard()->id();

        if ($signedIn !== null && (string) $signedIn === (string) $user->getAuthIdentifier()) {
            $this->flash($counted);
        }
    }

    private function flash(WaitingVotesCounted $counted): void
    {
        $message = $counted->message();

        if ($message !== null && $this->request->hasSession()) {
            $this->request->session()->flash(self::TOAST, ['message' => $message, 'duration' => 7000]);
        }
    }
}
