<?php

declare(strict_types=1);

namespace RakNet\FrameSet;

use RakNet\Utils\BinaryStream;

/**
 * A single Frame ("Frames" entry in the wiki's Frame Set Packet table).
 *
 * Layout:
 *   byte            flags               top 3 bits = reliability, bit 4 (0x10) = fragmented
 *   unsigned short  length in BITS      length of body, in bits (not bytes!)
 *   uint24le        reliable frame index    only if reliable
 *   uint24le        sequenced frame index   only if sequenced
 *   uint24le        ordered frame index     only if ordered
 *   byte            order channel           only if ordered
 *   int (LE)        compound size           only if fragmented
 *   short (LE)      compound id             only if fragmented
 *   int (LE)        fragment index          only if fragmented
 *   bytes           body                    ceil(length/8) bytes
 */
final class Frame
{
    private const FLAG_FRAGMENTED = 0x10;

    public int $reliability;
    public bool $fragmented = false;

    public int $reliableIndex = 0;
    public int $sequencedIndex = 0;
    public int $orderedIndex = 0;
    public int $orderChannel = 0;

    public int $compoundSize = 0;
    public int $compoundId = 0;
    public int $fragmentIndex = 0;

    public string $body = '';

    public function __construct(int $reliability, string $body = '')
    {
        $this->reliability = $reliability;
        $this->body = $body;
    }

    public function getByteLength(): int
    {
        // flags(1) + length-in-bits(2) + body
        $len = 1 + 2 + strlen($this->body);
        if (Reliability::isReliable($this->reliability)) {
            $len += 3;
        }
        if (Reliability::isSequenced($this->reliability)) {
            $len += 3;
        }
        if (Reliability::isOrdered($this->reliability)) {
            $len += 3 + 1;
        }
        if ($this->fragmented) {
            $len += 4 + 2 + 4;
        }
        return $len;
    }

    public function encode(BinaryStream $stream): void
    {
        $flags = ($this->reliability & 0b111) << 5;
        if ($this->fragmented) {
            $flags |= self::FLAG_FRAGMENTED;
        }
        $stream->putByte($flags);
        $stream->putUnsignedShort(strlen($this->body) * 8);

        if (Reliability::isReliable($this->reliability)) {
            $stream->putUnsignedTriad($this->reliableIndex);
        }
        if (Reliability::isSequenced($this->reliability)) {
            $stream->putUnsignedTriad($this->sequencedIndex);
        }
        if (Reliability::isOrdered($this->reliability)) {
            $stream->putUnsignedTriad($this->orderedIndex);
            $stream->putByte($this->orderChannel);
        }
        if ($this->fragmented) {
            $stream->putLInt($this->compoundSize);
            $stream->putLShort($this->compoundId);
            $stream->putLInt($this->fragmentIndex);
        }

        $stream->put($this->body);
    }

    public static function decode(BinaryStream $stream): self
    {
        $flags = $stream->getByte();
        $reliability = ($flags >> 5) & 0b111;
        $fragmented = ($flags & self::FLAG_FRAGMENTED) !== 0;

        $lengthBits = $stream->getUnsignedShort();
        $lengthBytes = (int) ceil($lengthBits / 8);

        $frame = new self($reliability);
        $frame->fragmented = $fragmented;

        if (Reliability::isReliable($reliability)) {
            $frame->reliableIndex = $stream->getUnsignedTriad();
        }
        if (Reliability::isSequenced($reliability)) {
            $frame->sequencedIndex = $stream->getUnsignedTriad();
        }
        if (Reliability::isOrdered($reliability)) {
            $frame->orderedIndex = $stream->getUnsignedTriad();
            $frame->orderChannel = $stream->getByte();
        }
        if ($fragmented) {
            $frame->compoundSize = $stream->getLInt();
            $frame->compoundId = $stream->getLShort();
            $frame->fragmentIndex = $stream->getLInt();
        }

        $frame->body = $stream->get($lengthBytes);

        return $frame;
    }
}
