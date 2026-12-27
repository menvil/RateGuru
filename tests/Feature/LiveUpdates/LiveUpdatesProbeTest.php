<?php

use App\Support\LiveUpdates\LiveUpdateKeys;
use App\Support\LiveUpdates\LiveUpdatesProbe;
use App\Support\LiveUpdates\LiveUpdatesTrouble;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Str;

/*
 * How the live-updates service is, as the site sees it (docs/architecture/live-updates.md, "How it is doing").
 */

beforeEach(function () {
    $this->sent = new ArrayObject;
});

it('says how many of the site’s pages are connected', function () {
    allowLiveUpdates();
    liveServiceAnswers($this->sent, new Response(200, body: '{"connections":7}'));

    $reading = app(LiveUpdatesProbe::class)->read();

    expect($reading->on)->toBeTrue()
        ->and($reading->answered())->toBeTrue()
        ->and($reading->connections)->toBe(7)
        ->and($reading->trouble)->toBeNull()
        ->and($reading->milliseconds)->toBeLessThan(1000)
        ->and($this->sent[0]['request']->getUri()->getPath())->toBe('/apps/'.LiveUpdateKeys::of(config('app.key'))->key.'/connections');
});

it('asks nothing while live updates are off', function () {
    liveServiceAnswers($this->sent);

    $reading = app(LiveUpdatesProbe::class)->read();

    expect([$reading->on, $reading->answered(), $reading->connections, $reading->trouble])->toBe([false, false, null, null])
        ->and($this->sent)->toHaveCount(0);
});

it('says why the service does not say, and never throws', function (mixed $answer, LiveUpdatesTrouble $trouble) {
    allowLiveUpdates();
    liveServiceAnswers($this->sent, $answer);

    $reading = app(LiveUpdatesProbe::class)->read();

    expect($reading->on)->toBeTrue()
        ->and($reading->answered())->toBeFalse()
        ->and($reading->connections)->toBeNull()
        ->and($reading->trouble)->toBe($trouble);
})->with([
    'another APP_KEY signed the service in' => [fn () => new Response(401, body: 'Authentication signature invalid.'), LiveUpdatesTrouble::Keys],
    'a site it does not know' => [fn () => new Response(404, body: 'No matching application'), LiveUpdatesTrouble::Keys],
    'its own failure' => [fn () => new Response(500, body: 'Internal server error.'), LiveUpdatesTrouble::Unexpected],
    'somebody else at its address' => [fn () => new Response(200, body: '<html>'), LiveUpdatesTrouble::Unexpected],
    'an answer with no number' => [fn () => new Response(200, body: '{}'), LiveUpdatesTrouble::Unexpected],
]);

it('tells a service that is not there from one that does not answer', function () {
    allowLiveUpdates();
    config(['live_updates.client_options.timeout' => 0.3]);

    // A port taken and answered by nobody: the connection is made and nothing comes.
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    config(['live_updates.port' => (int) Str::afterLast((string) stream_socket_get_name($silent, false), ':')]);
    $reading = app(LiveUpdatesProbe::class)->read();
    expect($reading->trouble)->toBe(LiveUpdatesTrouble::Timeout)
        ->and($reading->milliseconds)->toBeGreaterThanOrEqual(290);

    fclose($silent);
    expect(app(LiveUpdatesProbe::class)->read()->trouble)->toBe(LiveUpdatesTrouble::Refused);
});
