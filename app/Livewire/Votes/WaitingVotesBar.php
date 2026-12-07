<?php

namespace App\Livewire\Votes;

use App\Enums\AuthModalMode;
use App\Enums\AuthTrigger;
use App\Livewire\Concerns\OpensAuthModal;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Media\PostImagePresenter;
use App\Support\Votes\WaitingVoters;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The bar at the bottom of the page that counts the votes waiting for an
 * account (docs/architecture/guest-votes.md): a guest's, which signing in
 * counts — pressed, it opens the sign-in dialog with the votes above it — or
 * an unconfirmed account's, which wait for its address. It comes up from the
 * bottom with the first vote, and says itself what a message would. It hears
 * every vote that starts waiting: at the numbers Settings → Guest votes names
 * the dialog opens by itself, once each a session. While it shows, the page's
 * messages rise above it (`--rg-toast-bottom`).
 */
final class WaitingVotesBar extends Component
{
    use OpensAuthModal;

    /** Dispatched by a voting component when a vote starts waiting, or is taken back. */
    public const CAST = 'waiting-vote-cast';

    /** The numbers of waiting votes the dialog opened at by itself this session. */
    private const OPENED = 'waiting_votes.opened';

    #[On(self::CAST)]
    public function voted(WaitingVoters $voters, WaitingVotesQuery $waiting): void
    {
        $voter = $voters->current(auth()->user());

        if ($voter === null || ! $voter->isGuest()) {
            return;
        }

        $count = $waiting->count($voter->owner);
        $opened = session()->get(self::OPENED, []);

        if ($voters->settings()->opensAt($count) && ! in_array($count, $opened, true)) {
            session()->put(self::OPENED, [...$opened, $count]);
            $this->askGuestToAuthenticate(AuthTrigger::WaitingVotes);
        }
    }

    public function render(WaitingVoters $voters, WaitingVotesQuery $waiting, PostImagePresenter $images): View
    {
        $user = auth()->user();
        $voter = $voters->current($user);
        $count = $voter === null ? 0 : $waiting->count($voter->owner);
        $thumbnails = [];

        if ($voter !== null && $count > 0) {
            $thumbnails = $waiting->latest($voter->owner, 3)
                ->map(fn ($vote): ?string => $vote->post === null ? null : $images->thumbnailUrl($vote->post))
                ->reverse()
                ->values()
                ->all();
        }

        return view('livewire.votes.waiting-votes-bar', [
            'count' => $count,
            // Sign-up instead of sign-in for a browser no account has used, when the project offers it.
            'mode' => $user === null && $count > 0 ? $this->guestAuthMode()->value : AuthModalMode::Login->value,
            'confirming' => $user !== null,
            'email' => (string) $user?->email,
            'thumbnails' => $thumbnails,
        ]);
    }
}
