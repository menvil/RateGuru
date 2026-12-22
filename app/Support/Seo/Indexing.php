<?php

namespace App\Support\Seo;

use App\Enums\UserStatus;
use App\Http\Middleware\ReadLanguagePrefix;
use App\Livewire\Feed\FeedPage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Which pages search engines are asked to leave out of their index
 * (docs/architecture/seo.md, "Indexing"). A page left out is still followed,
 * so the posts and profiles it links to are found; robots.txt only keeps
 * crawlers off what they should never fetch, as a noindex behind a Disallow
 * would never be seen.
 */
final class Indexing
{
    public const string HEADER = 'X-Robots-Tag';

    /** A page drawn for one person, or one only a signed-in member reaches. */
    public const array PRIVATE_ROUTES = [
        'login', 'register', 'password.*', 'verification.*', 'dashboard',
        'profile.edit', 'account.*', 'posts.recently-deleted', 'saved-posts.index', 'push.settings',
        // A result is made to be shared, not found: the game's own page is.
        'games.result', 'games.player-result', 'games.duel-result', 'games.preview',
        'app.*', 'moderation.*', 'dev.*', 'filament.*',
    ];

    /** The feed's own choices: each combination would be a page of its own, all of them the feed again. */
    public const array FEED_FACETS = ['search', 'category', 'tag', 'sort', 'mode', 'ratings', 'feed'];

    /** How long a member's profile is new: left out until then. */
    public const int PROFILE_NEW_DAYS = 7;

    private const string ATTRIBUTE = 'seo.noindex';

    /** Leaves the page being drawn out of the index: a decision only the page itself can make. */
    public static function leaveOut(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    /** The directive the response carries, if any. */
    public static function directive(Request $request, bool $production): ?string
    {
        return match (true) {
            // Staging and a local copy are never anyone's search result, nor is what they link to.
            ! $production => 'noindex, nofollow',
            $request->routeIs(self::PRIVATE_ROUTES),
            $request->attributes->get(self::ATTRIBUTE) === true,
            $request->routeIs('feed', FeedPage::SFW_ROUTE) && self::isFacet($request),
            self::atEditionOutOfSearch($request) => 'noindex, follow',
            default => null,
        };
    }

    /**
     * A language edition's address (`/de/…`) whose language is not fully
     * translated (SearchableEditions): served and followed, but not offered.
     */
    public static function atEditionOutOfSearch(Request $request): bool
    {
        $edition = ReadLanguagePrefix::editionOf($request);

        return $edition !== null && ! app(SearchableEditions::class)->passes($edition);
    }

    /** A feed address with a choice of the visitor's in it; a page number alone is the feed itself. */
    public static function isFacet(Request $request): bool
    {
        foreach (self::FEED_FACETS as $facet) {
            if ($request->query->has($facet)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A profile worth a search result: an active account with a published
     * post, past its first days, that the site still trusts — every account
     * starts trusted, and moderation takes it away. Most sign-ups that never
     * post, the bots above all, stay out.
     */
    public static function profileIsIndexable(User $user, int $publishedPosts, CarbonImmutable $now): bool
    {
        return $user->status === UserStatus::Active
            && $publishedPosts > 0
            && $user->created_at?->lte($now->subDays(self::PROFILE_NEW_DAYS)) === true
            && (int) $user->trust_level >= 1;
    }
}
