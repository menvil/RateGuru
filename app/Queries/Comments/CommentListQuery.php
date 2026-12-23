<?php

namespace App\Queries\Comments;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class CommentListQuery implements RawSqlPersistenceBoundary
{
    /** The most top-level comments one request lists. */
    public const MOST_ROOTS = 200;

    /**
     * The replies a thread shows under its comment before "Show more replies":
     * its first ones, in the order replies are read in. A long thread keeps
     * the rest until its own button asks for them, so opening a post draws
     * a few replies of each thread rather than every one of them.
     */
    public const FIRST_REPLIES = 3;

    /**
     * The thread's top-level comments in the chosen order — with the viewer's language first, when given: comments
     * in it and the viewer's own, whatever language they were read as, ahead of the rest (each group in the order).
     *
     * Each comes with the first FIRST_REPLIES of its replies (`replies`), every one of them for a thread asked for
     * whole ($wholeThreads, ids of top-level comments), and any reply among $keptReplies besides — the viewer's own
     * just posted, or the one a link points at, which would otherwise be past the first few. How many replies each
     * has in all is `visible_replies_count`, counted in the same query as the comments; each loaded reply carries
     * its place among them (`reply_position`, from 1), which is where the thread's "Show more replies" goes.
     *
     * @param  list<int>  $wholeThreads
     * @param  list<int>  $keptReplies
     * @return Collection<int, Comment>
     */
    public function get(
        int $postId,
        string $sort,
        int $limit,
        ?string $viewerLanguage = null,
        ?int $viewerId = null,
        array $wholeThreads = [],
        array $keptReplies = [],
    ): Collection {
        $roots = $this->inOrder($this->renderableTopLevelForPost($postId), $sort, $viewerLanguage, $viewerId)
            ->with('user.avatarAsset.variants')
            // The replies relation carries Comment's own SoftDeletes scope,
            // so author-deleted replies are not counted; the status filter
            // drops moderator-hidden ones — the same replies loadReplies()
            // reads, so the count and the list never disagree.
            ->withCount(['replies as visible_replies_count' => static function (Builder $reply): void {
                $reply->where('status', CommentStatus::Visible);
            }])
            ->withAuthorLevels()
            // However many a caller asks for, a page of a thread is bounded,
            // and so are the replies each root brings with it.
            ->limit(min(max(1, $limit), self::MOST_ROOTS))
            ->get();

        $this->loadReplies($roots, $wholeThreads, $keptReplies);

        return $roots;
    }

    /**
     * Where a top-level comment comes in the list get() draws in the same order, from 1: how many a page must list
     * to show it. Null for one the list cannot show — not a renderable top-level comment of the post, or further
     * down than the most one request lists (MOST_ROOTS). Reads ids alone, of MOST_ROOTS roots at most.
     */
    public function placeOf(int $postId, int $rootId, string $sort, ?string $viewerLanguage = null, ?int $viewerId = null): ?int
    {
        $ids = $this->inOrder($this->renderableTopLevelForPost($postId), $sort, $viewerLanguage, $viewerId)
            ->limit(self::MOST_ROOTS)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $index = array_search($rootId, $ids, true);

        return $index === false ? null : $index + 1;
    }

    /**
     * Every reply of one thread get() listed, in place of the few it came with: what its "Show more replies" brings,
     * read as get() reads replies, so each carries its `reply_position` as it would there.
     */
    public function loadWholeThread(Comment $root): void
    {
        $this->loadReplies(new Collection([$root]), [$root->id], []);
    }

    /**
     * The public comment count: visible, non-author-deleted comments only.
     * Structural tombstones are not comments in this count.
     */
    public function countVisible(int $postId): int
    {
        return $this->visibleForPost($postId)->count();
    }

    /**
     * How many top-level rows the thread view can actually render: public
     * roots plus structural tombstone roots that anchor surviving replies.
     * Distinct from countVisible() — a post whose only thread is
     * "deleted root + live reply" has 1 renderable root but a public
     * comment count of 1 (the reply).
     */
    public function countRenderableTopLevel(int $postId): int
    {
        return $this->renderableTopLevelForPost($postId)->count();
    }

