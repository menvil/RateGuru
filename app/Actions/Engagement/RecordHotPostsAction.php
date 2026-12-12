<?php

namespace App\Actions\Engagement;

use App\Models\Post;
use App\Queries\Feed\FeedQuery;
use App\Support\Engagement\SiteFacts;
use Carbon\CarbonImmutable;

/**
 * The posts on the first page of Hot (docs/architecture/engagement.md, "What
 * the site records"): the published posts the Hot feed opens on for everyone —
 * by hot score, a page of them, before any viewer's own languages or content
 * mode — each one that has gathered as much as a feed's hit needs
 * (FeedQuery::HIT_LEAST_GATHERED), so a fresh post nobody has voted on yet is
 * no hit. Its author gets `my_post.hot`, the first time only. Run once the
 * hourly recount of hot scores has finished.
 */
final class RecordHotPostsAction
{
    public function __construct(private readonly SiteFacts $facts) {}

    /** @return int the posts found hot */
    public function handle(CarbonImmutable $now): int
    {
        $found = 0;

        $posts = Post::query()
            ->published()
            ->orderByDesc('hot_score')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) config('feed.default_per_page')))
            ->with('user')
            ->get();

        foreach ($posts as $post) {
            if (FeedQuery::gathered($post) >= FeedQuery::HIT_LEAST_GATHERED) {
                $this->facts->postWentHot($post, $now);
                $found++;
            }
        }

        return $found;
    }
}
