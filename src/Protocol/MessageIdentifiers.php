<?php

declare(strict_types=1);

namespace RakNet\Protocol;

/**
 * Packet IDs from minecraft.wiki/w/RakNet.
 */
final class MessageIdentifiers
{
    // Offline / connected control messages
    public const ID_CONNECTED_PING = 0x00;
    public const ID_UNCONNECTED_PING = 0x01;
    public const ID_UNCONNECTED_PING_OPEN_CONNECTIONS = 0x02;
    public const ID_CONNECTED_PONG = 0x03;

    public const ID_OPEN_CONNECTION_REQUEST_1 = 0x05;
    public const ID_OPEN_CONNECTION_REPLY_1 = 0x06;
    public const ID_OPEN_CONNECTION_REQUEST_2 = 0x07;
    public const ID_OPEN_CONNECTION_REPLY_2 = 0x08;

    public const ID_CONNECTION_REQUEST = 0x09;

    public const ID_CONNECTION_REQUEST_ACCEPTED = 0x10;

    public const ID_NEW_INCOMING_CONNECTION = 0x13;

    public const ID_DISCONNECT_NOTIFICATION = 0x15;

    public const ID_INCOMPATIBLE_PROTOCOL_VERSION = 0x19;

    public const ID_UNCONNECTED_PONG = 0x1c;

    // Frame set packets occupy the whole 0x80..0x8d range; 0x80 is the
    // canonical value used when writing.
    public const ID_FRAME_SET_PACKET_BEGIN = 0x80;
    public const ID_FRAME_SET_PACKET_END = 0x8d;

    public const ID_NACK = 0xa0;
    public const ID_ACK = 0xc0;

    // Game packet: this is where the "game" protocol (e.g. Minecraft
    // Bedrock's actual gameplay protocol) starts. Out of scope for RakNet
    // itself, but kept here since it's part of the wiki table.
    public const ID_GAME_PACKET = 0xfe;

    public static function isFrameSetPacket(int $id): bool
    {
        return $id >= self::ID_FRAME_SET_PACKET_BEGIN && $id <= self::ID_FRAME_SET_PACKET_END;
    }
}
