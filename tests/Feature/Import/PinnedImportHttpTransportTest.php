<?php

use App\Exceptions\Import\ImportFetchException;
use App\Support\Import\ImportFetchPolicy;
use App\Support\Import\ImportTransportResponse;
use App\Support\Import\PinnedImportHttpTransport;
use App\Support\Import\ResolvedImportTarget;
use App\Support\Import\UrlImportValidator;
use GuzzleHttp\Handler\CurlFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// ---------------------------------------------------------------------
// Part 1: request construction, verified via Http::fake()'s option-
// inspecting callback form (no real network — this only checks what
// PinnedImportHttpTransport asks Guzzle/curl to do).
// ---------------------------------------------------------------------

it('pins the connection via CURLOPT_RESOLVE to host:port:ip, never touches TLS verification, and disables transparent decompression', function () {
    $seenOptions = null;

    Http::fake(function ($request, $options) use (&$seenOptions) {
        $seenOptions = $options;

        return Http::response('ok', 200);
    });

    $transport = new PinnedImportHttpTransport;
    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');
    $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    expect($seenOptions['curl'][CURLOPT_RESOLVE])->toBe(['example.com:443:93.184.216.34'])
        ->and($seenOptions['decode_content'])->toBeFalse()
        // Never explicitly disabled anywhere -- Guzzle/Laravel's own default
        // (true) is what's in effect here.
        ->and($seenOptions['verify'] ?? true)->toBeTrue()
        ->and(isset($seenOptions['on_headers']))->toBeTrue()
        // The pin is the only raw curl option: Guzzle refuses the raw progress options, so the cap goes through its own.
        ->and(array_keys($seenOptions['curl']))->toBe([CURLOPT_RESOLVE])
        ->and($seenOptions['progress'])->toBeCallable();
});

it('pins a plain http address on its own port, as the validator resolved it', function () {
    bindFakeHostResolver();

    $target = app(UrlImportValidator::class)->validate('http://example.com/photo.jpg');

    expect(PinnedImportHttpTransport::curlOptions($target, streaming: false))->toBe([CURLOPT_RESOLVE => ['example.com:80:93.184.216.34']]);
});

it('asks as a browser following a link does, so a site that answers anything else with an error answers it', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://www.facebook.com/reel/1'])]);
    $target = new ResolvedImportTarget(url: 'https://www.facebook.com/share/r/1cNu51Ui5A/', scheme: 'https', host: 'www.facebook.com', port: 443, ip: '157.240.2.35');

    (new PinnedImportHttpTransport)->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    Http::assertSent(fn ($request): bool => $request->hasHeader('Sec-Fetch-Mode', 'navigate'));
});

it('asks for the transfer to stop the moment the body passes the cap, and not before', function () {
    $seenOptions = null;

    Http::fake(function ($request, $options) use (&$seenOptions) {
        $seenOptions = $options;

        return Http::response('ok', 200);
    });

    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');
    (new PinnedImportHttpTransport)->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    expect(($seenOptions['progress'])(0, 1000, 0, 0))->toBeFalse()
        ->and(($seenOptions['progress'])(0, 1001, 0, 0))->toBeTrue();
});

it('explicitly disables proxying, so an ambient http_proxy/https_proxy environment variable can never route the request through a proxy', function () {
    // Without this, Guzzle's own proxy resolution (CurlFactory::
    // resolveProxy()) falls back to reading environment variables the
    // moment no "proxy" request option is set at all — and per curl's own
    // documentation, once a proxy is in play *the proxy* performs the
    // destination's DNS resolution, not this machine, making
    // CURLOPT_RESOLVE below silently ineffective. Verified for real
    // end-to-end in Part 3 ("bypasses an ambient http_proxy environment
    // variable").
    $seenOptions = null;

    Http::fake(function ($request, $options) use (&$seenOptions) {
        $seenOptions = $options;

        return Http::response('ok', 200);
    });

    $transport = new PinnedImportHttpTransport;
    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');
    $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    expect($seenOptions['proxy'])->toBe('');
});

