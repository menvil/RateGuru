<?php

use App\Support\SiteOrigin;

it('names the site as a browser does', function (string $address, string $origin) {
    config(['app.url' => $address]);

    expect(SiteOrigin::current())->toBe($origin);
})->with([
    ['https://example.com', 'https://example.com'],
    ['https://Example.COM/a/page', 'https://example.com'],
    ['https://example.com:443', 'https://example.com'],
    ['http://example.com:80', 'http://example.com'],
    ['http://localhost:8000', 'http://localhost:8000'],
    ['https://example.com:80', 'https://example.com:80'],
]);
