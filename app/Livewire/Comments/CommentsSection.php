<?php

namespace App\Livewire\Comments;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Comments\DeleteCommentAction;
use App\Actions\Comments\HideCommentAction;
use App\Enums\CommentStatus;
use App\Enums\UserActivity;
use App\Enums\VoteType;
use App\Exceptions\Comments\CannotCommentException;
use App\Exceptions\Comments\CannotDeleteCommentException;
use App\Exceptions\Comments\CannotHideCommentException;
use App\Livewire\Concerns\CastsCommentVotes;
use App\Livewire\Concerns\OpensAuthModal;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\User;
use App\Queries\Comments\CommentListQuery;
use App\Services\Comments\CommentReplyService;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Mechanisms\ExtendBlade\ExtendBlade;

/** @property-read Collection<int, Comment> $comments */
final class CommentsSection extends Component
{
    use CastsCommentVotes, OpensAuthModal;

    /** Set once by the published post that mounts it, never by the client. */
    #[Locked]
    public int $postId;

    public bool $showHeader = true;

    /**
     * Moves only by loadMore(), a new sort and a link to a thread further down (revealComment()), never as the
     * client sets it.
     */
    #[Locked]
    public int $visibleCount = 5;

    public string $commentSort = 'top';

    /**
     * The threads shown whole, by their top-level comment: each grew so by its
     * own "Show more replies" (showAllReplies()); every other thread shows its
     * first few replies (CommentListQuery::FIRST_REPLIES).
     *
     * @var list<int>
     */
    #[Locked]
    public array $wholeThreads = [];

    /**
     * Replies shown wherever they fall in their thread: the viewer's own, just
     * posted, which would otherwise be past the first few of a long thread
     * and seem lost, and the one a link to the page points at
     * (revealComment()).
     *
     * @var list<int>
     */
    #[Locked]
    public array $keptReplies = [];

    /**
     * The most threads one section shows whole: as many as it lists at most.
     * Past it, the thread opened longest ago goes back to its first replies.
     */
    public const MOST_WHOLE_THREADS = CommentListQuery::MOST_ROOTS;

    /**
     * The most replies one section keeps shown wherever they fall. Past it,
     * the one kept longest ago goes back behind its thread's button.
     */
    public const MOST_KEPT_REPLIES = 50;

    /**
     * The one thread showAllReplies() draws alone, for this request only: the viewer's votes are read for its
     * replies, not for every comment on the page. Not part of the section's state.
     */
    private ?Comment $threadDrawnAlone = null;

    public ?int $replyingTo = null;

    public string $replyBody = '';

    /**
     * On every request, not only the first: a page drawn before comments were
     * switched off still has this section, and none of it — more comments, a
     * new order, a reply — goes on while they are off. Every page that draws
     * it does so only while they are on.
     */
    public function boot(): void
    {
        abort_unless(app(ProjectSettingsManager::class)->featureEnabled('show_comments'), 403);
    }

    /** @return Collection<int, Comment> */
    #[Computed]
    public function comments(): Collection
    {
        return app(CommentListQuery::class)->get(
            $this->postId,
            $this->commentSort,
            $this->visibleCount,
            ...$this->languageFirst(),
            wholeThreads: $this->wholeThreads,
            keptReplies: $this->keptReplies,
        );
    }

    /**
     * The viewer's language first while the feature is on (docs/architecture/language-ranking.md): the language and
     * the viewer the list puts first, as CommentListQuery takes them, or nothing.
     *
     * @return array{viewerLanguage: ?string, viewerId: ?int}
     */
    private function languageFirst(): array
    {
        $languageFirst = app(ProjectSettingsManager::class)->current()->languageRanking()->ranksComments();
        $viewerId = auth()->id();

        return [
            'viewerLanguage' => $languageFirst ? app()->getLocale() : null,
            'viewerId' => $languageFirst && $viewerId !== null ? (int) $viewerId : null,
        ];
    }

    #[Computed]
    public function totalComments(): int
    {
        return app(CommentListQuery::class)->countVisible($this->postId);
    }

    #[Computed]
    public function totalRenderableTopLevel(): int
    {
        // As many as the list can show: past the cap, "View more" would load nothing more.
        return min(app(CommentListQuery::class)->countRenderableTopLevel($this->postId), CommentListQuery::MOST_ROOTS);
    }

