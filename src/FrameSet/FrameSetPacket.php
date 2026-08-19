<?php

declare(strict_types=1);

namespace RakNet\FrameSet;

use RakNet\Protocol\MessageIdentifiers;
use RakNet\Utils\BinaryStream;

/**
 * The "Frame Set Packet" from the wiki: packet ID in 0x80..0x8d, followed by
 * a uint24le datagram sequence number, followed by one or more Frames packed
 * back-to-back until the buffer is exhausted.
 *
 * We always write 0x80 as the packet ID; the 0x80-0x8d range appears to be
 * a historical artifact of the original RakNet implementation (order
 * channel encoded in the low nibble in very old versions) and modern
 * implementations (and this one) just use 0x80 for everything.
 */
final class FrameSetPacket
{
    public int $sequenceNumber = 0;

    /** @var Frame[] */
    public array $frames = [];

    public function addFrame(Frame $frame): void
    {
        $this->frames[] = $frame;
    }

    public function getByteLength(): int
    {
        $len = 1 + 3; // packet id + sequence number
        foreach ($this->frames as $frame) {
            $len += $frame->getByteLength();
        }
        return $len;
    }

    public function encode(): string
    {
        $stream = new BinaryStream();
        $stream->putByte(MessageIdentifiers::ID_FRAME_SET_PACKET_BEGIN);
        $stream->putUnsignedTriad($this->sequenceNumber);
        foreach ($this->frames as $frame) {
            $frame->encode($stream);
        }
        return $stream->getBuffer();
    }

    public static function decode(string $buffer): self
    {
        $stream = BinaryStream::fromString($buffer);
        $stream->getByte(); // packet id, already validated by caller
        $packet = new self();
        $packet->sequenceNumber = $stream->getUnsignedTriad();

        while (!$stream->feof()) {
            $packet->frames[] = Frame::decode($stream);
        }

        return $packet;
    }
}
