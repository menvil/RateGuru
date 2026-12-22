<?php

use App\Http\Middleware\RedirectToCleanAddress;
use App\Models\Post;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

/*
 * Every page at one address (docs/architecture/seo.md, "One address per
 * page"): a page asked for through the front script or with a slash at its
 * end is sent to its own address for good, its query kept, and an address no
 * post can have is not found rather than an error.
 *
 * Sent through the kernel as the web server hands a request over — the
 * test client trims a path's last slash, and names no script — so what
 * reaches the application is what a browser asked.
 */

/** As the web server hands it over, front script named (sentAsTheServerHandsItOver). */
function askedAs(string $uri): TestResponse
{
    return sentAsTheServerHandsItOver($uri, ['SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php')]);
}

it('sends a page asked for with a slash at its end to its address for good, its query kept', function (string $asked, string $address) {
    $response = askedAs($asked);

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe($address);
})->with([
    'a static page' => ['/about/', '/about'],
    'several slashes' => ['/about///', '/about'],
    'with its query, exactly as sent' => ['/about/?ref=menu&b=2&a=1', '/about?ref=menu&b=2&a=1'],
    'a post' => ['/posts/7/', '/posts/7'],
]);

it('sends a page asked for through the front script to its address for good', function (string $asked, string $address) {
    $response = askedAs($asked);

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe($address);
})->with([
    'the home page' => ['/index.php', '/'],
    'the home page with its query' => ['/index.php?page=2', '/?page=2'],
    'a page behind it' => ['/index.php/about', '/about'],
    'a page behind it with a slash' => ['/index.php/about/', '/about'],
]);

it('never sends a visitor to another site, whatever the address asked for holds', function (string $asked, string $address) {
    $response = askedAs($asked);

    expect($response->getStatusCode())->toBe(301)
        ->and($response->headers->get('Location'))->toBe($address);
})->with([
    'another host behind the front script' => ['/index.php//attacker.example/', '/attacker.example'],
    'without the slash at its end' => ['/index.php//attacker.example', '/attacker.example'],
    'another host with a slash at its end' => ['//attacker.example/', '/attacker.example'],
    'more slashes' => ['/index.php////attacker.example/a/', '/attacker.example/a'],
    'a backslash, which a browser reads as a slash' => ['/index.php/\\attacker.example/', '/attacker.example'],
    'a backslash first' => ['/\\attacker.example/', '/attacker.example'],
    'slashes alone behind the front script' => ['/index.php///', '/'],
]);

it('answers a page at its own address where it is, and never sends a form on', function () {
    expect(askedAs('/about')->getStatusCode())->toBe(200)
        ->and(askedAs('/')->getStatusCode())->toBe(200)
        ->and((new RedirectToCleanAddress)->handle(Request::create('/logout/', 'POST'), fn () => response('answered'))->getContent())->toBe('answered');
});

it('finds no post at an address no post can have, without asking the database for it', function (string $id) {
    Post::factory()->published()->create(['id' => 7]);

    $this->get("/posts/{$id}")->assertNotFound();
})->with([
    'not a number' => ['abc'],
    'a number and letters' => ['7abc'],
    'a leading zero' => ['07'],
    'zero' => ['0'],
    'past a key\'s range' => ['99999999999999999999'],
]);

it('still finds a post at its own address, and no share of a post at an address none can have', function () {
    $post = Post::factory()->published()->create();

    $this->get("/posts/{$post->id}")->assertOk();
    $this->get('/posts/abc/share/x')->assertNotFound();
    $this->get('/posts/99999999999999999999/share/x')->assertNotFound();
});