    /**
     * The viewer's vote on every comment the thread shows, the replies it has
     * loaded included, read once for all of them. A reply a thread has not
     * shown yet has its vote read once "Show more replies" loads it, with
     * that thread's alone.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function viewerVotes(): array
    {
        if (auth()->guest()) {
            return [];
        }

        $threads = $this->threadDrawnAlone !== null ? new Collection([$this->threadDrawnAlone]) : $this->comments;

        return $this->votesOn($threads->flatMap(fn (Comment $comment): array => [$comment->id, ...$comment->replies->modelKeys()])->all());
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, string> the viewer's votes on these comments, by comment
     */
    private function votesOn(array $ids): array
    {
        $user = auth()->user();

        if ($user === null) {
            return [];
        }

        return CommentVote::query()
            ->where('user_id', $user->id)
            ->whereIn('comment_id', $ids)
            ->pluck('type', 'comment_id')
            ->map(fn (VoteType|string $type): string => $type instanceof VoteType ? $type->value : $type)
            ->all();
    }

    /** @return array{score: int, vote: string|null, refused: bool} */
    public function votingStateFor(Comment $comment): array
    {
        return self::votingState($comment, $this->viewerVotes[$comment->id] ?? null);
    }

    /**
     * What a comment's vote buttons show (livewire.comments.partials.voting).
     *
     * @return array{score: int, vote: string|null, refused: bool}
     */
    private static function votingState(Comment $comment, ?string $vote): array
    {
        $user = auth()->user();

        return [
            'score' => (int) $comment->score,
            'vote' => $vote,
            // Where the policy refuses — one's own comment, or an account that has lost voting — the buttons are
            // off, as every vote would be refused. A guest's are on: pressing one asks them to sign in.
            'refused' => $user !== null && ! $user->can('vote', $comment),
        ];
    }

    /**
     * A vote on one of the post's comments: its buttons drawn anew, as the vote left them or with why it was
     * refused, for the section's script to put in place of the comment's own (resources/js/comment-threads.js).
     * The section is not drawn again: the answer carries one comment's buttons (docs/architecture/performance.md,
     * "One voting for a post's comments").
     */
    #[Renderless]
    public function voteOnComment(int $commentId, string $type): string
    {
        $comment = fn (): ?Comment => Comment::query()->where('post_id', $this->postId)->find($commentId);
        $voteType = VoteType::tryFrom($type);
        $error = $voteType === null ? '' : $this->castCommentVote($commentId, $comment(), $voteType);

        // Refused or not, the comment as it is now.
        $now = $comment();

        return $this->drawnAsTheSection(view('livewire.comments.partials.voting', [
            'commentId' => $commentId,
            'state' => $now === null ? null : self::votingState($now, $this->votesOn([$now->id])[$now->id] ?? null),
            'error' => $error,
        ]));
    }

    /**
     * How many of a thread's replies wait behind its "Show more replies":
     * all it has, counted with the thread, less those loaded.
     */
    public function repliesNotShown(Comment $comment): int
    {
        return max(0, (int) $comment->getAttribute('visible_replies_count') - $comment->replies->count());
    }

    /**
     * Where in a thread its "Show more replies" goes: before the first loaded
     * reply past the first few — a reply kept wherever it falls — and after
     * the last when there is none.
     */
    public function showMoreRepliesBefore(Comment $comment): ?int
    {
        $after = $comment->replies->first(fn (Comment $reply): bool => (int) $reply->getAttribute('reply_position') > CommentListQuery::FIRST_REPLIES);

        return $after?->id;
    }

    public function loadMore(): void
    {
        $this->visibleCount += 5;

        unset($this->comments);
    }

    /**
     * The rest of one thread, under its top-level comment: that thread's
     * replies alone, drawn as the section draws them, for the section's
     * script to put into the thread's list (resources/js/comment-threads.js).
     * The section is not drawn again, so the answer carries one thread, not
     * every one on the page; the thread stays whole (`wholeThreads`) when the
     * section is drawn again later. Empty for a thread the list cannot show.
     *
     * Read on its own, not with the page: comments posted or voted on since the
     * page was drawn move its threads, and the one whose button was pressed may
     * no longer be among the first the page lists — its button still answers.
     */
    #[Renderless]
    public function showAllReplies(int $commentId): string
    {
        $query = app(CommentListQuery::class);

        // Only a thread the list can show, no further down than the most it
        // lists: the list grows by what the page offers, not by any number a
        // client sends.
        $thread = $query->placeOf($this->postId, $commentId, $this->commentSort, ...$this->languageFirst()) !== null
            ? $query->wholeThread($this->postId, $commentId)
            : null;

        if ($thread === null) {
            return '';
        }

        if (! in_array($commentId, $this->wholeThreads, true)) {
            $this->wholeThreads = self::latest([...$this->wholeThreads, $commentId], self::MOST_WHOLE_THREADS);
        }

        $this->threadDrawnAlone = $thread;
        unset($this->viewerVotes);

        return $this->drawnAsTheSection(view('livewire.comments.partials.replies', ['thread' => $thread, 'section' => $this]));
    }

