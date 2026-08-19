<?php

declare(strict_types=1);

namespace RakNet\Utils;

use RuntimeException;

/**
 * Low level byte buffer reader/writer.
 *
 * RakNet mixes endianness depending on the field:
 *  - Most "framing" integers (uint24, compound size/id/index, sequence numbers)
 *    are LITTLE endian.
 *  - Most "packet body" scalar fields (Long, Int, short, unsigned short) as
 *    documented on the wiki are BIG endian (this matches the original RakNet
 *    C++ implementation, which serializes multi-byte fields MSB first).
 *
 * Each method below is explicit about which endianness it uses so callers
 * never have to guess.
 */
class BinaryStream
{
    private string $buffer;
    private int $offset;

    public function __construct(string $buffer = '', int $offset = 0)
    {
        $this->buffer = $buffer;
        $this->offset = $offset;
    }

    public static function fromString(string $buffer): self
    {
        return new self($buffer, 0);
    }

    public function getBuffer(): string
    {
        return $this->buffer;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function setOffset(int $offset): void
    {
        $this->offset = $offset;
    }

    public function getRemaining(): string
    {
        return substr($this->buffer, $this->offset);
    }

    public function feof(): bool
    {
        return $this->offset >= strlen($this->buffer);
    }

    public function getLength(): int
    {
        return strlen($this->buffer);
    }

    /**
     * Read $len raw bytes. Throws if not enough data is left, since a
     * truncated read almost always means an upstream framing bug rather
     * than something the caller should silently tolerate.
     */
    public function get(int $len): string
    {
        if ($len < 0) {
            throw new RuntimeException("Cannot read negative length");
        }
        if ($len === 0) {
            return '';
        }
        if ($this->offset + $len > strlen($this->buffer)) {
            throw new RuntimeException(sprintf(
                "Not enough bytes to read: requested %d, have %d (offset %d, total %d)",
                $len,
                strlen($this->buffer) - $this->offset,
                $this->offset,
                strlen($this->buffer)
            ));
        }
        $bytes = substr($this->buffer, $this->offset, $len);
        $this->offset += $len;
        return $bytes;
    }

    public function put(string $bytes): void
    {
        $this->buffer .= $bytes;
    }

    // ---- unsigned 8 bit ----

    public function getByte(): int
    {
        return ord($this->get(1));
    }

    public function putByte(int $value): void
    {
        $this->buffer .= chr($value & 0xff);
    }

    public function getBool(): bool
    {
        return $this->getByte() !== 0;
    }

    public function putBool(bool $value): void
    {
        $this->putByte($value ? 1 : 0);
    }

    // ---- 16 bit, big endian (wire field order per wiki) ----

    public function getShort(): int
    {
        $v = unpack('n', $this->get(2))[1];
        // sign-extend to PHP int if top bit set
        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    public function putShort(int $value): void
    {
        $this->buffer .= pack('n', $value & 0xffff);
    }

    public function getUnsignedShort(): int
    {
        return unpack('n', $this->get(2))[1];
    }

    public function putUnsignedShort(int $value): void
    {
        $this->buffer .= pack('n', $value & 0xffff);
    }

    // ---- 16 bit, little endian (used inside Frame Set "Length IN BITS" is
    // actually big endian per real-world RakNet implementations; kept here
    // for completeness / fragment fields that need LE) ----

    public function getLShort(): int
    {
        return unpack('v', $this->get(2))[1];
    }

    public function putLShort(int $value): void
    {
        $this->buffer .= pack('v', $value & 0xffff);
    }

    // ---- 24 bit little endian unsigned (uint24le) ----

    public function getUnsignedTriad(): int
    {
        $bytes = $this->get(3);
        $unpacked = unpack('C3', $bytes);
        return $unpacked[1] | ($unpacked[2] << 8) | ($unpacked[3] << 16);
    }

    public function putUnsignedTriad(int $value): void
    {
        $this->buffer .= chr($value & 0xff) . chr(($value >> 8) & 0xff) . chr(($value >> 16) & 0xff);
    }

    // ---- 32 bit, big endian signed Int ----

    public function getInt(): int
    {
        $v = unpack('N', $this->get(4))[1];
        if ($v >= 0x80000000) {
            $v -= 0x100000000;
        }
        return $v;
    }

    public function putInt(int $value): void
    {
        $this->buffer .= pack('N', $value & 0xffffffff);
    }

    // ---- 32 bit, little endian, used for Compound Size in fragments ----

    public function getLInt(): int
    {
        $v = unpack('V', $this->get(4))[1];
        if ($v >= 0x80000000) {
            $v -= 0x100000000;
        }
        return $v;
    }

    public function putLInt(int $value): void
    {
        $this->buffer .= pack('V', $value & 0xffffffff);
    }

    // ---- 64 bit, big endian signed Long ----

    public function getLong(): int
    {
        $bytes = $this->get(8);
        $unpacked = unpack('J', $bytes)[1]; // J = unsigned 64 bit big endian (PHP >= 5.6.3)
        // PHP ints are 64-bit signed on 64-bit builds; values above PHP_INT_MAX
        // will already have wrapped into negative via unpack's internal cast,
        // which matches two's complement signed semantics we want here.
        return $unpacked;
    }

    public function putLong(int $value): void
    {
        $this->buffer .= pack('J', $value);
    }

    // ---- string: unsigned short length prefix (big endian) + bytes ----

    public function getString(): string
    {
        $len = $this->getUnsignedShort();
        return $this->get($len);
    }

    public function putString(string $value): void
    {
        $this->putUnsignedShort(strlen($value));
        $this->buffer .= $value;
    }

    // ---- Magic (16 bytes fixed) ----

    public const MAGIC = "\x00\xff\xff\x00\xfe\xfe\xfe\xfe\xfd\xfd\xfd\xfd\x12\x34\x56\x78";

    public function getMagic(): string
    {
        return $this->get(16);
    }

    public function putMagic(): void
    {
        $this->buffer .= self::MAGIC;
    }

    public static function checkMagic(string $bytes): bool
    {
        return $bytes === self::MAGIC;
    }
}
