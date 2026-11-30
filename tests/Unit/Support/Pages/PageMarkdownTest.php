<?php

use App\Support\Pages\PageMarkdown;

/*
 * A static page's text is Markdown — headings, lists, links, emphasis and
 * tables — and only ever text: any HTML in it is stripped, an unsafe link is
 * no link, and a line break stays one.
 */

it('reads headings, lists, links, emphasis and tables', function () {
    $html = PageMarkdown::toHtml("## Your rights\n\n- **Access**: see [the contact page](/contact).\n- Deletion\n\n| Name | How long |\n|---|---|\n| locale | 1 year |")->toHtml();

    expect($html)->toContain('<h2>Your rights</h2>')
        ->toContain('<li><strong>Access</strong>: see <a href="/contact">the contact page</a>.</li>')
        ->toContain('<th>Name</th>')
        ->toContain('<td>1 year</td>');
});

it('strips any HTML and makes no link of a script or data address', function () {
    $html = PageMarkdown::toHtml("<script>alert(1)</script>\n\n<b onclick=\"x()\">bold</b>\n\n[click](javascript:alert(1)) [data](data:text/html;base64,PHNjcmlwdD4=)")->toHtml();

    expect($html)->not->toContain('<script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:')
        ->not->toContain('data:text/html');
});

it('keeps a line break a line break, as the pages showed plain text before', function () {
    expect(PageMarkdown::toHtml("First line\nSecond line")->toHtml())->toBe("<p>First line<br>\nSecond line</p>\n");
});

it('shows an image as its words, never fetched from another site', function () {
    expect(PageMarkdown::toHtml('See ![a tracking pixel](https://elsewhere.example/p.gif) here.')->toHtml())->toBe("<p>See a tracking pixel here.</p>\n");
});

it('keeps every word of an image description, emphasised or code', function () {
    expect(PageMarkdown::toHtml('![**Important** `notice` <b>here</b>](https://elsewhere.example/p.gif)')->toHtml())->toBe("<p>Important notice here</p>\n");
});
