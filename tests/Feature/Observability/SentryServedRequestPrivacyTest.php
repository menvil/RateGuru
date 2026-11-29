<?php

use App\Support\Observability\SentryPrivacy;
use Sentry\Event;

/*
 * The request being served reaches Sentry without its query string, fragment
 * or body: a network's click ID, a reset link's token, a comment's text or a
 * contact message would ride there with an error.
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
