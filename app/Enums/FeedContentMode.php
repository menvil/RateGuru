<?php

namespace App\Enums;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Which posts a feed or a profile shows by their picture's content rating:
 * everything, only what is rated SFW, or the NSFW ones — those not rated yet
 * with them, since a doubtful case is NSFW. The default is feed.content_mode;
 * a page asks for another with ?mode=.
 */
enum FeedContentMode: string
{
    case All = 'all';
    case Sfw = 'sfw';
    case Nsfw = 'nsfw';

    /** What ?mode= asked for, or the configured default for anything else. */
    public static function fromQuery(?string $value): self
    {
        return self::tryFrom(strtolower(trim((string) $value))) ?? self::default();
    }

    public static function default(): self
    {
        return self::tryFrom((string) config('feed.content_mode')) ?? self::Nsfw;
    }

    /**
     * Narrows a posts query to this mode. Written as the partial indexes on
     * posts are (content_rating = 'sfw', and <> 'sfw'), so each mode's feed
     * reads one of them.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function constrain(Builder $query): Builder
    {
        return match ($this) {
            self::All => $query,
            self::Sfw => $query->where('posts.content_rating', ContentRating::Sfw->value),
            self::Nsfw => $query->where('posts.content_rating', '<>', ContentRating::Sfw->value),
        };
    }
}
