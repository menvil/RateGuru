<?php

use App\Models\ProjectSettings;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;

/*
 * The scripts a page loads, as its head names them: the site's bundle, with
 * Livewire and Alpine in it, on every page — never Livewire's own script
 * beside it — and what only some pages run there too, so a page wire:navigate
 * brings in has it before Alpine draws it: push.js where the page offers
 * notifications or the app, or is where they are set; games.js on a game.
 * And its styles: the site's on every page, a game's own after them where a
 * game is drawn — links through the dev server, as read here; written into
 * the page from a build (PageStylesTest).
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

/** @return array{head: list<string>, body: list<string>, config: int, styles: bool, sheets: list<string>} the scripts and styles of the page at $address */
function pageScriptsAt(string $address): array
{
    $html = throughViteDevServer(fn () => test()->get($address)->assertOk()->getContent());
    $document = HTMLDocument::createFromString($html);
    // The entries, without the dev server's own client, which it adds before each.
    $sources = fn (string $selector): array => array_values(array_filter(array_map(
        fn (Element $script): string => str_replace('http://vite.test/', '', $script->getAttribute('src')),
        iterator_to_array($document->querySelectorAll($selector)),
    ), fn (string $source): bool => $source !== '@vite/client'));

    return [
        'head' => $sources('head script[src]'),
        'body' => $sources('body script[src]'),
        'config' => substr_count($html, 'window.livewireScriptConfig = '),
        // Livewire's own rules, wire:loading and wire:cloak among them, in the head.
        'styles' => str_contains((string) $document->head?->innerHTML, '[wire\:cloak'),
        // The bundles' stylesheets in the head, in the order they apply.
        'sheets' => array_values(array_map(
            fn (Element $link): string => str_replace('http://vite.test/', '', $link->getAttribute('href')),
            array_filter(
                iterator_to_array($document->querySelectorAll('head link[rel="stylesheet"]')),
                fn (Element $link): bool => str_starts_with((string) $link->getAttribute('href'), 'http://vite.test/'),
            ),
        )),
    ];
}

it('loads the site’s bundle and no script of Livewire’s own, on the site’s pages and the sign-in page', function (string $address) {
    $scripts = pageScriptsAt($address);

    expect($scripts['head'])->toBe(['resources/js/app.js'])
        ->and($scripts['body'])->toBe([])
        ->and($scripts['config'])->toBe(1)
        ->and($scripts['styles'])->toBeTrue();
})->with([
    'the feed' => '/',
    'the about page' => '/about',
    'the sign-in page' => '/login',
]);

it('loads push.js where the page offers notifications, and where they are set whatever is offered', function () {
    expect(pageScriptsAt('/notifications')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js'])
        ->and(pageScriptsAt('/')['head'])->not->toContain('resources/js/push.js');

    pushReady();

    expect(pageScriptsAt('/')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js'])
        ->and(pageScriptsAt('/notifications')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js']);

    // Once only, though the asking window and the offer to install are both drawn.
    $this->actingAs(User::factory()->create());

    expect(pageScriptsAt('/profile')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js']);
});

it('loads games.js on a game page only', function () {
    $slug = liveGame(publishableGameDraft(2))->game->slug;

    expect(pageScriptsAt('/games/'.$slug)['head'])->toBe(['resources/js/app.js', 'resources/js/games.js'])
        ->and(pageScriptsAt('/')['head'])->toBe(['resources/js/app.js']);
});

it('loads the site’s styles on every page, and a game’s own after them only where a game is drawn', function () {
    $slug = liveGame(publishableGameDraft(1))->game->slug;
    $site = ['resources/css/app.css'];
    $game = ['resources/css/app.css', 'resources/css/game.css'];

    expect(pageScriptsAt('/games/'.$slug)['sheets'])->toBe($game)
        ->and(pageScriptsAt("/games/{$slug}/v1/oracle")['sheets'])->toBe($game)
        ->and(pageScriptsAt('/')['sheets'])->toBe($site)
        ->and(pageScriptsAt('/about')['sheets'])->toBe($site)
        ->and(pageScriptsAt('/login')['sheets'])->toBe($site);
});

it('lets a game’s component bring the game’s styles itself, once a page, on whatever page shows it', function () {
    $html = throughViteDevServer(fn (): string => Blade::render(<<<'BLADE'
        <x-games.headline text="One" />
        <x-games.headline text="Two" size="question" as="h2" />
        @stack('page-styles')
        BLADE));

    expect(substr_count($html, 'http://vite.test/resources/css/game.css'))->toBe(1);
});
