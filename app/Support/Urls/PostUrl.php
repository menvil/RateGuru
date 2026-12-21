<?php

namespace App\Support\Urls;

use App\Models\Post;
use App\Support\Locale\LanguagePrefix;
use App\Support\Seo\SearchableEditions;

final class PostUrl
{
    public function __construct(private readonly LanguagePrefix $prefix) {}

    /**
     * The address search engines know a post by — its canonical link and the
     * sitemap name it: the edition of the language it is written in
     * (`posts.language`) while that edition is offered to search
     * (SearchableEditions), so a German post is `/de/posts/12`; the plain
     * address for any other. One address for every edition it is read at:
     * the post is the same text in each.
     */
    public function canonical(Post $post): string
    {
        $language = $post->language;
        $edition = is_string($language) && app(SearchableEditions::class)->passes($language) ? $language : null;

        return $this->prefix->route($edition, 'posts.show', $post);
    }

    /** The address a post is shared by, and its card names (og:url): plain, so whoever opens it reads the site in their own language. */
    public function shareable(Post $post): string
    {
        return $this->prefix->route(null, 'posts.show', $post);
    }
}