it('keeps proxying explicitly disabled and CURLOPT_RESOLVE intact even with HTTPS_PROXY/ALL_PROXY set in the environment', function () {
    $originalHttpsProxy = getenv('HTTPS_PROXY');
    $originalAllProxy = getenv('ALL_PROXY');

    putenv('HTTPS_PROXY=http://127.0.0.1:9');
    putenv('ALL_PROXY=http://127.0.0.1:9');

    try {
        $seenOptions = null;

        Http::fake(function ($request, $options) use (&$seenOptions) {
            $seenOptions = $options;

            return Http::response('ok', 200);
        });

        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');
        $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

        expect($seenOptions['proxy'])->toBe('')
            ->and($seenOptions['curl'][CURLOPT_RESOLVE])->toBe(['example.com:443:93.184.216.34']);
    } finally {
        $originalHttpsProxy === false ? putenv('HTTPS_PROXY') : putenv("HTTPS_PROXY={$originalHttpsProxy}");
        $originalAllProxy === false ? putenv('ALL_PROXY') : putenv("ALL_PROXY={$originalAllProxy}");
    }
});

it('fails closed instead of proceeding when the cURL extension is unavailable, without ever attempting the request', function () {
    // Without ext-curl, Guzzle's handler selection silently falls back to
    // its pure-PHP StreamHandler, which has no concept of the "curl"
    // request option at all -- CURLOPT_RESOLVE (the pin the whole DNS-
    // rebinding fix relies on) would be silently ignored, and the stream
    // context would perform its own, uncontrolled DNS lookup of the
    // hostname instead. This must fail loudly and immediately rather than
    // ever letting that substitution happen invisibly.
    Http::fake(); // if the request layer is ever reached, assertNothingSent() below catches it

    $transport = new PinnedImportHttpTransport(curlAvailabilityCheck: fn (): bool => false);
    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');

    expect(fn () => $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2)))
        ->toThrow(ImportFetchException::class);

    Http::assertNothingSent();
});

it('proceeds normally when the cURL extension is available (the real, unmocked check)', function () {
    Http::fake(['example.com/*' => Http::response('ok', 200)]);

    $transport = new PinnedImportHttpTransport;
    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');

    $response = $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    expect($response->status)->toBe(200);
});

it('never sets CURLOPT_SSL_VERIFYPEER or CURLOPT_SSL_VERIFYHOST', function () {
    $seenOptions = null;

    Http::fake(function ($request, $options) use (&$seenOptions) {
        $seenOptions = $options;

        return Http::response('ok', 200);
    });

    $transport = new PinnedImportHttpTransport;
    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');
    $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    expect(array_key_exists(CURLOPT_SSL_VERIFYPEER, $seenOptions['curl'] ?? []))->toBeFalse()
        ->and(array_key_exists(CURLOPT_SSL_VERIFYHOST, $seenOptions['curl'] ?? []))->toBeFalse();
});

it('disables redirect-following at the transport level, since SafeImportHttpClient owns redirect handling itself', function () {
    $seenOptions = null;

    Http::fake(function ($request, $options) use (&$seenOptions) {
        $seenOptions = $options;

        return Http::response('', 302, ['Location' => 'https://elsewhere.example/']);
    });

    $transport = new PinnedImportHttpTransport;
    $target = new ResolvedImportTarget(url: 'https://example.com/page', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');
    $response = $transport->get($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2));

    expect($seenOptions['allow_redirects'])->toBeFalse()
        ->and($response->status)->toBe(302);
});

// ---------------------------------------------------------------------
// Part 2: byte-cap enforcement via Http::fake() — exercises the final,
// exact strlen() check (the source of truth for anything that isn't a
// genuinely large streaming response, which Part 3 below covers for real).
// ---------------------------------------------------------------------

function fakeTransportResponse(string $body, array $headers = []): ImportTransportResponse
{
    Http::fake(['example.com/*' => Http::response($body, 200, $headers)]);

    $transport = new PinnedImportHttpTransport;
    $target = new ResolvedImportTarget(url: 'https://example.com/asset', scheme: 'https', host: 'example.com', port: 443, ip: '93.184.216.34');

    return $transport->get($target, new ImportFetchPolicy(maxBytes: 100, timeoutSeconds: 5, connectTimeoutSeconds: 2));
}

it('succeeds when Content-Length and the actual body are both below the cap', function () {
    $response = fakeTransportResponse(str_repeat('a', 50), ['Content-Length' => 50]);

    expect($response->body)->toHaveLength(50);
});

// An honest, oversized Content-Length with a small actual body can't be
// meaningfully tested through Http::fake(): its stub handler never invokes
// on_headers at all (only the "sink" option gets any special handling —
// see PinnedImportHttpTransport's own docblock), so that early-reject path
// only ever runs against a real transfer. Covered for real in Part 3 below
// ("rejects an honestly oversized Content-Length before the body is read").

