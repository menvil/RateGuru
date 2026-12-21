<?php

namespace App\Livewire\Voting;

use App\Enums\VoteType;
use App\Livewire\Concerns\AnswersRatingQuestions;
use App\Livewire\Concerns\CastsPostVotes;
use App\Livewire\Concerns\CreditsGameSiteActivity;
use App\Livewire\Concerns\OpensAuthModal;
use App\Models\Post;
use App\Support\Feed\PostCardViewerState;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Rating\ViewerRatingScales;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Async;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * A list's one voting for its post cards: a card's arrows and its rating questions are drawn with the card, and
 * hand their votes here with their post (docs/architecture/performance.md, "One voting per list"), so a list of
 * cards carries no voting component per card. It keeps nothing between requests: each call answers with the card's
 * part drawn anew, which the card puts in place of its own. Votes are cast as the post page's own buttons cast them
 * (CastsPostVotes, AnswersRatingQuestions), and the post's other copies — the open panel — hear them by the same
 * events.
 *
 * Its votes and answers queue on it, one request after another, as Livewire sends a component's calls: a guest's
 * first vote gives the browser its visitor cookie, the owner its waiting votes are kept under
 * (docs/architecture/guest-votes.md), and the next carries it. Two first votes sent side by side would each be given
 * an owner of its own, and one of them lost to the browser. Drawing a part anew casts nothing, and runs beside them
 * (Async).
 */
final class CardVoting extends Component
{
    use AnswersRatingQuestions, CastsPostVotes, CreditsGameSiteActivity, OpensAuthModal;

    /** A card's vote on its post: its arrows drawn anew, as the vote left them. */
    #[Renderless]
    public function vote(int $postId, string $type): string
    {
        $voteType = VoteType::tryFrom($type);

        // Refused or not, what the card shows is the arrows as they are now; a message goes to the card's own
        // line by `post-vote-error`, as the arrows beside a card never showed one themselves.
        if ($voteType !== null) {
            $this->castPostVote($postId, $this->publishedPost($postId), $voteType);
        }

        return $this->arrows($postId);
    }

    /** A card's answer to one of its post's questions: the question drawn anew, with what came of the answer. */
    #[Renderless]
    public function answer(int $postId, string $groupKey, int $optionId): string
    {
        // A post no longer published is refused, and its question drawn bare under the message: none of
        // the answers it had, nothing to press.
        $post = $this->publishedPost($postId);
        $error = $this->answerRatingQuestion($postId, $post, $groupKey, $optionId) ?? '';

        return $this->drawQuestion($postId, $post, $groupKey, $error, shown: $post !== null || $error !== '');
    }

    /** A card's arrows as they are now: for a vote on its post elsewhere, the open panel's. */
    #[Async]
    #[Renderless]
    public function arrows(int $postId): string
    {
        $post = $this->publishedPost($postId);
        $viewer = $post === null ? null : app(PostCardViewerState::class)->votesFor(new Collection([$post]), auth()->user())[$post->id];

        return view('livewire.voting.partials.card-arrows', [
            'postId' => $postId,
            'available' => $post !== null,
            'upvotes' => (int) $post?->upvotes_count,
            'downvotes' => (int) $post?->downvotes_count,
            'currentVote' => $viewer['vote'] ?? null,
            'canVote' => $viewer['canVote'] ?? false,
            'waiting' => $viewer['waiting'] ?? false,
        ])->render();
    }

    /** One of a card's questions as it is now: for an answer to it elsewhere, the open panel's. */
    #[Async]
    #[Renderless]
    public function question(int $postId, string $groupKey): string
    {
        // As the question's own component reads its post again on an answer elsewhere: while it is published.
        $post = $this->publishedPost($postId);

        return $this->drawQuestion($postId, $post, $groupKey, '', shown: $post !== null);
    }

    public function render(): string
    {
        return <<<'HTML'
            <div hidden data-testid="card-voting"></div>
            HTML;
    }

    /** @param  bool  $shown  whether the question is drawn at all: for its post, or for the message why not */
    private function drawQuestion(int $postId, ?Post $post, string $groupKey, string $error, bool $shown): string
    {
        $group = app(RatingConfigurationManager::class)->activeGroupByKey($groupKey);
        $user = auth()->user();
        $state = $post === null || $group === null ? [] : app(RatingVotingStateLoader::class)->forPosts(new Collection([$post]), $user, new Collection([$group]))[$post->id][$group->key];

        return view('livewire.voting.partials.card-question', [
            'postId' => $postId,
            'drawn' => $shown,
            'ownPost' => $post !== null && $user !== null && (int) $post->user_id === (int) $user->id,
            'group' => $group,
            'groupKey' => $groupKey,
            'selectedOptionId' => $state['selected_option_id'] ?? null,
            'waiting' => $state['waiting'] ?? false,
            'canVote' => $post !== null && app(PostCardViewerState::class)->mayVote($post, $user),
            'distribution' => $state['distribution'] ?? [],
            // The viewer's buttons even where the post is gone and the question is drawn bare.
            'options' => $state['options'] ?? ($group === null ? null : app(ViewerRatingScales::class)->buttonsOf($group, $user)),
            'reading' => $state['reading'] ?? [],
            'scale' => $state['scale'] ?? null,
            'error' => $error,
        ])->render();
    }

    private function publishedPost(int $postId): ?Post
    {
        return Post::query()->published()->find($postId);
    }
}
