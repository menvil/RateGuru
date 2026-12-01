<?php

namespace App\Enums;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Which posts a feed or a profile shows by their picture's content rating:
 * everything, only what is rated SFW, or the NSFW ones — those not rated yet
 * with them, since a doubtful case is NSFW. A page asks for one with ?mode=;
 * otherwise the visitor's choice applies (ContentModePreference), else
 * feed.content_mode.
 */
enum FeedContentMode: string
{
    case All = 'all';
    case Sfw = 'sfw';
    case Nsfw = 'nsfw';

    /** What ?mode= asked for, or the configured default for anything else. */
    public static function fromQuery(?string $value): self
    {
        return self::tryFromInput($value) ?? self::default();
    }

    /**
     * The mode a value from outside names — an address, a cookie, a column, a
     * switcher's call — in any case and spacing; null for anything else,
     * a list (?mode[]=) included.
     */
    public static function tryFromInput(mixed $value): ?self
    {
        return is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;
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
     * A member's own posts may be kept whatever their rating: the feed never
     * hides from a member what they posted.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function constrain(Builder $query, ?int $ownPostsOf = null): Builder
    {
        if ($this === self::All) {
            return $query;
        }

        return $query->where(function (Builder $rated) use ($ownPostsOf): void {
            $this === self::Sfw
                ? $rated->where('posts.content_rating', ContentRating::Sfw->value)
                : $rated->where('posts.content_rating', '<>', ContentRating::Sfw->value);

            if ($ownPostsOf !== null) {
                $rated->orWhere('posts.user_id', $ownPostsOf);
            }
        });
    }
}
