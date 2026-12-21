<?php

namespace App\Support\Seo;

use App\Enums\ContentRating;
use App\Enums\UserStatus;
use App\Models\Post;
use App\Support\Urls\SiteUrl;

/**
 * A post's page for search engines, as schema.org JSON-LD
 * (docs/architecture/seo.md, "What a page is"): a SocialMediaPosting with its
 * title, picture, publication date, author and the votes and comments it has,
 * and whether it is family friendly — only a post known to be safe is, as only
 * that one is left out of the adult label (AdultContent). Encoded as the home
 * page's is (SiteStructuredData), so nothing in a title can close its script.
 */
final class PostStructuredData
{
    public static function json(Post $post, string $headline, string $image): string
    {
        $url = canonical_post_url($post);
        $author = $post->user;

        return StructuredData::encode(array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'SocialMediaPosting',
            '@id' => $url,
            'url' => $url,
            'headline' => $headline,
            'image' => $image,
            'datePublished' => $post->published_at?->toIso8601String(),
            'inLanguage' => $post->language,
            'isFamilyFriendly' => $post->content_rating === ContentRating::Sfw,
            // As the post's page names its author: a deleted account by "Deleted user" alone, with no handle and no
            // profile (User::public_username), and the profile linked, at its plain address, only while the account
            // is active.
            'author' => $author === null ? null : array_filter([
                '@type' => 'Person',
                'name' => $author->resolved_display_name,
                'alternateName' => $author->public_username === null ? null : '@'.$author->public_username,
                'url' => $author->public_username !== null && $author->status === UserStatus::Active
                    ? SiteUrl::route('profile.show', $author->public_username)
                    : null,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            'interactionStatistic' => [
                StructuredData::counter('LikeAction', (int) $post->upvotes_count),
                StructuredData::counter('CommentAction', (int) $post->comments_count),
            ],
        ], fn (mixed $value): bool => $value !== null && $value !== ''));
    }
}