    /**
     * A part of the section drawn as the section draws itself: with the
     * markers Livewire's morph goes by around every `@if` and `@foreach`
     * (`<!--[if BLOCK]>`), which Blade writes only while a component is being
     * drawn. The part put into the page then matches what the section draws
     * when it is drawn again, and that drawing keeps every element in place.
     * As Livewire draws an island of a component.
     */
    private function drawnAsTheSection(View $view): string
    {
        $blade = app(ExtendBlade::class);
        $blade->startLivewireRendering($this);

        try {
            return $view->render();
        } finally {
            $blade->endLivewireRendering();
        }
    }

    /**
     * A link to the page that points at a comment (`#comment-{id}`, as the
     * admin panel's links do) the page was drawn without. The address's
     * fragment never reaches the server, so the section's script asks for it
     * once the page is drawn without that comment.
     *
     * Its thread past the ones listed: the section lists the threads up to
     * and including it, in the order it is in — no further than the most it
     * lists (CommentListQuery::MOST_ROOTS), past which nothing is shown. A
     * reply past the first few of its thread: kept on the page, where the
     * browser can scroll to it, unless the thread shows it already.
     */
    public function revealComment(int $commentId): void
    {
        // A root may be a tombstone, drawn for its replies; a reply is shown
        // only while it is public.
        $linked = Comment::withTrashed()
            ->whereKey($commentId)
            ->where('post_id', $this->postId)
            ->first(['id', 'parent_id', 'status', 'deleted_at']);

        $isReply = $linked?->parent_id !== null;

        if ($linked === null || ($isReply && ($linked->trashed() || $linked->status !== CommentStatus::Visible))) {
            return;
        }

        $rootId = $isReply ? (int) $linked->parent_id : $linked->id;
        $thread = $this->listedUpTo($rootId);

        if ($thread === null || ! $isReply || in_array($commentId, $this->keptReplies, true)
            || in_array($commentId, $thread->replies->modelKeys(), true)) {
            return;
        }

        $this->keepReply($commentId);

        unset($this->comments);
    }

    /**
     * The threads listed up to and including one, as revealComment() asks: the thread as listed, or null for one
     * the section cannot list. Its place is read once more if comments posted or voted on between the two reads
     * moved it further down.
     */
    private function listedUpTo(int $rootId): ?Comment
    {
        foreach ([1, 2] as $read) {
            $place = app(CommentListQuery::class)->placeOf($this->postId, $rootId, $this->commentSort, ...$this->languageFirst());

            if ($place === null) {
                return null;
            }

            if ($place > $this->visibleCount) {
                $this->visibleCount = $place;

                unset($this->comments);
            }

            $thread = $this->comments->find($rootId);

            if ($thread !== null) {
                return $thread;
            }
        }

        return null;
    }

    private function keepReply(int $replyId): void
    {
        $this->keptReplies = self::latest([...$this->keptReplies, $replyId], self::MOST_KEPT_REPLIES);
    }

