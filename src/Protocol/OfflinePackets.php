<?php

declare(strict_types=1);

namespace RakNet\Protocol;

use RakNet\Protocol\DataType\InternetAddress;
use RakNet\Utils\BinaryStream;

/**
 * Encode/decode for the "offline" (pre-session) handshake packets.
 * Each inner class mirrors one table from minecraft.wiki/w/RakNet.
 */
final class OfflinePackets
{
    // ---------------------------------------------------------------
    // Unconnected Ping (0x01 / 0x02)
    // ---------------------------------------------------------------

    public static function encodeUnconnectedPing(int $time, int $clientGuid, bool $withOpenConnections = false): string
    {
        $stream = new BinaryStream();
        $stream->putByte($withOpenConnections
            ? MessageIdentifiers::ID_UNCONNECTED_PING_OPEN_CONNECTIONS
            : MessageIdentifiers::ID_UNCONNECTED_PING);
        $stream->putLong($time);
        $stream->putMagic();
        $stream->putLong($clientGuid);
        return $stream->getBuffer();
    }

    /**
     * @return array{time:int, clientGuid:int}
     */
    public static function decodeUnconnectedPing(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $time = $stream->getLong();
        $stream->getMagic();
        $clientGuid = $stream->getLong();
        return ['time' => $time, 'clientGuid' => $clientGuid];
    }

    // ---------------------------------------------------------------
    // Unconnected Pong (0x1c)
    // ---------------------------------------------------------------

    public static function encodeUnconnectedPong(int $time, int $serverGuid, string $serverIdString): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_UNCONNECTED_PONG);
        $stream->putLong($time);
        $stream->putLong($serverGuid);
        $stream->putMagic();
        $stream->putString($serverIdString);
        return $stream->getBuffer();
    }

    /**
     * @return array{time:int, serverGuid:int, serverIdString:string}
     */
    public static function decodeUnconnectedPong(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $time = $stream->getLong();
        $serverGuid = $stream->getLong();
        $stream->getMagic();
        $serverIdString = $stream->getString();
        return ['time' => $time, 'serverGuid' => $serverGuid, 'serverIdString' => $serverIdString];
    }

    // ---------------------------------------------------------------
    // Open Connection Request 1 (0x05)
    // ---------------------------------------------------------------

    public static function encodeOpenConnectionRequest1(int $protocolVersion, int $mtuPaddingLength): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_OPEN_CONNECTION_REQUEST_1);
        $stream->putMagic();
        $stream->putByte($protocolVersion);
        $stream->put(str_repeat("\x00", $mtuPaddingLength));
        return $stream->getBuffer();
    }

    /**
     * @return array{protocolVersion:int, mtu:int}
     */
    public static function decodeOpenConnectionRequest1(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $stream->getMagic();
        $protocolVersion = $stream->getByte();
        $paddingLength = strlen($stream->getRemaining());
        // Per wiki: MTU ~= padding + 46 (28 udp overhead + 1 id + 16 magic + 1 protocol version)
        $mtu = $paddingLength + 46;
        return ['protocolVersion' => $protocolVersion, 'mtu' => $mtu];
    }

    // ---------------------------------------------------------------
    // Open Connection Reply 1 (0x06)
    // ---------------------------------------------------------------

    public static function encodeOpenConnectionReply1(int $serverGuid, bool $useSecurity, int $mtu, ?int $cookie = null): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_1);
        $stream->putMagic();
        $stream->putLong($serverGuid);
        $stream->putBool($useSecurity);
        if ($useSecurity) {
            $stream->putInt($cookie ?? 0);
        }
        $stream->putUnsignedShort($mtu);
        return $stream->getBuffer();
    }

    /**
     * @return array{serverGuid:int, useSecurity:bool, cookie:?int, mtu:int}
     */
    public static function decodeOpenConnectionReply1(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $stream->getMagic();
        $serverGuid = $stream->getLong();
        $useSecurity = $stream->getBool();
        $cookie = null;
        if ($useSecurity) {
            $cookie = $stream->getInt();
        }
        $mtu = $stream->getUnsignedShort();
        return ['serverGuid' => $serverGuid, 'useSecurity' => $useSecurity, 'cookie' => $cookie, 'mtu' => $mtu];
    }

    // ---------------------------------------------------------------
    // Open Connection Request 2 (0x07)
    // ---------------------------------------------------------------

    public static function encodeOpenConnectionRequest2(
        InternetAddress $serverAddress,
        int $mtu,
        int $clientGuid,
        ?int $cookie = null,
        ?bool $hasSecurityChallenge = null
    ): string {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_OPEN_CONNECTION_REQUEST_2);
        $stream->putMagic();
        if ($cookie !== null) {
            $stream->putInt($cookie);
            $stream->putBool($hasSecurityChallenge ?? false);
        }
        $serverAddress->write($stream);
        $stream->putShort($mtu);
        $stream->putLong($clientGuid);
        return $stream->getBuffer();
    }

    /**
     * @return array{cookie:?int, hasSecurityChallenge:?bool, serverAddress:InternetAddress, mtu:int, clientGuid:int}
     */
    public static function decodeOpenConnectionRequest2(string $buffer, bool $expectCookie): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $stream->getMagic();

        $cookie = null;
        $hasSecurityChallenge = null;
        if ($expectCookie) {
            $cookie = $stream->getInt();
            $hasSecurityChallenge = $stream->getBool();
        }

        $serverAddress = InternetAddress::read($stream);
        $mtu = $stream->getShort();
        $clientGuid = $stream->getLong();

        return [
            'cookie' => $cookie,
            'hasSecurityChallenge' => $hasSecurityChallenge,
            'serverAddress' => $serverAddress,
            'mtu' => $mtu,
            'clientGuid' => $clientGuid,
        ];
    }

    // ---------------------------------------------------------------
    // Open Connection Reply 2 (0x08)
    // ---------------------------------------------------------------

    public static function encodeOpenConnectionReply2(
        int $serverGuid,
        InternetAddress $clientAddress,
        int $mtu,
        bool $encryptionEnabled
    ): string {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_2);
        $stream->putMagic();
        $stream->putLong($serverGuid);
        $clientAddress->write($stream);
        $stream->putShort($mtu);
        $stream->putBool($encryptionEnabled);
        return $stream->getBuffer();
    }

    /**
     * @return array{serverGuid:int, clientAddress:InternetAddress, mtu:int, encryptionEnabled:bool}
     */
    public static function decodeOpenConnectionReply2(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $stream->getMagic();
        $serverGuid = $stream->getLong();
        $clientAddress = InternetAddress::read($stream);
        $mtu = $stream->getShort();
        $encryptionEnabled = $stream->getBool();
        return [
            'serverGuid' => $serverGuid,
            'clientAddress' => $clientAddress,
            'mtu' => $mtu,
            'encryptionEnabled' => $encryptionEnabled,
        ];
    }

    // ---------------------------------------------------------------
    // Incompatible Protocol Version (0x19)
    // ---------------------------------------------------------------

    public static function encodeIncompatibleProtocolVersion(int $protocolVersion, int $serverGuid): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_INCOMPATIBLE_PROTOCOL_VERSION);
        $stream->putByte($protocolVersion);
        $stream->putMagic();
        $stream->putLong($serverGuid);
        return $stream->getBuffer();
    }

    /**
     * @return array{protocolVersion:int, serverGuid:int}
     */
    public static function decodeIncompatibleProtocolVersion(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $protocolVersion = $stream->getByte();
        $stream->getMagic();
        $serverGuid = $stream->getLong();
        return ['protocolVersion' => $protocolVersion, 'serverGuid' => $serverGuid];
    }
}
