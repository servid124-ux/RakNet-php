<?php

declare(strict_types=1);

namespace RakNet\Protocol\DataType;

use InvalidArgumentException;
use RakNet\Utils\BinaryStream;

/**
 * RakNet "address" type.
 *
 * Wire format per minecraft.wiki/w/RakNet:
 *   1 byte  : IP version (4 or 6)
 *   -- if version 4 --
 *   4 bytes : IPv4 address, but each octet is written INVERTED (~octet & 0xff).
 *             This is how the original RakNet C++ source serializes
 *             sockaddr_in - it's a quirk every implementation has to match.
 *   2 bytes : port, unsigned short big endian
 *   -- if version 6 --
 *   2 bytes : address family (unsigned short LE, value 23 for AF_INET6)
 *   2 bytes : port, unsigned short big endian
 *   4 bytes : flow info
 *   16 bytes: address (raw, not inverted)
 *   4 bytes : scope id
 */
final class InternetAddress
{
    public function __construct(
        public readonly string $address,
        public readonly int $port,
        public readonly int $version = 4
    ) {
        if ($version !== 4 && $version !== 6) {
            throw new InvalidArgumentException("Unsupported IP version: {$version}");
        }
    }

    public static function read(BinaryStream $stream): self
    {
        $version = $stream->getByte();

        if ($version === 4) {
            $bytes = $stream->get(4);
            $octets = [];
            foreach (unpack('C4', $bytes) as $b) {
                $octets[] = (~$b) & 0xff;
            }
            $address = implode('.', $octets);
            $port = $stream->getUnsignedShort();
            return new self($address, $port, 4);
        }

        // IPv6
        $stream->getLShort(); // address family, ignored on read
        $port = $stream->getUnsignedShort();
        $stream->get(4); // flow info, ignored
        $raw = $stream->get(16);
        $stream->get(4); // scope id, ignored
        $address = self::rawToIpv6($raw);
        return new self($address, $port, 6);
    }

    public function write(BinaryStream $stream): void
    {
        $stream->putByte($this->version);

        if ($this->version === 4) {
            $parts = explode('.', $this->address);
            if (count($parts) !== 4) {
                throw new InvalidArgumentException("Invalid IPv4 address: {$this->address}");
            }
            foreach ($parts as $octet) {
                $stream->putByte((~((int) $octet)) & 0xff);
            }
            $stream->putUnsignedShort($this->port);
            return;
        }

        // IPv6
        $stream->putLShort(23); // AF_INET6
        $stream->putUnsignedShort($this->port);
        $stream->put(str_repeat("\x00", 4)); // flow info
        $stream->put(self::ipv6ToRaw($this->address));
        $stream->put(str_repeat("\x00", 4)); // scope id
    }

    private static function rawToIpv6(string $raw): string
    {
        $packed = inet_ntop($raw);
        return $packed !== false ? $packed : '::';
    }

    private static function ipv6ToRaw(string $address): string
    {
        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return str_repeat("\x00", 16);
        }
        return $packed;
    }

    /**
     * The all-0xff "unknown"/placeholder address RakNet uses to pad the
     * "Internal IDs" list in Connection Request Accepted / New Incoming
     * Connection. Per the wiki, 255.255.255.255:19132 is known to work.
     */
    public static function unknown(): self
    {
        return new self('255.255.255.255', 19132, 4);
    }

    public function equals(self $other): bool
    {
        return $this->address === $other->address
            && $this->port === $other->port
            && $this->version === $other->version;
    }

    public function __toString(): string
    {
        return $this->version === 6
            ? "[{$this->address}]:{$this->port}"
            : "{$this->address}:{$this->port}";
    }
}
