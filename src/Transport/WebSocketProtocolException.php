<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\Exceptions\DataTransferException;

/**
 * Signals an RFC 6455 protocol failure with the close code to send to the peer.
 *
 * @package PhpMqtt\Client\Transport
 */
final class WebSocketProtocolException extends DataTransferException
{
    public function __construct(private int $webSocketCloseCode, string $error)
    {
        parent::__construct(
            code: DataTransferException::EXCEPTION_RX_DATA,
            error: $error
        );
    }

    /**
     * Returns the WebSocket close status code appropriate for this failure.
     */
    public function getWebSocketCloseCode(): int
    {
        return $this->webSocketCloseCode;
    }
}
