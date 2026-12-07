<?php

namespace App\Models;

use App\Enums\VoteType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A vote that waits for an account: a guest's, kept by their browser, or an
 * unconfirmed account's (docs/architecture/guest-votes.md). It never counts
 * in a post's numbers until CountWaitingVotesAction makes it a post vote or a
 * rating answer, and is then deleted.
 *
 * @property int $id
 * @property string $owner
 * @property string $browser_hash
 * @property int|null $user_id
 * @property int $post_id
 * @property string $target
 * @property VoteType|null $vote_type
 * @property int|null $rating_group_id
 * @property int|null $rating_option_id
 */
class WaitingVote extends Model
{
    /** The target of a vote on the post itself; an answer's is `rating:` and its question's id. */
    public const TARGET_POST = 'post';

    protected $fillable = [
        'owner',
        'browser_hash',
        'user_id',
        'post_id',
        'target',
        'vote_type',
        'rating_group_id',
        'rating_option_id',
    ];

    protected function casts(): array
    {
        return [
            'vote_type' => VoteType::class,
            'user_id' => 'integer',
            'post_id' => 'integer',
            'rating_group_id' => 'integer',
            'rating_option_id' => 'integer',
        ];
    }

    public static function ratingTarget(int $groupId): string
    {
        return 'rating:'.$groupId;
    }

    public function isPostVote(): bool
    {
        return $this->target === self::TARGET_POST;
    }

    /** @return BelongsTo<Post, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
