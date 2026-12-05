<?php

namespace Database\Seeders\Support;

use App\Models\Post;
use App\Support\Games\Drafts\DraftImageState;
use App\Support\Games\Versus\CrowdComparison;
use App\Support\Games\Versus\CrowdSide;
use App\Support\Games\Versus\ImageState;
use Illuminate\Support\Collection;

/**
 * Pairs of the site's published posts a demo game's rounds can show: each
 * with a picture ready in its feed size, enough votes, and the crowd having
 * clearly decided between them — the least liked with the most liked, and
 * inwards — the better liked on either side in turn. The pair's crowd pick
 * is the better liked post's place in it.
 */
final class DecidedPostPairs
{
    /** @return list<array{0: Post, 1: Post}> */
    public static function take(int $count): array
    {
        $minVotes = (int) config('games.crowd.min_votes');
        $minGap = (int) config('games.crowd.min_gap');
        /** @var Collection<int, Post> $posts */
        $posts = Post::query()->published()->whereNotNull('image_asset_id')->with('imageAsset.variants')->orderBy('id')->get()
            ->filter(fn (Post $post): bool => DraftImageState::of($post->imageAsset) === ImageState::Ready)
            ->filter(fn (Post $post): bool => $post->upvotes_count + $post->downvotes_count >= $minVotes)
            ->sortBy(fn (Post $post): float => $post->upvotes_count / ($post->upvotes_count + $post->downvotes_count))
            ->values();
        $pairs = [];

        for ($low = 0, $high = $posts->count() - 1; $low < $high && count($pairs) < $count; $low++, $high--) {
            $a = $posts[$low];
            $b = $posts[$high];
            $crowd = CrowdComparison::of(
                new CrowdSide((int) $a->id, (int) $a->upvotes_count, (int) $a->downvotes_count),
                new CrowdSide((int) $b->id, (int) $b->upvotes_count, (int) $b->downvotes_count),
                $minVotes,
                $minGap,
            );

            if ($crowd->isMajority()) {
                $pairs[] = count($pairs) % 2 === 0 ? [$a, $b] : [$b, $a];
            }
        }

        return $pairs;
    }

    /** The place of the better liked post in a pair: the crowd's pick. */
    public static function crowdPick(Post $a, Post $b): int
    {
        $share = fn (Post $post): float => $post->upvotes_count / max(1, $post->upvotes_count + $post->downvotes_count);

        return $share($b) > $share($a) ? 1 : 0;
    }
}