it('succeeds with no Content-Length header at all when the body is within the cap', function () {
    $response = fakeTransportResponse(str_repeat('a', 50));

    expect($response->body)->toHaveLength(50);
});

it('succeeds at exactly the byte limit', function () {
    $response = fakeTransportResponse(str_repeat('a', 100));

    expect($response->body)->toHaveLength(100);
});

it('rejects at exactly one byte over the limit', function () {
    expect(fn () => fakeTransportResponse(str_repeat('a', 101)))
        ->toThrow(ImportFetchException::class);
});

it('rejects a lying Content-Length that understates the actual body size', function () {
    // Content-Length says 10 (within cap), the real body is 200 bytes --
    // the final exact check catches what the honest-Content-Length early
    // check structurally cannot.
    expect(fn () => fakeTransportResponse(str_repeat('a', 200), ['Content-Length' => 10]))
        ->toThrow(ImportFetchException::class);
});

it('rejects an oversized body carrying a malformed, non-numeric Content-Length header', function () {
    // (int) cast on a non-numeric string is 0, so this falls straight
    // through to the exact body-size check instead of crashing.
    expect(fn () => fakeTransportResponse(str_repeat('a', 200), ['Content-Length' => 'not-a-number']))
        ->toThrow(ImportFetchException::class);
});

it('succeeds for a within-cap body carrying a malformed, non-numeric Content-Length header', function () {
    $response = fakeTransportResponse(str_repeat('a', 50), ['Content-Length' => 'not-a-number']);

    expect($response->body)->toHaveLength(50);
});

it('rejects a chunked-style oversized body with no Content-Length header', function () {
    expect(fn () => fakeTransportResponse(str_repeat('a', 5000)))
        ->toThrow(ImportFetchException::class);
});

// ---------------------------------------------------------------------
// Part 3: real local-loopback HTTP server — the only way to genuinely
// exercise curl's own CURLOPT_RESOLVE pinning, on_headers, and the
// progress callback's mid-stream abort (all bypassed entirely by
// Http::fake(), see PinnedImportHttpTransport's own docblock). Never touches the real
// Internet or DNS: 127.0.0.1 only, and the pinned hostname doesn't exist
// in DNS at all — the request only succeeds because of the pin.
// ---------------------------------------------------------------------

/**
 * A second, independent loopback server standing in for an
 * environment-configured egress proxy — deliberately serving content
 * unmistakably different from startLoopbackFixtureServer()'s own router.php,
 * so a response body match/mismatch definitively proves whether the request
 * actually reached this "proxy" or went straight to the real target.
 *
 * @return array{0: resource, 1: int, 2: string} process handle, port, docroot
 */
function startTrapProxyServer(): array
{
    $docroot = sys_get_temp_dir().'/import-transport-proxy-trap-'.uniqid('', true);
    mkdir($docroot, 0o755, true);

    file_put_contents($docroot.'/router.php', <<<'PHP'
<?php
echo 'PROXY-TRAP-WAS-HIT-MARKER';
PHP);

    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    if ($probe === false) {
        throw new RuntimeException("Failed to reserve a loopback port: {$errstr}");
    }

    $port = (int) explode(':', stream_socket_get_name($probe, false))[1];
    fclose($probe);

    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docroot],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );

    if ($process === false) {
        throw new RuntimeException('Failed to start the trap proxy server.');
    }

    $deadline = microtime(true) + 3.0;

    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

        if ($conn !== false) {
            fclose($conn);

            return [$process, $port, $docroot];
        }

        usleep(50_000);
    }

    throw new RuntimeException('Trap proxy server never started listening.');
}

it('pins a genuinely unresolvable hostname to the loopback server and still sends the original Host header, real curl end to end', function () {
    $server = startLoopbackFixtureServer();
    [, $port] = $server;

    try {
        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(
            url: "http://definitely-nonexistent-hostname.invalid:{$port}/router.php?mode=echo",
            scheme: 'http',
            host: 'definitely-nonexistent-hostname.invalid',
            port: $port,
            ip: '127.0.0.1',
        );

        $response = $transport->get($target, new ImportFetchPolicy(maxBytes: 10_000, timeoutSeconds: 5, connectTimeoutSeconds: 3));

        expect($response->status)->toBe(200)
            ->and($response->body)->toContain("Host header seen: definitely-nonexistent-hostname.invalid:{$port}");
    } finally {
        stopLoopbackFixtureServer($server);
    }
});

