<?php

namespace App\Support\Pages;

use Illuminate\Support\HtmlString;
use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * A static page's text as the page shows it: Markdown — headings, lists,
 * links, emphasis and tables, as the legal pages need — with any HTML in it
 * stripped and no `javascript:` or `data:` link, so the text a project types
 * or a translation brings can only ever be text. A line break is a line
 * break, as the pages showed their plain text before.
 */
final class PageMarkdown
{
    public static function toHtml(string $text): HtmlString
    {
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);

        return new HtmlString((string) $converter->convert($text));
    }
}
