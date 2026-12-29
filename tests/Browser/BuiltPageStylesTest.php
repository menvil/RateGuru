<?php

/*
 * The styles a page writes in (App\Support\Assets\InlineStyles), from the
 * build this suite runs on: the one suite that has one. Every page carries
 * them whole, so they stay small. Past PAGE_STYLES_LIMIT a stylesheet has
 * pulled in what no public page draws, such as the administration's theme.
 * Every file they name is one of the build, at its full address.
 */

const PAGE_STYLES_LIMIT = 200 * 1024;

// Compiled aside, not beside the checkout's compiled views.
beforeEach(fn () => inlineStylesCompiledIn());

it('keeps the styles every page writes in small', function () {
    $slug = liveGame(publishableGameDraft(1))->game->slug;

    foreach (['the feed' => ['/', 1], 'a game' => ['/games/'.$slug, 2]] as $page => [$address, $count]) {
        $styles = pageStylesIn($this->get($address)->assertOk()->getContent());
        $length = strlen(implode('', $styles['styles']));

        expect($styles['styles'])->toHaveCount($count, "{$page} writes in the site’s styles, and a game’s after them")
            ->and($styles['sheets'])->toBe([])
            ->and($length)->toBeLessThan(PAGE_STYLES_LIMIT, "{$page} writes in {$length} bytes of styles");
    }
});

it('names every file its styles name by its full address, a file of this build', function () {
    $styles = implode('', pageStylesIn($this->get('/')->assertOk()->getContent())['styles']);
    preg_match_all('~url\(\s*["\']?(?!data:)([^"\')\s]+)~', $styles, $found);

    expect($found[1])->not->toBeEmpty()
        ->and($styles)->not->toContain('@import');

    foreach ($found[1] as $address) {
        $path = (string) parse_url($address, PHP_URL_PATH);

        expect(parse_url($address, PHP_URL_HOST))->not->toBeNull("{$address} names no host")
            ->and($path)->toStartWith('/build/assets/')
            ->and(public_path(ltrim($path, '/')))->toBeFile();
    }
});