it('bypasses an ambient http_proxy environment variable and connects directly to the pinned target, real curl end to end', function () {
    $target = startLoopbackFixtureServer();
    $trap = startTrapProxyServer();
    [, $targetPort] = $target;
    [, $trapPort] = $trap;

    $originalProxy = getenv('http_proxy');
    // Simulates an operationally-configured egress proxy -- exactly the
    // ambient condition that would otherwise route this request through a
    // proxy performing its own, uncontrolled DNS resolution instead of
    // honoring CURLOPT_RESOLVE.
    putenv("http_proxy=http://127.0.0.1:{$trapPort}");

    try {
        $transport = new PinnedImportHttpTransport;
        $importTarget = new ResolvedImportTarget(
            url: "http://127.0.0.1:{$targetPort}/router.php?mode=echo",
            scheme: 'http',
            host: '127.0.0.1',
            port: $targetPort,
            ip: '127.0.0.1',
        );

        $response = $transport->get($importTarget, new ImportFetchPolicy(maxBytes: 10_000, timeoutSeconds: 5, connectTimeoutSeconds: 3));

        expect($response->body)->toContain('Host header seen:')
            ->and($response->body)->not->toContain('PROXY-TRAP-WAS-HIT-MARKER');
    } finally {
        $originalProxy === false ? putenv('http_proxy') : putenv("http_proxy={$originalProxy}");
        stopLoopbackFixtureServer($target);
        stopLoopbackFixtureServer($trap);
    }
});

it('aborts a genuinely large streaming response well before it finishes, instead of buffering the whole thing', function () {
    $server = startLoopbackFixtureServer();
    [, $port] = $server;

    try {
        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(url: "http://127.0.0.1:{$port}/router.php?mode=big-stream", scheme: 'http', host: '127.0.0.1', port: $port, ip: '127.0.0.1');

        $start = microtime(true);

        expect(fn () => $transport->get($target, new ImportFetchPolicy(maxBytes: 200_000, timeoutSeconds: 20, connectTimeoutSeconds: 3)))
            ->toThrow(ImportFetchException::class, 'exceeds the 195 KB limit');

        $elapsed = microtime(true) - $start;

        // The fixture would take a long time to fully send ~6.5 GB; aborting
        // well under it (a few seconds, generously) is the whole point.
        expect($elapsed)->toBeLessThan(10.0);
    } finally {
        stopLoopbackFixtureServer($server);
    }
});

it('stops reading a body the moment it passes the cap, instead of waiting for the server to finish sending it', function () {
    $server = startLoopbackFixtureServer();
    [, $port] = $server;

    try {
        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(url: "http://127.0.0.1:{$port}/router.php?mode=stalled-oversized-stream", scheme: 'http', host: '127.0.0.1', port: $port, ip: '127.0.0.1');

        $start = microtime(true);

        expect(fn () => $transport->get($target, new ImportFetchPolicy(maxBytes: 200_000, timeoutSeconds: 25, connectTimeoutSeconds: 3)))
            ->toThrow(ImportFetchException::class, 'exceeds the 195 KB limit');

        $elapsed = microtime(true) - $start;

        // The fixture sends more than the cap at once and then holds the
        // connection for 20s. A transfer that is really stopped at the cap
        // ends in a fraction of a second; one that only notices the cap once
        // the server is done takes all of those 20s.
        expect($elapsed)->toBeLessThan(5.0);
    } finally {
        stopLoopbackFixtureServer($server);
    }
});

it('rejects an honestly oversized Content-Length before the body is read at all, not after a slow server finishes sending it', function () {
    $server = startLoopbackFixtureServer();
    [, $port] = $server;

    try {
        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(url: "http://127.0.0.1:{$port}/router.php?mode=oversized-content-length", scheme: 'http', host: '127.0.0.1', port: $port, ip: '127.0.0.1');

        $start = microtime(true);

        expect(fn () => $transport->get($target, new ImportFetchPolicy(maxBytes: 500, timeoutSeconds: 25, connectTimeoutSeconds: 3)))
            ->toThrow(ImportFetchException::class);

        $elapsed = microtime(true) - $start;

        // The fixture sleeps 20s after sending its headers -- a genuine
        // early reject finishes in a fraction of a second, nowhere near that.
        expect($elapsed)->toBeLessThan(5.0);
    } finally {
        stopLoopbackFixtureServer($server);
    }
});

