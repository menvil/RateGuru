<?php

namespace App\Queries\Notifications;

use App\Enums\VoteType;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Follow;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the evening's summary counts (TellActivitySummariesAction): the votes for a member's posts and comments, and
 * their new followers. As things are now — a vote taken back or turned into a downvote, a follower gone again and
 * whatever a deleted post had, its comments among it, are not in it. Downvotes are told to nobody.
 *
 * A vote counts from when it was written, not from when it was cast: a guest's is dated days back once they have an
 * account, and one turned from a downvote keeps the date of the downvote.
 */
final class ActivitySummaryQuery
{
    /**
     * Whom something has come to since then.
     *
     * @return Collection<int, int>
     */
    public function membersWithNews(CarbonImmutable $since): Collection
    {
        $soon = $since->utc();

        return collect()
            ->concat(Post::query()->whereIn('id', PostVote::query()->select('post_id')->where('type', VoteType::Up)->where('updated_at', '>', $soon))->distinct()->pluck('user_id'))
            ->concat(Comment::query()->whereIn('post_id', Post::query()->select('id'))->whereIn('id', CommentVote::query()->select('comment_id')->where('type', VoteType::Up)->where('updated_at', '>', $soon))->distinct()->pluck('user_id'))
            ->concat(Follow::query()->where('created_at', '>', $soon)->distinct()->pluck('author_id'))
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()->sort()->values();
    }

    /** The votes others gave a member's posts and comments after $since, up to $until and with it. */
    public function votes(User $member, CarbonImmutable $since, CarbonImmutable $until): int
    {
        $between = fn (Builder $votes): Builder => $votes->where('type', VoteType::Up)->where('user_id', '!=', $member->id)
            ->where('updated_at', '>', $since->utc())->where('updated_at', '<=', $until->utc());

        return $between(PostVote::query())->whereIn('post_id', Post::query()->select('id')->where('user_id', $member->id))->count()
            + $between(CommentVote::query())->whereIn('comment_id', Comment::query()->select('id')->where('user_id', $member->id)->whereIn('post_id', Post::query()->select('id')))->count();
    }

    public function followers(User $member, CarbonImmutable $since, CarbonImmutable $until): int
    {
        return Follow::query()->where('author_id', $member->id)
            ->where('created_at', '>', $since->utc())->where('created_at', '<=', $until->utc())
            ->count();
    }
}
