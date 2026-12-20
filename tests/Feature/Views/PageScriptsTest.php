<?php

use App\Models\ProjectSettings;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;

/*
 * The scripts a page loads, as its head names them: the site's bundle, with
 * Livewire and Alpine in it, on every page — never Livewire's own script
 * beside it — and what only some pages run there too, so a page wire:navigate
 * brings in has it before Alpine draws it: push.js where the page offers
 * notifications or the app, or is the Notifications page; games.js on a game.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
});

/** @return array{head: list<string>, body: list<string>, config: int, styles: bool} the scripts of the page at $address */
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

it('loads push.js where the page offers notifications, and on the Notifications page whatever is offered', function () {
    expect(pageScriptsAt('/notifications')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js'])
        ->and(pageScriptsAt('/')['head'])->not->toContain('resources/js/push.js');

    pushReady();

    expect(pageScriptsAt('/')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js'])
        ->and(pageScriptsAt('/notifications')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js']);

    // Once only, though the asking window and the offer to install are both drawn.
    $this->actingAs(User::factory()->create());

    expect(pageScriptsAt('/notifications')['head'])->toBe(['resources/js/app.js', 'resources/js/push.js']);
});

it('loads games.js on a game page only', function () {
    $slug = liveGame(publishableGameDraft(2))->game->slug;

    expect(pageScriptsAt('/games/'.$slug)['head'])->toBe(['resources/js/app.js', 'resources/js/games.js'])
        ->and(pageScriptsAt('/')['head'])->toBe(['resources/js/app.js']);
});
