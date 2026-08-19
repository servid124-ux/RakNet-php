<?php

declare(strict_types=1);

namespace RakNet\Protocol;

use RakNet\Protocol\DataType\InternetAddress;
use RakNet\Utils\BinaryStream;

/**
 * Encode/decode for packets that travel inside Frames once a session is
 * established (i.e. after Open Connection Reply 2).
 */
final class ConnectedPackets
{
    // ---------------------------------------------------------------
    // Connected Ping (0x00) - sent Unreliable
    // ---------------------------------------------------------------

    public static function encodeConnectedPing(int $time): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_CONNECTED_PING);
        $stream->putLong($time);
        return $stream->getBuffer();
    }

    /**
     * @return array{time:int}
     */
    public static function decodeConnectedPing(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        return ['time' => $stream->getLong()];
    }

    // ---------------------------------------------------------------
    // Connected Pong (0x03) - sent Unreliable
    // ---------------------------------------------------------------

    public static function encodeConnectedPong(int $pingTime, int $pongTime): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_CONNECTED_PONG);
        $stream->putLong($pingTime);
        $stream->putLong($pongTime);
        return $stream->getBuffer();
    }

    /**
     * @return array{pingTime:int, pongTime:int}
     */
    public static function decodeConnectedPong(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $pingTime = $stream->getLong();
        $pongTime = $stream->getLong();
        return ['pingTime' => $pingTime, 'pongTime' => $pongTime];
    }

    // ---------------------------------------------------------------
    // Connection Request (0x09)
    // ---------------------------------------------------------------

    public static function encodeConnectionRequest(int $clientGuid, int $time, bool $useSecurity = false): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_CONNECTION_REQUEST);
        $stream->putLong($clientGuid);
        $stream->putLong($time);
        $stream->putBool($useSecurity);
        return $stream->getBuffer();
    }

    /**
     * @return array{clientGuid:int, time:int, useSecurity:bool}
     */
    public static function decodeConnectionRequest(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $clientGuid = $stream->getLong();
        $time = $stream->getLong();
        $useSecurity = $stream->getBool();
        return ['clientGuid' => $clientGuid, 'time' => $time, 'useSecurity' => $useSecurity];
    }

    // ---------------------------------------------------------------
    // Connection Request Accepted (0x10)
    // ---------------------------------------------------------------

    /**
     * @param InternetAddress[]|null $internalIds Exactly 10 addresses. Defaults to
     *        InternetAddress::unknown() repeated, which is documented as working.
     */
    public static function encodeConnectionRequestAccepted(
        InternetAddress $clientAddress,
        int $systemIndex,
        int $requestTime,
        int $time,
        ?array $internalIds = null
    ): string {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_CONNECTION_REQUEST_ACCEPTED);
        $clientAddress->write($stream);
        $stream->putShort($systemIndex);

        $internalIds ??= array_fill(0, 10, InternetAddress::unknown());
        for ($i = 0; $i < 10; $i++) {
            $addr = $internalIds[$i] ?? InternetAddress::unknown();
            $addr->write($stream);
        }

        $stream->putLong($requestTime);
        $stream->putLong($time);

        return $stream->getBuffer();
    }

    /**
     * @return array{clientAddress:InternetAddress, systemIndex:int, internalIds:InternetAddress[], requestTime:int, time:int}
     */
    public static function decodeConnectionRequestAccepted(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $clientAddress = InternetAddress::read($stream);
        $systemIndex = $stream->getShort();

        $internalIds = [];
        for ($i = 0; $i < 10; $i++) {
            $internalIds[] = InternetAddress::read($stream);
        }

        $requestTime = $stream->getLong();
        $time = $stream->getLong();

        return [
            'clientAddress' => $clientAddress,
            'systemIndex' => $systemIndex,
            'internalIds' => $internalIds,
            'requestTime' => $requestTime,
            'time' => $time,
        ];
    }

    // ---------------------------------------------------------------
    // New Incoming Connection (0x13)
    // ---------------------------------------------------------------

    /**
     * @param InternetAddress[]|null $internalAddresses Exactly 20 addresses.
     */
    public static function encodeNewIncomingConnection(
        InternetAddress $serverAddress,
        int $incomingTimestamp,
        int $serverTimestamp,
        ?array $internalAddresses = null
    ): string {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_NEW_INCOMING_CONNECTION);
        $serverAddress->write($stream);

        $internalAddresses ??= array_fill(0, 20, InternetAddress::unknown());
        for ($i = 0; $i < 20; $i++) {
            $addr = $internalAddresses[$i] ?? InternetAddress::unknown();
            $addr->write($stream);
        }

        $stream->putLong($incomingTimestamp);
        $stream->putLong($serverTimestamp);

        return $stream->getBuffer();
    }

    /**
     * @return array{serverAddress:InternetAddress, internalAddresses:InternetAddress[], incomingTimestamp:int, serverTimestamp:int}
     */
    public static function decodeNewIncomingConnection(string $buffer): array
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // id
        $serverAddress = InternetAddress::read($stream);

        $internalAddresses = [];
        for ($i = 0; $i < 20; $i++) {
            $internalAddresses[] = InternetAddress::read($stream);
        }

        $incomingTimestamp = $stream->getLong();
        $serverTimestamp = $stream->getLong();

        return [
            'serverAddress' => $serverAddress,
            'internalAddresses' => $internalAddresses,
            'incomingTimestamp' => $incomingTimestamp,
            'serverTimestamp' => $serverTimestamp,
        ];
    }

    // ---------------------------------------------------------------
    // Disconnect Notification (0x15) - no body
    // ---------------------------------------------------------------

    public static function encodeDisconnectNotification(): string
    {
        return chr(MessageIdentifiers::ID_DISCONNECT_NOTIFICATION);
    }
}
