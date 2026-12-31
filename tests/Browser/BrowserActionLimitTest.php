<?php

use Illuminate\Support\Facades\Route;
use Pest\Browser\Playwright\Client;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Browser\Support\TimeLimitedPlaywrightConnection;

/*
 * What a test asks of the browser ends: without a limit a click on something
 * that never appears held the whole suite until its job was stopped, and
 * nothing said where.
 */
it('gives up on an element that never appears', function () {
    Route::get('/a-page-with-one-button', fn (): string => '<!doctype html><title>One button</title><button id="there">There</button>');
    $page = visit('/a-page-with-one-button')->click('#there');
    // Every browser test has the limit, the first of a process too; a short one, to see it end.
    expect((new ReflectionProperty(Client::class, 'websocketConnection'))->getValue(Client::instance()))->toBeInstanceOf(TimeLimitedPlaywrightConnection::class);
    limitBrowserActions(500);

    try {
        expect(fn () => $page->click('#never-there'))->toThrow(ExpectationFailedException::class, 'Timeout 500ms exceeded');
    } finally {
        // Closing the page has the usual time.
        limitBrowserActions();
    }
});
