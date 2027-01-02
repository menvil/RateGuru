<?php

namespace App\Support\Import;

/**
 * Facebook's share links — facebook.com/share/{r,v,p}/{code} — and the page a
 * server can read in their place.
 *
 * A share link redirects to the reel itself (/reel/{id}), or to the post
 * holding it (story.php?story_fbid={id}). Facebook sends a server that is
 * not signed in from that post to its login page, so yt-dlp finds no video
 * there; the reel of the same id is public. So a post is read as that reel —
 * a post holding a photo rather than a video then gives none, as it did —
 * and a page yt-dlp reads as it is, as itself. Pure: where a share link
 * leads is asked by the caller (SafeImportHttpClient::redirectTarget()).
 */
final class FacebookShareLink
{
    /** Whether a link is one of Facebook's share links. */
    public static function is(string $url): bool
    {
        return self::onFacebook($url)
            && preg_match('#^/share/[a-z]/[A-Za-z0-9_-]+/?$#', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /**
     * The page yt-dlp is to read for where a share link leads: the reel of a
     * post's numeric id (story.php, permalink.php), a reel, a page's video or
     * a watch page as themselves, their query dropped. A login page is read
     * for the page it was asked for. Null for anywhere else — a post known
     * only by its pfbid, a photo — or nowhere.
     */
    public static function readable(?string $target): ?string
    {
        if ($target === null || ! self::onFacebook($target)) {
            return null;
        }

        $path = (string) parse_url($target, PHP_URL_PATH);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

        return match (true) {
            in_array($path, ['/story.php', '/permalink.php'], true) && self::isId($query['story_fbid'] ?? null) => 'https://www.facebook.com/reel/'.$query['story_fbid'],
            preg_match('#^/reel/(\d+)/?$#', $path, $reel) === 1 => 'https://www.facebook.com/reel/'.$reel[1],
            preg_match('#^/[A-Za-z0-9.\-_]+/videos/(?:[A-Za-z0-9\-_%.]+/)?(\d+)/?$#', $path) === 1 => 'https://www.facebook.com'.rtrim($path, '/').'/',
            in_array($path, ['/watch', '/watch/'], true) && self::isId($query['v'] ?? null) => 'https://www.facebook.com/watch/?v='.$query['v'],
            str_starts_with($path, '/login') && is_string($query['next'] ?? null) && ! str_starts_with((string) parse_url($query['next'], PHP_URL_PATH), '/login') => self::readable($query['next']),
            default => null,
        };
    }

    private static function onFacebook(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && ($host === 'facebook.com' || str_ends_with($host, '.facebook.com'));
    }

    /** @phpstan-assert-if-true numeric-string $value */
    private static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{5,25}$/', $value) === 1;
    }
}
