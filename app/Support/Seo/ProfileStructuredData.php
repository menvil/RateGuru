<?php

namespace App\Support\Seo;

use App\Models\User;
use App\Support\Locale\LanguagePrefix;
use App\Support\Profile\ProfileStatsData;
use App\Support\Urls\SiteUrl;

/**
 * A member's profile for search engines, as schema.org JSON-LD
 * (docs/architecture/seo.md, "What a page is"): a ProfilePage about the
 * person, with their name, @username, picture, own words and how many posts
 * and followers they have — what the page itself shows, so not when the
 * account was opened. Only the first page of a profile worth a search result
 * carries it (Indexing::profileIsIndexable()): a later one lists more of the
 * same person's posts. Encoded as every page's is (StructuredData).
 */
final class ProfileStructuredData
{
    public static function json(User $user, string $displayName, ProfileStatsData $stats): string
    {
        // The profile's own address, as its canonical names it: at a language edition only while that edition is in search.
        $edition = app(LanguagePrefix::class)->current();
        $url = SiteUrl::route('profile.show', $user->username, $edition !== null && app(SearchableEditions::class)->passes($edition) ? $edition : null);
        $bio = trim((string) $user->bio);
        $avatar = $user->resolved_avatar_url;

        return StructuredData::encode([
            '@context' => 'https://schema.org',
            '@type' => 'ProfilePage',
            'url' => $url,
            'mainEntity' => array_filter([
                '@type' => 'Person',
                '@id' => $url,
                'name' => $displayName,
                'alternateName' => '@'.$user->username,
                'url' => $url,
                'image' => $avatar === null || $avatar === '' ? null : url($avatar),
                'description' => $bio === '' ? null : $bio,
                'interactionStatistic' => [
                    StructuredData::counter('WriteAction', $stats->publicPostsCount),
                    StructuredData::counter('FollowAction', $stats->followersCount),
                ],
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
        ]);
    }
}
