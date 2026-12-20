<?php

namespace App\Support\Urls;

use App\Models\Post;
use App\Support\Locale\LanguagePrefix;

final class PostUrl
{
    public function __construct(private readonly LanguagePrefix $prefix) {}

    /**
     * The address a post is known by: its canonical link, og:url, a share and
     * the sitemap name it. The plain one, whichever language edition the page
     * asking is drawn in (LanguagePrefix::plain()).
     */
    public function canonical(Post $post): string
    {
        return $this->prefix->plain(fn (): string => rtrim((string) config('app.url'), '/').route('posts.show', $post, absolute: false));
    }
}
