<?php

namespace App\Services\Push;

use App\Enums\PushSendOutcome;
use App\Exceptions\Import\UnsafeImportUrlException;
use App\Support\Import\OutboundUrlPolicy;
use App\Support\Import\ResolvedImportTarget;
use App\Support\Import\UrlImportValidator;
use App\Support\Push\PushServiceHosts;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Sends encrypted pushes to the push services (docs/architecture/push.md,
 * "Sending"), as safely as a postback goes out: only to a known push
 * service, over https on 443, to a host whose DNS answers are all public —
 * checked once per host for the run — on a connection pinned to the IP
 * checked, with no redirect followed, no proxy, 3 seconds to connect and 8
 * in all, many at a time. Never inside a database transaction. An address
 * carries the token that reaches the device, so it never reaches a log;
 * neither does an answer's body.
 */
final class PushDeliverer
{
    /** @var array<string, string|false> the IP checked for each host, false when refused for good */
    private array $checked = [];

    /** @var array<string, true> the hosts whose name could not be looked up this run: tried again next run, not every push */
    private array $unresolved = [];

    public function __construct(
        private readonly UrlImportValidator $validator,
        private readonly PushServiceHosts $hosts,
    ) {}

    /**
     * @param  array<int|string, array{endpoint: string, body: string, headers: array<string, string>}>  $pushes  by key
     * @return array<int|string, PushAttempt> by the same key
     */
    public function send(array $pushes, int $concurrency): array
    {
        $results = [];
        $targets = [];

        foreach ($pushes as $key => $push) {
            $target = $this->target($push['endpoint']);

            if ($target instanceof PushAttempt) {
                $results[$key] = $target;
            } else {
                $targets[$key] = $target;
            }
        }

        foreach (array_chunk($targets, max(1, $concurrency), true) as $chunk) {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (int|string $key): mixed => $pool->as((string) $key)
                    ->withOptions($this->options($chunk[$key]))
                    ->withHeaders($pushes[$key]['headers'])
                    ->withBody($pushes[$key]['body'], 'application/octet-stream')
                    ->connectTimeout(3)->timeout(8)->withoutRedirecting()
                    ->post($chunk[$key]->url),
                array_keys($chunk),
            ));

            foreach (array_keys($chunk) as $key) {
                $results[$key] = self::attempt($responses[(string) $key] ?? null);
            }
        }

        return $results;
    }

    /** What a push service's answer — or the failure to get one — means for the push. */
    public static function attempt(mixed $response): PushAttempt
    {
        if (! $response instanceof Response) {
            return new PushAttempt(PushSendOutcome::TryAgain, null);
        }

        $status = $response->status();

        return match (true) {
            $response->successful() => new PushAttempt(PushSendOutcome::Accepted, $status),
            $status === 404 || $status === 410 => new PushAttempt(PushSendOutcome::Gone, $status),
            $status === 429 || $status >= 500 => new PushAttempt(PushSendOutcome::TryAgain, $status, self::retryAfter($response->header('Retry-After'))),
            default => new PushAttempt(PushSendOutcome::Refused, $status),
        };
    }

    /** Seconds from a Retry-After header — a number of seconds or an HTTP date — or null when it says neither. */
    private static function retryAfter(string $value): ?int
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $at = strtotime($value);

        return $at === false ? null : max(0, $at - time());
    }

    /**
     * Where a push may go, or why it may not: the host checked once for the
     * run and every later push to it pinned to the same IP. A name that could
     * not be looked up is a failure to try again, not a refusal — a resolver
     * hiccup at seven in the evening must not fail the evening's pushes.
     */
    private function target(string $endpoint): ResolvedImportTarget|PushAttempt
    {
        $host = $this->hosts->host($endpoint);

        if ($host === null || ! $this->hosts->allows($endpoint) || ($this->checked[$host] ?? null) === false) {
            return new PushAttempt(PushSendOutcome::BlockedUrl, null);
        }

        if (isset($this->unresolved[$host])) {
            return new PushAttempt(PushSendOutcome::TryAgain, null);
        }

        if (is_string($this->checked[$host] ?? null)) {
            return new ResolvedImportTarget((string) $this->hosts->canonical($endpoint), 'https', $host, 443, $this->checked[$host]);
        }

        try {
            $target = $this->validator->validateFor($endpoint, OutboundUrlPolicy::push());
        } catch (UnsafeImportUrlException $exception) {
            if ($exception->isUnresolved()) {
                $this->unresolved[$host] = true;

                return new PushAttempt(PushSendOutcome::TryAgain, null);
            }

            $this->checked[$host] = false;

            return new PushAttempt(PushSendOutcome::BlockedUrl, null);
        }

        $this->checked[$host] = $target->ip;

        return $target;
    }

    /** @return array<string, mixed> */
    private function options(ResolvedImportTarget $target): array
    {
        return [
            'decode_content' => false,
            // No ambient proxy: a proxy resolves the host itself, and the pin below would not hold.
            'proxy' => '',
            // A push service's answer is a status and a few headers; nothing past 16 KB is read.
            'progress' => fn (int $total, int $downloaded): bool => $downloaded > 16384,
            'curl' => [
                CURLOPT_RESOLVE => ["{$target->host}:{$target->port}:{$target->ip}"],
            ],
        ];
    }
}
