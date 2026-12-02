<?php

namespace App\Support\Import;

use App\Exceptions\Import\ImportFetchException;
use App\Exceptions\Import\UnsafeImportUrlException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Throwable;

/**
 * The single application boundary for fetching a user-controlled import URL.
 * Every hop — the initial request and every redirect — is independently
 * resolved, validated, and pinned via UrlImportValidator before
 * ImportHttpTransport ever opens a connection for it. Nothing here (or
 * anywhere downstream) is allowed to hand a raw URL string to a generic HTTP
 * client instead.
 */
class SafeImportHttpClient
{
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public function __construct(
        private readonly UrlImportValidator $validator,
        private readonly ImportHttpTransport $transport,
    ) {}

    public function get(string $url, ?int $maxBytes = null): SafeImportResponse
    {
        $policy = new ImportFetchPolicy(
            maxBytes: $maxBytes ?? (int) config('import.max_html_bytes'),
            timeoutSeconds: (int) config('import.timeout_seconds'),
            connectTimeoutSeconds: (int) config('import.connect_timeout_seconds'),
        );

        return $this->follow($url, $policy, fn (ResolvedImportTarget $target): ImportTransportResponse => $this->transport->get($target, $policy));
    }

    /**
     * get() for a video: every hop validated and pinned the same way, the
     * final body written to $path as it arrives (a redirect's own body is
     * overwritten by the next hop's), with the time a large file needs
     * (import.video_timeout_seconds). The response's body is empty.
     */
    public function download(string $url, int $maxBytes, string $path): SafeImportResponse
    {
        // One deadline and one byte budget for the whole download, redirects
        // included: a chain of slow or large hops cannot take a worker for
        // longer, or write more, than one file may.
        // The application's clock, so a test can let time pass between hops.
        $deadline = self::now() + (int) config('import.video_timeout_seconds');
        $spent = 0;

        $policy = new ImportFetchPolicy(
            maxBytes: $maxBytes,
            timeoutSeconds: (int) config('import.video_timeout_seconds'),
            connectTimeoutSeconds: (int) config('import.connect_timeout_seconds'),
        );

        return $this->follow($url, $policy, function (ResolvedImportTarget $target) use ($url, $maxBytes, $path, $deadline, &$spent): ImportTransportResponse {
            $left = (int) floor($deadline - self::now());

            if ($left < 1 || $spent >= $maxBytes) {
                throw ImportFetchException::connectionError($url, 'The download ran out of its time or size.');
            }

            $response = $this->transport->download($target, new ImportFetchPolicy(
                maxBytes: $maxBytes - $spent,
                timeoutSeconds: $left,
                connectTimeoutSeconds: (int) config('import.connect_timeout_seconds'),
            ), $path);

            clearstatcache(true, $path);
            $spent += (int) @filesize($path);

            return $response;
        });
    }

    /**
     * Where an address sends its visitor, without going there: one request
     * to it, validated and pinned as every hop is, and the address its
     * redirect names — resolved against it, its fragment dropped — or null
     * when it answers with no redirect, or names one that cannot be read.
     * The address named is not validated here: whatever fetches it next
     * validates it, as get() does every hop. A site refusing this server is
     * counted here as on every fetch (ImportRefusalMonitor).
     *
     * @throws UnsafeImportUrlException when the address itself may not be fetched
     * @throws ImportFetchException when it cannot be asked
     */
    public function redirectTarget(string $url): ?string
    {
        $policy = new ImportFetchPolicy(
            maxBytes: (int) config('import.max_html_bytes'),
            timeoutSeconds: (int) config('import.timeout_seconds'),
            connectTimeoutSeconds: (int) config('import.connect_timeout_seconds'),
        );

        $target = $this->validator->validate($url);

        try {
            $response = $this->transport->get($target, $policy);
        } catch (ImportFetchException $exception) {
            self::countRefusal($exception, $target->url);

            throw $exception;
        }

        if (! in_array($response->status, self::REDIRECT_STATUSES, true)) {
            self::countRefusal(ImportFetchException::requestFailed($target->url, $response->status), $target->url);

            return null;
        }

        $location = $response->header('Location');

        if ($location === null || $location === '') {
            return null;
        }

        try {
            return $this->resolveRedirectUrl($target->url, $location);
        } catch (UnsafeImportUrlException) {
            return null;
        }
    }

    /**
     * @param  callable(ResolvedImportTarget): ImportTransportResponse  $fetch
     */
    private function follow(string $url, ImportFetchPolicy $policy, callable $fetch): SafeImportResponse
    {
        $maxRedirects = (int) config('import.max_redirects');

        $target = $this->validator->validate($url);
        $hop = 0;

        try {
            while (true) {
                $response = $fetch($target);

                if (! in_array($response->status, self::REDIRECT_STATUSES, true)) {
                    break;
                }

                if ($hop >= $maxRedirects) {
                    throw ImportFetchException::tooManyRedirects($url);
                }

                $location = $response->header('Location');

                if ($location === null || $location === '') {
                    throw ImportFetchException::missingRedirectLocation($target->url);
                }

                $nextUrl = $this->resolveRedirectUrl($target->url, $location);
                $hop++;

                // Independently resolved, validated, and pinned for this exact
                // hop — a redirect to a private address is rejected here before
                // any connection to it is attempted, exactly like the initial
                // URL is.
                $target = $this->validator->validate($nextUrl, $hop);
            }

            $this->assertAcceptableStatus($response, $target->url);
        } catch (ImportFetchException $exception) {
            // A refusal counts however it surfaced: as the status a response
            // ended with, or as a transfer that broke off after the site had
            // already said no (the transport's own requestFailed()).
            self::countRefusal($exception, $target->url);

            throw $exception;
        }

        return new SafeImportResponse(
            status: $response->status,
            headers: $response->headers,
            body: $response->body,
            finalUrl: $target->url,
        );
    }

    /** A site's answer that it refuses this server, told to the monitor; any other failure is not. */
    private static function countRefusal(ImportFetchException $exception, string $url): void
    {
        if ($exception->refusedByTheSite()) {
            app(ImportRefusalMonitor::class)->record($url, "HTTP {$exception->status}");
        }
    }

    private function resolveRedirectUrl(string $currentUrl, string $location): string
    {
        try {
            $resolved = UriResolver::resolve(new Uri($currentUrl), new Uri($location));
        } catch (Throwable) {
            throw UnsafeImportUrlException::invalidUrl($location);
        }

        // A fragment never travels to the server and has no business
        // surviving into a URL that gets re-validated and fetched.
        return (string) $resolved->withFragment('');
    }

    private function assertAcceptableStatus(ImportTransportResponse $response, string $url): void
    {
        // 204 has no body to work with; 206 is an unrequested, untrusted
        // partial response — this pipeline never sends Range and has no
        // support for reassembling partial content. Both are rejected
        // rather than silently treated as a normal 2xx.
        if ($response->status < 200 || $response->status >= 300 || $response->status === 204 || $response->status === 206) {
            throw ImportFetchException::requestFailed($url, $response->status);
        }
    }

    private static function now(): float
    {
        return now()->getPreciseTimestamp(6) / 1_000_000;
    }
}