it('says an error response the cap cut short was too large, rather than letting the error response escape', function () {
    $server = startLoopbackFixtureServer();
    [, $port] = $server;

    try {
        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(url: "http://127.0.0.1:{$port}/router.php?mode=oversized-content-length-error", scheme: 'http', host: '127.0.0.1', port: $port, ip: '127.0.0.1');

        expect(fn () => $transport->get($target, new ImportFetchPolicy(maxBytes: 2048, timeoutSeconds: 25, connectTimeoutSeconds: 3)))
            ->toThrow(ImportFetchException::class, 'exceeds the 2 KB limit');
    } finally {
        stopLoopbackFixtureServer($server);
    }
});

it('maps a real connect/read timeout to ImportFetchException without chaining the raw transport exception, logging safe structured context instead', function () {
    Log::spy();

    $server = startLoopbackFixtureServer();
    [, $port] = $server;

    try {
        $transport = new PinnedImportHttpTransport;
        $target = new ResolvedImportTarget(url: "http://127.0.0.1:{$port}/router.php?mode=sleep-forever", scheme: 'http', host: '127.0.0.1', port: $port, ip: '127.0.0.1');

        $caught = null;

        try {
            $transport->get($target, new ImportFetchPolicy(maxBytes: 10_000, timeoutSeconds: 1, connectTimeoutSeconds: 1));
        } catch (ImportFetchException $e) {
            $caught = $e;
        }

        expect($caught)->not->toBeNull()
            // getPrevious() is always null now -- the raw ConnectionException
            // (whose own message curl fills in with the full request URL) is
            // never chained, since Laravel's default exception logging would
            // walk the chain and print it, bypassing every bit of
            // sanitization on this exception's own message.
            ->and($caught->getPrevious())->toBeNull();

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context) use ($port): bool {
                return $message === 'url_import.connection_failed'
                    && ($context['source_host'] ?? null) === '127.0.0.1'
                    && ($context['operation'] ?? null) === 'fetch'
                    && isset($context['exception_class'])
                    // No full URL, no port, no query string, no raw
                    // transport message anywhere in the logged context.
                    && ! str_contains(json_encode($context), (string) $port);
            })
            ->atLeast()->once();
    } finally {
        stopLoopbackFixtureServer($server);
    }
});

it('maps a connection refused (nothing listening on the pinned IP/port) to ImportFetchException', function () {
    $transport = new PinnedImportHttpTransport;
    // An arbitrary high port on loopback that nothing is bound to.
    $target = new ResolvedImportTarget(url: 'http://127.0.0.1:65533/nope', scheme: 'http', host: '127.0.0.1', port: 65533, ip: '127.0.0.1');

    expect(fn () => $transport->get($target, new ImportFetchPolicy(maxBytes: 10_000, timeoutSeconds: 3, connectTimeoutSeconds: 2)))
        ->toThrow(ImportFetchException::class);
});

it('streams a download with the pin and the trickle limit under their own cURL numbers, each one Guzzle allows', function () {
    $seenOptions = null;

    Http::fake(function ($request, $options) use (&$seenOptions) {
        $seenOptions = $options;

        return Http::response('video bytes', 200);
    });

    $path = tempnam(sys_get_temp_dir(), 'pinned-download');
    $target = new ResolvedImportTarget(url: 'https://video.example.com/a.mp4', scheme: 'https', host: 'video.example.com', port: 443, ip: '93.184.216.34');

    try {
        (new PinnedImportHttpTransport)->download($target, new ImportFetchPolicy(maxBytes: 1000, timeoutSeconds: 5, connectTimeoutSeconds: 2), $path);
    } finally {
        @unlink($path);
    }

    // Spreading these renumbered them: the trickle limit went out as CURLOPT_TLSAUTH_USERNAME,
    // and Guzzle refused every streamed download.
    $allowed = (new ReflectionMethod(CurlFactory::class, 'supportedCurlOptions'))->invoke(null);

    expect($seenOptions['curl'])->toBe([
        CURLOPT_RESOLVE => ['video.example.com:443:93.184.216.34'],
        CURLOPT_LOW_SPEED_LIMIT => 32 * 1024,
        CURLOPT_LOW_SPEED_TIME => 20,
    ])
        ->and(array_diff(array_keys($seenOptions['curl']), array_keys($allowed)))->toBe([]);
});
