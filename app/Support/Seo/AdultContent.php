<?php

namespace App\Support\Seo;

use App\Enums\ContentRating;
use App\Models\MediaAsset;
use App\Models\Post;
use Illuminate\Http\Request;

/**
 * Whether the page being drawn shows a picture that is not known to be safe
 * for work (docs/architecture/seo.md, "Adult content"): a post's or a game's
 * picture rated NSFW, or not rated yet, since a doubtful case is NSFW. Such a
 * page carries the RTA label — in a `rating` meta tag, which search engines
 * read to keep it out of SafeSearch and parental filters read to block it,
 * and in a `Rating` header for the filters that read no page — both added by
 * SendContentRating once the page is drawn whole. A page that shows only safe
 * pictures, or none — the SFW feed, the static pages — carries neither.
 *
 * Only what the page draws decides: the post card, a post's page and a
 * game's pictures mark it as they are drawn, wherever on the page that is.
 */
final class AdultContent
{
    /** The Restricted To Adults label (rtalabel.org), which Google also reads as `adult`. */
    public const string LABEL = 'RTA-5042-1996-1400-1577-RTA';

    public const string HEADER = 'Rating';

    private const string ATTRIBUTE = 'seo.adult';

    /** The page draws this post's picture, or this game picture. */
    public static function drawn(Request $request, Post|MediaAsset|null $picture): void
    {
        if ($picture !== null && $picture->content_rating !== ContentRating::Sfw) {
            $request->attributes->set(self::ATTRIBUTE, true);
        }
    }

    public static function shown(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }

    /** The label in a page's head. */
    public static function metaTag(): string
    {
        return '<meta name="rating" content="'.self::LABEL.'">';
    }
}
