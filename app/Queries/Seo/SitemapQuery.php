<?php

namespace App\Queries\Seo;

use App\Enums\ContentRating;
use App\Enums\GameStatus;
use App\Enums\MediaType;
use App\Enums\PostStatus;
use App\Enums\UserStatus;
use App\Models\Game;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\User;
use App\Support\Media\PostImagePresenter;
use App\Support\Seo\Indexing;
use App\Support\Urls\SiteUrl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * What the sitemap lists: the pages search engines may index, as the pages
 * themselves decide it (Indexing). A published post, with its picture; a
 * profile worth a result — active, trusted, past its first days, with a
 * published post; a live game. Read a file's worth at a time, in id order.
 */
final class SitemapQuery
{
    /** URLs in one sitemap file: well under the format's 50,000, so a file stays a small read. */
    public const int PER_FILE = 5000;

    /** @param  int  $perFile  URLs in one file: PER_FILE, smaller only where a test needs several files of a few rows. */
    public function __construct(
        private readonly PostImagePresenter $images,
        private readonly int $perFile = self::PER_FILE,
    ) {}

    public function postFiles(): int
    {
        return (int) ceil(self::publishedPosts()->count() / $this->perFile);
    }

    /** Whether the SFW feed has a post to show: an empty one is never offered. */
    public function hasSafePosts(): bool
    {
        return self::publishedPosts()->where('content_rating', ContentRating::Sfw->value)->exists();
    }

    /** @return list<array{loc: string, lastmod: ?string, image: ?string}> */
    public function posts(int $file): array
    {
        $posts = self::publishedPosts()
            ->with('imageAsset')
            ->orderBy('id')
            ->forPage($file, $this->perFile)
            ->get(['id', 'image_asset_id', 'published_at', 'language']);

        // A video's picture is its poster, one of its variants, loaded for all of them at once; a photo's is its own file.
        (new EloquentCollection($posts->pluck('imageAsset')->filter(fn (?MediaAsset $asset): bool => $asset !== null && $asset->media_type !== MediaType::Image)->values()->all()))
            ->load('variants');

        // Published, not updated: a vote touches a post's row, and a date that always moves is one search engines stop reading.
        return $posts->map(fn (Post $post): array => [
            'loc' => canonical_post_url($post),
            'lastmod' => $post->published_at?->toAtomString(),
            'image' => $this->images->url($post),
        ])->all();
    }

    public function profileFiles(CarbonImmutable $now): int
    {
        return (int) ceil(self::indexableProfiles($now)->count() / $this->perFile);
    }

    /**
     * A file's worth of profiles, at the plain address or at a language edition's.
     *
     * @return list<array{loc: string, lastmod: ?string}>
     */
    public function profiles(int $file, CarbonImmutable $now, ?string $edition = null): array
    {
        return self::indexableProfiles($now)
            ->withMax(['posts as last_published_at' => fn (Builder $posts) => $posts->where('status', PostStatus::Published)], 'published_at')
            ->orderBy('id')
            ->forPage($file, $this->perFile)
            ->get(['id', 'username', 'status'])
            ->filter(fn (User $user): bool => $user->public_username !== null)
            ->map(fn (User $user): array => [
                'loc' => SiteUrl::route('profile.show', $user->public_username, $edition),
                'lastmod' => is_string($user->getAttribute('last_published_at'))
                    ? CarbonImmutable::parse($user->getAttribute('last_published_at'))->toAtomString()
                    : null,
            ])
            ->values()
            ->all();
    }

    /** @return list<array{loc: string, lastmod: ?string}> */
    public function games(): array
    {
        return Game::query()
            ->where('status', GameStatus::Live)
            ->orderBy('id')
            ->get(['id', 'slug', 'status_changed_at', 'updated_at'])
            ->map(fn (Game $game): array => [
                'loc' => SiteUrl::route('games.play', $game->slug),
                'lastmod' => ($game->updated_at ?? $game->status_changed_at)?->toAtomString(),
            ])
            ->all();
    }

    /** @return Builder<Post> */
    private static function publishedPosts(): Builder
    {
        return Post::query()->published();
    }

    /**
     * The same bar as Indexing::profileIsIndexable(), asked of the database.
     *
     * @return Builder<User>
     */
    private static function indexableProfiles(CarbonImmutable $now): Builder
    {
        return User::query()
            ->where('status', UserStatus::Active)
            ->where('trust_level', '>=', 1)
            ->where('created_at', '<=', $now->subDays(Indexing::PROFILE_NEW_DAYS))
            ->whereNotNull('username')
            ->whereHas('posts', fn (Builder $posts) => $posts->published());
    }
}
