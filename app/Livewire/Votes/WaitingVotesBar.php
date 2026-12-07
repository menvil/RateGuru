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
 * an unconfirmed account's, which wait for its address. It hears every vote
 * that starts waiting: the first one is acknowledged once a session, and at
 * the numbers Settings → Guest votes names the dialog opens by itself, once
 * each a session.
 */
final class WaitingVotesBar extends Component
{
    use OpensAuthModal;

    /** Dispatched by a voting component when a vote starts waiting, or is taken back. */
    public const CAST = 'waiting-vote-cast';

    /** The session's record of what it was told already: the first vote, and the numbers the dialog opened at. */
    private const SEEN = 'waiting_votes.seen';

    #[On(self::CAST)]
    public function voted(WaitingVoters $voters, WaitingVotesQuery $waiting): void
    {
        $voter = $voters->current(auth()->user());

        if ($voter === null) {
            return;
        }

        $count = $waiting->count($voter->owner);
        $seen = session()->get(self::SEEN, ['first' => false, 'opened' => []]);

        if ($count > 0 && ! $seen['first'] && $voter->isGuest()) {
            $seen['first'] = true;
            $this->dispatch('toast', message: __('ui.waiting_votes.first_vote'), duration: 6000);
        }

        if ($voter->isGuest() && $voters->settings()->opensAt($count) && ! in_array($count, $seen['opened'], true)) {
            $seen['opened'][] = $count;
            $this->openAuthModal(AuthModalMode::Login, AuthTrigger::WaitingVotes);
        }

        session()->put(self::SEEN, $seen);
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
            'confirming' => $user !== null,
            'email' => (string) $user?->email,
            'thumbnails' => $thumbnails,
        ]);
    }
}
