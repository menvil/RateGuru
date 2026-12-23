<?php

namespace Tests\Fixtures;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/** A cloud service in memory, answering what the S3 driver asks of it. */
final class S3InMemory
{
    public const string R2_ENDPOINT = 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com';

    /** @var array<string, string> "bucket/path" => contents */
    public array $files = [];

    /** @var array<string, string> "bucket/path" => when it was stored, ISO 8601; long ago for one not named here */
    public array $storedAt = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<string> */
    public array $buckets = ['rg-media', 'rg-private', 'zone-media', 'zone-private'];

    /** @var array{int, string}|null the status and the code every request is refused with */
    public ?array $refusal = null;

    public bool $isDown = false;

    /** @var list<string> buckets of a service that does not answer, while the others do */
    public array $silent = [];

    /** How many bytes of a file a download gives before it breaks off, the whole length announced; null for all of it. */
    public ?int $cutAt = null;

    /** Asked before a file is stored; what it returns is the answer, unless null. */
    public ?Closure $onPut = null;

    /** Told of each file deleted, once it is. */
    public ?Closure $onDelete = null;

    /** @param  array<string, mixed>  $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->requests[] = $request;

        [$bucket, $path] = explode('/', ltrim(rawurldecode($request->getUri()->getPath()), '/'), 2) + [1 => ''];

        if ($this->isDown || in_array($bucket, $this->silent, true)) {
            return Create::rejectionFor(['exception' => new RuntimeException('Could not resolve host'), 'connection_error' => true, 'response' => null]);
        }

        $key = "{$bucket}/{$path}";

        return match (true) {
            $this->refusal !== null => $this->refused(...$this->refusal),
            ! in_array($bucket, $this->buckets, true) => $this->refused(404, 'NoSuchBucket'),
            $request->getMethod() === 'PUT' => ($this->onPut === null ? null : ($this->onPut)($key)) ?? $this->stored($key, (string) $request->getBody()),
            $request->getMethod() === 'DELETE' => $this->deleted($key),
            $path === '' => $this->listed($bucket, $request->getUri()->getQuery()),
            ! isset($this->files[$key]) => $this->refused(404, 'NoSuchKey'),
            default => Create::promiseFor(new Response(200, ['Content-Length' => (string) strlen($this->files[$key]), 'Last-Modified' => 'Mon, 01 Jun 2026 10:00:00 GMT'], $request->getMethod() === 'HEAD' ? '' : substr($this->files[$key], 0, $this->cutAt))),
        };
    }

    /** @return list<string> */
    public function in(string $bucket): array
    {
        return array_values(array_map(fn (string $key): string => substr($key, strlen($bucket) + 1), array_filter(array_keys($this->files), fn (string $key): bool => str_starts_with($key, "{$bucket}/"))));
    }

    private function stored(string $key, string $contents): PromiseInterface
    {
        $this->files[$key] = $contents;
        $this->storedAt[$key] = now()->utc()->format('Y-m-d\TH:i:s.v\Z');

        return Create::promiseFor(new Response(200));
    }

    private function deleted(string $key): PromiseInterface
    {
        unset($this->files[$key], $this->storedAt[$key]);
        $this->onDelete === null ?: ($this->onDelete)($key);

        return Create::promiseFor(new Response(204));
    }

    private function listed(string $bucket, string $query): PromiseInterface
    {
        parse_str($query, $asked);
        $found = array_filter($this->in($bucket), fn (string $path): bool => str_starts_with($path, (string) ($asked['prefix'] ?? '')));
        $xml = implode('', array_map(function (string $path) use ($bucket): string {
            $key = "{$bucket}/{$path}";

            return "<Contents><Key>{$path}</Key><LastModified>".($this->storedAt[$key] ?? '2026-06-01T10:00:00.000Z').'</LastModified><Size>'.strlen($this->files[$key]).'</Size></Contents>';
        }, $found));

        return Create::promiseFor(new Response(200, [], "<?xml version=\"1.0\"?><ListBucketResult><IsTruncated>false</IsTruncated>{$xml}</ListBucketResult>"));
    }

    public function refused(int $status, string $code): PromiseInterface
    {
        return Create::rejectionFor([
            'exception' => new RuntimeException("HTTP {$status}"),
            'connection_error' => false,
            'response' => new Response($status, [], "<?xml version=\"1.0\"?><Error><Code>{$code}</Code><Message>No.</Message></Error>"),
        ]);
    }
}