    /** @return Builder<Comment> */
    private function visibleForPost(int $postId): Builder
    {
        return Comment::query()
            ->where('post_id', $postId)
            ->whereHas('post', $this->publicPost(...))
            ->where('status', CommentStatus::Visible);
    }

    /**
     * Only a published post has a public thread. A hidden or pending post's
     * comments are not public, and an author-deleted post is gone everywhere
     * (the SoftDeletes scope of the relation already drops it), whatever post
     * id a caller passes in.
     *
     * @param  Builder<Post>  $post
     */
    private function publicPost(Builder $post): void
    {
        $post->published();
    }

    /**
     * Top-level rows worth rendering: either publicly visible, or removed
     * (author-deleted / moderator-hidden) but still anchoring at least one
     * surviving public reply — those render as neutral structural
     * tombstones so other users' replies never vanish with their parent.
     *
     * withTrashed() is deliberately scoped to this root query alone;
     * nothing here disables SoftDeletes for comment queries in general.
     *
     * @return Builder<Comment>
     */
    private function renderableTopLevelForPost(int $postId): Builder
    {
        return Comment::withTrashed()
            ->where('post_id', $postId)
            ->whereHas('post', $this->publicPost(...))
            ->whereNull('parent_id')
            ->where(function (Builder $query): void {
                $query
                    ->where(function (Builder $public): void {
                        $public
                            ->whereNull('deleted_at')
                            ->where('status', CommentStatus::Visible);
                    })
                    ->orWhereHas('replies', function (Builder $reply): void {
                        // replies() re-applies the SoftDeletes scope, so
                        // this counts live, visible replies only.
                        $reply->where('status', CommentStatus::Visible);
                    });
            });
    }

    /**
     * The order the list is drawn in: the viewer's language first when given, then the sort, the newest first
     * among equals.
     *
     * @param  Builder<Comment>  $query
     * @return Builder<Comment>
     */
    private function inOrder(Builder $query, string $sort, ?string $viewerLanguage, ?int $viewerId): Builder
    {
        if ($viewerLanguage !== null) {
            $query->orderByRaw('CASE WHEN comments.language = ? OR comments.user_id = ? THEN 0 ELSE 1 END', [$viewerLanguage, $viewerId ?? 0]);
        }

        match ($sort) {
            'top' => $query->orderByRaw('(upvotes_count - downvotes_count) DESC'),
            'hot' => $query->orderByRaw('(upvotes_count + downvotes_count) DESC'),
            default => null,
        };

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * The roots' replies in one query, whatever the number of roots: each
     * numbered within its thread, oldest first, and kept while it is among
     * its thread's first few, its thread is asked for whole, or it is one
     * asked for by id. Only surviving public replies are read — the
     * SoftDeletes scope drops author-deleted ones, the status filter
     * moderator-hidden ones — so the numbers count what the thread shows.
     *
     * @param  Collection<int, Comment>  $roots
     * @param  list<int>  $wholeThreads
     * @param  list<int>  $keptReplies
     */
    private function loadReplies(Collection $roots, array $wholeThreads, array $keptReplies): void
    {
        if ($roots->isEmpty()) {
            return;
        }

        $numbered = Comment::query()
            ->select('comments.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY comments.parent_id ORDER BY comments.created_at, comments.id) AS reply_position')
            ->whereIn('parent_id', $roots->modelKeys())
            ->where('status', CommentStatus::Visible);

        $replies = Comment::query()
            ->fromSub($numbered, 'comments')
            ->where(static function (Builder $shown) use ($wholeThreads, $keptReplies): void {
                $shown->where('reply_position', '<=', self::FIRST_REPLIES)
                    ->orWhereIn('parent_id', $wholeThreads)
                    ->orWhereIn('id', $keptReplies);
            })
            ->with('user.avatarAsset.variants')
            ->withAuthorLevels()
            ->oldest()
            ->orderBy('id')
            ->get()
            ->groupBy('parent_id');

        foreach ($roots as $root) {
            $root->setRelation('replies', $replies->get($root->id) ?? new Collection);
        }
    }
}
