<?php

namespace App\Livewire\Votes;

use App\Models\RatingOption;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Media\PostImagePresenter;
use App\Support\Votes\WaitingVoters;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The votes a guest has waiting, at the top of the sign-in dialog
 * (docs/architecture/guest-votes.md): the latest of them, how often they agree
 * with most voters, and how long this device keeps them. Drawn with the page,
 * hidden in the dialog, so the dialog opens with them already in place — a
 * list arriving after it would push the form down under the person's finger —
 * and read again whenever a vote starts waiting or is taken back. Only the
 * count is read while none waits.
 */
final class WaitingVotesSummary extends Component
{
    /** The latest votes listed; the rest are counted. */
    private const LISTED = 3;

    #[On(WaitingVotesBar::CAST)]
    public function refresh(): void
    {
        // Rendering again is all it takes.
    }

    public function render(WaitingVoters $voters, WaitingVotesQuery $waiting, PostImagePresenter $images): View
    {
        $voter = $voters->current(auth()->user());
        $count = $voter === null ? 0 : $waiting->count($voter->owner);

        if ($voter === null || $count === 0) {
            return view('livewire.votes.waiting-votes-summary', ['count' => 0]);
        }

        $settings = $voters->settings();
        $latest = $waiting->latest($voter->owner, self::LISTED);
        $options = RatingOption::query()->with('group')->whereKey($latest->pluck('rating_option_id')->filter()->values()->all())->get()->keyBy('id');

        return view('livewire.votes.waiting-votes-summary', [
            'count' => $count,
            'taste' => $settings->tasteMatch ? $waiting->tasteMatch($voter->owner) : null,
            'keepDays' => $settings->keepDays,
            'votes' => $latest->map(fn ($vote): array => [
                'title' => (string) $vote->post?->title,
                'thumbnail' => $vote->post === null ? null : $images->thumbnailUrl($vote->post),
                'up' => $vote->isPostVote() ? $vote->vote_type?->value === 'up' : null,
                // The question and the answer, each reading its own way.
                'answer' => $vote->isPostVote() ? null : (function () use ($options, $vote): ?array {
                    $option = $options->get($vote->rating_option_id);

                    return $option === null ? null : ['group' => (string) $option->group?->translatedLabel(), 'option' => $option->translatedLabel()];
                })(),
            ])->all(),
        ]);
    }
}
