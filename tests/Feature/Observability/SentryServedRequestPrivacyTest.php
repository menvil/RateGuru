<?php

use App\Support\Observability\SentryPrivacy;
use Illuminate\Http\Request;
use Sentry\Breadcrumb;
use Sentry\Event;

/*
 * The request being served reaches Sentry as far as its route — the route's
 * template for its path — without its query string, fragment, referring page
 * or body, and a Livewire breadcrumb without what its component held: a
 * network's click ID, a reset link's token, a comment's text or a contact
 * message would ride there with an error.
 */

it('sends an error without the query string or fragment of the request being served, keeping its path and method', function () {
    $event = Event::createEvent();
    $event->setRequest(['url' => 'https://tits.example/password/reset/abc?email=ada%40example.invalid#top', 'method' => 'POST', 'query_string' => 'email=ada%40example.invalid', 'data' => ['comment' => 'Hello']]);

    expect(SentryPrivacy::beforeSend($event)->getRequest())->toBe(['url' => 'https://tits.example/password/reset/abc', 'method' => 'POST']);
});

it('sends a transaction without the query string of the request being served', function () {
    $event = Event::createTransaction();
    $event->setRequest(['url' => 'https://tits.example/games/taste?rg_src=exo&cid=CLICK-ID', 'method' => 'GET', 'query_string' => 'rg_src=exo&cid=CLICK-ID']);

    expect(SentryPrivacy::beforeSendTransaction($event)->getRequest())->toBe(['url' => 'https://tits.example/games/taste', 'method' => 'GET']);
});

it('leaves an event with no request as it is', function () {
    $event = Event::createEvent();

    expect(SentryPrivacy::beforeSend($event)->getRequest())->toBe([]);
});

it('is built never to read a request’s body', function () {
    expect(config('sentry.max_request_body_size'))->toBe('never');
});

it('sends the matched route’s template for the path, never a token in it, and never the referring page', function () {
    $request = Request::create('https://tits.example/reset-password/SECRET-TOKEN?email=ada%40example.invalid');
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    app()->instance('request', $request);
    $event = Event::createEvent();
    $event->setRequest(['url' => 'https://tits.example/reset-password/SECRET-TOKEN?email=ada%40example.invalid', 'method' => 'GET', 'headers' => ['Referer' => 'https://tits.example/games/taste?cid=CLICK-ID', 'User-Agent' => 'Mozilla/5.0']]);

    expect(SentryPrivacy::beforeSend($event)->getRequest())->toBe(['url' => 'https://tits.example/reset-password/{token}', 'method' => 'GET', 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
});

it('sends a transaction’s own address as its route’s template', function () {
    $request = Request::create('https://tits.example/reset-password/SECRET-TOKEN');
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    app()->instance('request', $request);
    $event = Event::createTransaction();
    $event->setContext('trace', ['op' => 'http.server', 'data' => ['url' => '/reset-password/SECRET-TOKEN', 'http.request.method' => 'GET']]);

    expect(SentryPrivacy::beforeSendTransaction($event)->getContexts()['trace']['data'])->toBe(['url' => '/reset-password/{token}', 'http.request.method' => 'GET']);
});

it('sends an error without the address its trace carries, as an unsampled request’s transaction leaves it on the scope', function () {
    $request = Request::create('https://tits.example/reset-password/SECRET-TOKEN?email=ada%40example.invalid');
    $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
    app()->instance('request', $request);
    $event = Event::createEvent();
    $event->setContext('trace', ['trace_id' => str_repeat('a', 32), 'span_id' => str_repeat('b', 16), 'op' => 'http.server', 'data' => ['url' => '/reset-password/SECRET-TOKEN?email=ada%40example.invalid', 'http.request.method' => 'GET']]);

    expect(SentryPrivacy::beforeSend($event)->getContexts()['trace']['data'])->toBe(['url' => '/reset-password/{token}', 'http.request.method' => 'GET']);
});

it('sends a Livewire breadcrumb without what its component held', function () {
    $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'livewire', 'Component hydrated: comment-form', ['body' => 'A comment typed in', 'search' => 'a search']);

    $sent = SentryPrivacy::beforeBreadcrumb($breadcrumb);

    expect($sent->getMetadata())->toBe([])
        ->and($sent->getMessage())->toBe('Component hydrated: comment-form');
});
