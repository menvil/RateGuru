<?php

namespace Tests\Browser\Support;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\Http\Client\Response;
use Amp\Socket\SocketAddress;
use Amp\Socket\TlsInfo;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\WebsocketCloseCode;
use Amp\Websocket\WebsocketCloseInfo;
use Amp\Websocket\WebsocketCount;
use Amp\Websocket\WebsocketMessage;
use Amp\Websocket\WebsocketTimestamp;
use Closure;
use IteratorAggregate;
use LogicException;
use Traversable;

/**
 * The browser plugin's connection to the Playwright server, with a time limit
 * on everything it asks for: see limitBrowserActions(). All the rest is the
 * connection's own.
 *
 * @implements IteratorAggregate<int, WebsocketMessage>
 */
final readonly class TimeLimitedPlaywrightConnection implements IteratorAggregate, WebsocketConnection
{
    /** How the plugin's messages end: metadata comes last, and it never has any. */
    private const string NO_METADATA = ',"metadata":[]}';

    public function __construct(public WebsocketConnection $connection, private int $milliseconds) {}

    public function sendText(string $data): void
    {
        // Sent as it is, a message without a limit could wait forever again, and nothing would say why.
        if (! str_ends_with($data, self::NO_METADATA)) {
            throw new LogicException('The browser plugin writes its messages another way now: see whether limitBrowserActions() is still needed, or how it is to add the limit.');
        }

        $this->connection->sendText(substr($data, 0, -strlen(self::NO_METADATA)).',"metadata":{"timeout":'.$this->milliseconds.'}}');
    }

    public function getHandshakeResponse(): Response
    {
        return $this->connection->getHandshakeResponse();
    }

    public function receive(?Cancellation $cancellation = null): ?WebsocketMessage
    {
        return $this->connection->receive($cancellation);
    }

    public function getId(): int
    {
        return $this->connection->getId();
    }

    public function getLocalAddress(): SocketAddress
    {
        return $this->connection->getLocalAddress();
    }

    public function getRemoteAddress(): SocketAddress
    {
        return $this->connection->getRemoteAddress();
    }

    public function getTlsInfo(): ?TlsInfo
    {
        return $this->connection->getTlsInfo();
    }

    public function getCloseInfo(): WebsocketCloseInfo
    {
        return $this->connection->getCloseInfo();
    }

    public function isCompressionEnabled(): bool
    {
        return $this->connection->isCompressionEnabled();
    }

    public function sendBinary(string $data): void
    {
        $this->connection->sendBinary($data);
    }

    public function streamText(ReadableStream $stream): void
    {
        $this->connection->streamText($stream);
    }

    public function streamBinary(ReadableStream $stream): void
    {
        $this->connection->streamBinary($stream);
    }

    public function ping(): void
    {
        $this->connection->ping();
    }

    public function getCount(WebsocketCount $type): int
    {
        return $this->connection->getCount($type);
    }

    public function getTimestamp(WebsocketTimestamp $type): float
    {
        return $this->connection->getTimestamp($type);
    }

    public function isClosed(): bool
    {
        return $this->connection->isClosed();
    }

    public function close(int $code = WebsocketCloseCode::NORMAL_CLOSE, string $reason = ''): void
    {
        $this->connection->close($code, $reason);
    }

    public function onClose(Closure $onClose): void
    {
        $this->connection->onClose($onClose);
    }

    public function getIterator(): Traversable
    {
        yield from $this->connection;
    }
}
