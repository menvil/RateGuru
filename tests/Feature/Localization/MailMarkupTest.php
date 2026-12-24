<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;

/*
 * What a letter is made of. A mail program draws its own share of HTML and
 * leaves the rest out, so a letter asks only for what it cannot do without.
 */

it('links the button plainly, for a letter shown in a closed frame opens no new window', function () {
    $body = renderedMail(new ResetPassword('a-token'), User::factory()->create())['body'];
    $letter = new DOMDocument;
    $letter->loadHTML($body, LIBXML_NOERROR);
    $links = collect($letter->getElementsByTagName('a'))->filter(fn (DOMElement $link): bool => str_contains($link->getAttribute('href'), '/reset-password/a-token'));

    // The button, and the same address written out under it.
    expect($links)->toHaveCount(2)
        ->and($links->map(fn (DOMElement $link): string => $link->getAttribute('href'))->unique())->toHaveCount(1)
        ->and($body)->not->toContain('target=');
});

it('styles a letter with nothing that many mail programs leave out', function (string $property) {
    $body = renderedMail(new ResetPassword('a-token'), User::factory()->create())['body'];
    preg_match_all('/ style="([^"]*)"/', $body, $styles);

    expect($styles[1])->not->toBeEmpty()
        ->and(implode(';', $styles[1]))->not->toMatch('/(^|[;\s])'.$property.'\s*:/');
})->with(['position', 'float', 'overflow', 'overflow-wrap', 'word-wrap', 'box-shadow', 'max-width']);

it('breaks a word longer than the line, and the address under the button anywhere', function () {
    expect(renderedMail(new ResetPassword('a-token'), User::factory()->create())['body'])
        ->toMatch('/<td class="content-cell" style="[^"]*word-break: break-word/')
        ->toMatch('/<span class="break-all" style="[^"]*word-break: break-all/');
});
