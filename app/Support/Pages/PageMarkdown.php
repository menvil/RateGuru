<?php

namespace App\Support\Pages;

use Illuminate\Support\HtmlString;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * A static page's text as the page shows it: Markdown — headings, lists,
 * links, emphasis and tables, as the legal pages need — with any HTML in it
 * stripped, no `javascript:` or `data:` link, and an image shown as its
 * words, never fetched from another site that would learn who reads the
 * page: the text a project types or a translation brings can only ever be
 * text. A line break is a line break, as the pages showed their plain text
 * before.
 */
final class PageMarkdown
{
    public static function toHtml(string $text): HtmlString
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new GithubFlavoredMarkdownExtension);
        $environment->addRenderer(Image::class, new class implements NodeRendererInterface
        {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                $words = '';

                foreach ($node->iterator() as $descendant) {
                    if ($descendant instanceof Text || $descendant instanceof Code) {
                        $words .= $descendant->getLiteral();
                    }
                }

                return e($words);
            }
        }, 10);

        return new HtmlString((string) (new MarkdownConverter($environment))->convert($text));
    }
}
