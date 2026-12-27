<?php

namespace App\Services\Traffic\Connectors;

use App\Enums\TrafficConnectorFailure;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * How a connector talks to its network: JSON, RateGuru's own user agent, no
 * redirects followed, 5 seconds to connect and 20 in all, no retries of its
 * own, and no call sooner after the last than the network allows
 * (pauseBetweenCalls()); and a failure turned into its reason alone — the
 * client's exception, which names the address, never leaves here.
 */
trait CallsNetworkApi
{
    /** @var array<string, int> when the last call of each kind was made, in milliseconds */
    private array $calledAt = [];

    private function client(): PendingRequest
    {
        return Http::acceptJson()
            ->withUserAgent('RateGuru traffic sync')
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(20);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ConnectorException
     */
    private function call(callable $call): Response
    {
        $this->pace($this->pauseBetweenCalls());

        try {
            $response = $call($this->client());
        } catch (ConnectionException $exception) {
            throw new ConnectorException(str_contains(strtolower($exception->getMessage()), 'timed out') ? TrafficConnectorFailure::Timeout : TrafficConnectorFailure::Unavailable);
        } catch (Throwable) {
            throw new ConnectorException(TrafficConnectorFailure::Unavailable);
        }

        if ($response->successful()) {
            return $response;
        }

        throw new ConnectorException($this->failureOf($response), $response->status());
    }

    /**
     * A call beside the report, which every turn has read by then: a key
     * refused here (HTTP 403) is one good for less than the rest, or for no
     * campaign of another account, which a click may have made up — not one
     * to replace, and it costs what the call was for alone.
     *
     * @param  callable(): Response  $call
     *
     * @throws ConnectorException
     */
    private function outsideTheReport(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectorException $exception) {
            throw $exception->httpStatus === 403 ? new ConnectorException(TrafficConnectorFailure::Rejected, 403) : $exception;
        }
    }

    /** How long to leave between two calls, in milliseconds, by what the network allows: a network with a limit answers for itself. */
    private function pauseBetweenCalls(): int
    {
        return 0;
    }

    /**
     * Waits until so many milliseconds have passed since the last call of a
     * kind — any call, or one a network limits apart, as its statistics.
     */
    private function pace(int $milliseconds, string $kind = 'any'): void
    {
        $last = $this->calledAt[$kind] ?? null;
        $wait = $last === null ? 0 : min($milliseconds, $milliseconds - (CarbonImmutable::now()->getTimestampMs() - $last));

        if ($wait > 0) {
            Sleep::for($wait)->milliseconds();
        }

        $this->calledAt[$kind] = CarbonImmutable::now()->getTimestampMs();
    }

    /** Why the network answered a call with an error, by its HTTP status: a network that says otherwise answers for itself. */
    private function failureOf(Response $response): TrafficConnectorFailure
    {
        return match (true) {
            in_array($response->status(), [401, 403], true) => TrafficConnectorFailure::Auth,
            $response->status() === 429 => TrafficConnectorFailure::RateLimited,
            $response->serverError() => TrafficConnectorFailure::Unavailable,
            default => TrafficConnectorFailure::Rejected,
        };
    }

    /**
     * Those that can be IDs of a network whose IDs are numbers. Any other came
     * with a click made up, and named in a call may have it refused for the
     * others too.
     *
     * @param  array<array-key, string>  $refs
     * @return list<string>
     */
    private function numbers(array $refs, int $most = PHP_INT_MAX): array
    {
        return array_values(array_filter($refs, fn (string $ref): bool => (string) (int) $ref === $ref && (int) $ref > 0 && (int) $ref <= $most));
    }

    /**
     * @return array<mixed>
     *
     * @throws ConnectorException
     */
    private function json(Response $response): array
    {
        $json = $response->json();

        if (! is_array($json)) {
            throw new ConnectorException(TrafficConnectorFailure::UnexpectedResponse, $response->status());
        }

        return $json;
    }
}
