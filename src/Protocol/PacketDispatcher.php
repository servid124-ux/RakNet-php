<?php

declare(strict_types=1);

namespace RakNet\Protocol;

final class PacketDispatcher
{
    public static function idOf(string $buffer): int
    {
        return strlen($buffer) > 0 ? ord($buffer[0]) : -1;
    }

    public static function isAck(string $buffer): bool
    {
        return self::idOf($buffer) === MessageIdentifiers::ID_ACK;
    }

    public static function isNack(string $buffer): bool
    {
        return self::idOf($buffer) === MessageIdentifiers::ID_NACK;
    }

    public static function isFrameSet(string $buffer): bool
    {
        return MessageIdentifiers::isFrameSetPacket(self::idOf($buffer));
    }
}
