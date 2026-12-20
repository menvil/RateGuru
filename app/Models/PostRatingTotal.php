<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * How many answers one option of a question has on a post: the post's
 * rating_votes counted (docs/rating/configurable-voting.md, "Stored
 * totals"). Written again from the votes in the transaction of every write
 * of an answer (RefreshPostRatingTotalsAction), never added to, and read by
 * the cards in place of counting the votes (RatingVoteCountsQuery,
 * RatingVoteDistribution). An option nobody chose has no row.
 *
 * Keyed by its post, question and option together: a row loaded, refreshed
 * or deleted is that one option's on that one post.
 *
 * @property int $post_id
 * @property int $rating_group_id
 * @property int $rating_option_id
 * @property int $votes
 */
class PostRatingTotal extends Model
{
    protected $table = 'post_rating_totals';

    public $timestamps = false;

    public $incrementing = false;

    /** @var list<string> */
    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'post_id' => 'integer',
            'rating_group_id' => 'integer',
            'rating_option_id' => 'integer',
            'votes' => 'integer',
        ];
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query): Builder
    {
        return $this->setKeysForSaveQuery($query);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        return $query
            ->where('post_id', '=', $this->original['post_id'] ?? $this->getAttribute('post_id'))
            ->where('rating_group_id', '=', $this->original['rating_group_id'] ?? $this->getAttribute('rating_group_id'))
            ->where('rating_option_id', '=', $this->original['rating_option_id'] ?? $this->getAttribute('rating_option_id'));
    }
}
