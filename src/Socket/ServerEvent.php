<?php

declare(strict_types=1);

namespace RakNet\Socket;

use RakNet\Protocol\DataType\InternetAddress;

enum ServerEventType
{
    case CONNECT;
    case DISCONNECT;
    case MESSAGE;
}

/**
 * Event emitted by RakNetServer::pollEvents(). $sessionKey identifies the
 * peer ("ip:port") and is what you pass back into
 * RakNetServer::send()/disconnectSession().
 */
final class ServerEvent
{
    private function __construct(
        public readonly ServerEventType $type,
        public readonly string $sessionKey,
        public readonly int $guid,
        public readonly ?InternetAddress $address = null,
        public readonly ?string $message = null
    ) {
    }

    public static function connect(string $sessionKey, int $guid, InternetAddress $address): self
    {
        return new self(ServerEventType::CONNECT, $sessionKey, $guid, $address);
    }

    public static function disconnect(string $sessionKey, int $guid): self
    {
        return new self(ServerEventType::DISCONNECT, $sessionKey, $guid);
    }

    public static function message(string $sessionKey, int $guid, string $message): self
    {
        return new self(ServerEventType::MESSAGE, $sessionKey, $guid, null, $message);
    }
}