    /**
     * The last $most of a list of ids, so a list a viewer grows on one page
     * stays bounded, and so does every query that binds it.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function latest(array $ids, int $most): array
    {
        return array_slice($ids, -$most);
    }

    public function setCommentSort(string $sort): void
    {
        if (! in_array($sort, ['top', 'newest', 'hot'], true)) {
            return;
        }

        $this->commentSort = $sort;
        $this->visibleCount = 5;

        unset($this->comments);
    }

    public function startReply(int $commentId, CommentReplyService $commentReplyService): void
    {
        if (! $commentReplyService->canStartReply($this->postId, $commentId)) {
            return;
        }

        $this->replyingTo = $commentId;
        $this->replyBody = '';
        $this->resetErrorBag('replyBody');
    }

    public function cancelReply(): void
    {
        $this->replyingTo = null;
        $this->replyBody = '';
        $this->resetErrorBag('replyBody');
    }

    public function submitReply(CommentReplyService $commentReplyService): void
    {
        if ($this->replyingTo === null) {
            return;
        }

        try {
            $comment = $commentReplyService->createReply(
                user: auth()->user(),
                postId: $this->postId,
                parentCommentId: $this->replyingTo,
                body: $this->replyBody,
            );
        } catch (CannotCommentException $e) {
            $this->addError(
                'replyBody',
                match (true) {
                    $e->isGuest() => __('ui.comments.sign_in_to_reply'),
                    $e->isNotAllowed() && auth()->user()?->needsAddressConfirmation() => __('ui.account_confirmation.required'),
                    default => $e->getMessage(),
                },
            );

            return;
        }

        $this->cancelReply();

        // Shown under its comment however long the thread is, rather than
        // past its "Show more replies", where its author could not see it. A
        // thread shown whole shows it anyway.
        if (! in_array((int) $comment->parent_id, $this->wholeThreads, true)) {
            $this->keepReply($comment->id);
        }

        unset($this->comments);
        unset($this->totalComments);
        unset($this->totalRenderableTopLevel);

        $user = auth()->user();

        if ($user instanceof User) {
            $now = CarbonImmutable::now();
            app(RecordUserActivityAction::class)->quietly($user, UserActivity::Commented, $this->postId, app(GameVisitorResolver::class)->browserHash(), $now);
            app(SiteFacts::class)->commented($user, $comment, $now);
        }

        $this->dispatch('comment-created', postId: $this->postId, commentId: $comment->id);
    }

    #[On('comment-created')]
    public function onCommentCreated(int $postId, ?int $commentId = null): void
    {
        if ($postId !== $this->postId) {
            return;
        }

        // Surface the freshly posted comment: under "top"/"hot" sorting a new
        // comment with zero votes lands at the bottom of the list, invisible
        // to its author.
        $isTopLevel = $commentId !== null && Comment::query()
            ->whereKey($commentId)
            ->whereNull('parent_id')
            ->exists();

        if ($isTopLevel && $this->commentSort !== 'newest') {
            $this->commentSort = 'newest';
        }

        $this->refreshComments($postId);
    }

    #[On('comment-deleted')]
    #[On('comment-hidden')]
    public function refreshComments(int $postId, ?int $commentId = null): void
    {
        if ($postId !== $this->postId) {
            return;
        }

        if ($commentId !== null) {
            $this->forgetReplyTo($commentId);
        }

        unset($this->comments);
        unset($this->totalComments);
        unset($this->totalRenderableTopLevel);
    }

    public function deleteComment(int $commentId, DeleteCommentAction $deleteCommentAction): void
    {
        // The delete button never renders for guests, but Livewire action
        // methods are publicly invocable. DeleteCommentAction::handle() takes a
        // non-nullable User, so a guest-crafted request would TypeError (500)
        // instead of being cleanly denied.
        if (! auth()->check()) {
            return;
        }

        // Deleted in another tab meanwhile: said as any other change meanwhile
        // is, not answered with a 404.
        $comment = Comment::query()
            ->where('post_id', $this->postId)
            ->find($commentId);

        if ($comment === null) {
            $this->refusedMeanwhile();

            return;
        }

        try {
            $deleteCommentAction->handle(auth()->user(), $comment);
        } catch (CannotDeleteCommentException) {
            $this->refusedMeanwhile();

            return;
        }

        unset($this->comments);
        unset($this->totalComments);
        unset($this->totalRenderableTopLevel);
        $this->forgetReplyTo($commentId);

        $this->dispatch('comment-deleted', postId: $this->postId, commentId: $commentId);
    }

    public function hideComment(int $commentId, HideCommentAction $hideCommentAction): void
    {
        // Same guard as deleteComment: HideCommentAction::handle() takes a
        // non-nullable User, so an unauthenticated invocation would TypeError
        // (500) rather than being denied.
        if (! auth()->check()) {
            return;
        }

        // Deleted in another tab meanwhile: said as any other change meanwhile
        // is, not answered with a 404.
        $comment = Comment::query()
            ->where('post_id', $this->postId)
            ->find($commentId);

        if ($comment === null) {
            $this->refusedMeanwhile();

            return;
        }

        try {
            // False: hidden by someone else since this thread was drawn. Said
            // as the moderation list says it, the thread drawn as it is now.
            if (! $hideCommentAction->handle(auth()->user(), $comment)) {
                $this->forgetReplyTo($commentId);
                $this->refusedMeanwhile();

                return;
            }
        } catch (CannotHideCommentException) {
            $this->refusedMeanwhile();

            return;
        }

        unset($this->comments);
        unset($this->totalComments);
        unset($this->totalRenderableTopLevel);
        $this->forgetReplyTo($commentId);

        $this->dispatch('comment-hidden', postId: $this->postId, commentId: $commentId);
    }

    /** A reply under a comment that is gone now has nothing to answer: its form closes. */
    private function forgetReplyTo(int $commentId): void
    {
        if ($this->replyingTo === $commentId) {
            $this->cancelReply();
        }
    }

    /**
     * The action re-reads the comment and the account under lock, so it can
     * refuse what the page still offered: the comment was hidden or deleted
     * meanwhile, or the account lost the right. The thread is drawn again as
     * it is now, with a word about it rather than an error page.
     */
    private function refusedMeanwhile(): void
    {
        unset($this->comments);
        unset($this->totalComments);
        unset($this->totalRenderableTopLevel);

        $this->dispatch('toast', message: __('ui.comments.unavailable'));
    }

    public function canDeleteComment(Comment $comment): bool
    {
        // Delegate to CommentPolicy::delete() (the same authorization
        // DeleteCommentAction enforces) so the rule lives in one place.
        return auth()->user()?->can('delete', $comment) ?? false;
    }

    public function userCanHideComments(): bool
    {
        return Gate::allows('moderate-content');
    }

    public function render(): View
    {
        return view('livewire.comments.comments-section');
    }
}
