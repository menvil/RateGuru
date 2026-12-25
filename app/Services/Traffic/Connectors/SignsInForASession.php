<?php

namespace App\Services\Traffic\Connectors;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * A network whose key is exchanged for a session: the session kept beside
 * the key in the connection's encrypted credentials, a call made with it,
 * signed in for first when there is none or it is about to end, and once
 * more on a 401. For a connector that CallsNetworkApi.
 */
trait SignsInForASession
{
    /**
     * Exchanges the key for a session: its token, and for how many seconds
     * it is good.
     *
     * @return array{token: string, seconds: int}
     *
     * @throws ConnectorException
     */
    abstract private function openSession(ConnectorSession $session): array;

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ConnectorException
     */
    private function authed(ConnectorSession $session, callable $call): Response
    {
        $ends = $session->get('session_expires_at');

        if ($session->get('session_token') === null || $ends === null || CarbonImmutable::parse($ends)->isPast()) {
            $this->signIn($session);
        }

        try {
            return $this->withSession($session, $call);
        } catch (ConnectorException $exception) {
            if ($exception->httpStatus !== 401) {
                throw $exception;
            }

            $this->signIn($session);

            return $this->withSession($session, $call);
        }
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function withSession(ConnectorSession $session, callable $call): Response
    {
        return $this->call(fn (PendingRequest $client): Response => $call($client->withToken((string) $session->get('session_token'))));
    }

    /** The session is taken to end a little early — a minute, or a quarter of one shorter than four — so no call meets its end on the way. */
    private function signIn(ConnectorSession $session): void
    {
        $opened = $this->openSession($session);

        $session->put('session_token', $opened['token']);
        $session->put('session_expires_at', CarbonImmutable::now()->addSeconds($opened['seconds'] - min(60, intdiv($opened['seconds'], 4)))->toIso8601String());
    }
}
