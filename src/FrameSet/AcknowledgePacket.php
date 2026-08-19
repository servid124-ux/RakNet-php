<?php

declare(strict_types=1);

namespace RakNet\FrameSet;

use RakNet\Utils\BinaryStream;

/**
 * Shared implementation for ACK (0xc0) and NACK (0xa0).
 *
 * Wire format:
 *   short   record count
 *   for each record:
 *     bool  isSingle   true = single sequence number, false = range
 *     if single: uint24le sequence number
 *     if range:  uint24le start, uint24le end
 *
 * We store the logical set of sequence numbers as a plain int array and
 * do the run-length compression into ranges at encode time, since that's
 * both simpler to reason about and simpler to unit test than maintaining
 * ranges directly while acking packets one at a time.
 */
final class AcknowledgePacket
{
    /** @var int[] sorted, unique sequence numbers */
    private array $sequenceNumbers = [];

    public function __construct(int $packetId)
    {
        $this->packetId = $packetId;
    }

    public int $packetId;

    /**
     * @param int[] $sequenceNumbers
     */
    public static function forSequenceNumbers(int $packetId, array $sequenceNumbers): self
    {
        $packet = new self($packetId);
        $packet->setSequenceNumbers($sequenceNumbers);
        return $packet;
    }

    /**
     * @param int[] $sequenceNumbers
     */
    public function setSequenceNumbers(array $sequenceNumbers): void
    {
        $unique = array_values(array_unique($sequenceNumbers));
        sort($unique, SORT_NUMERIC);
        $this->sequenceNumbers = $unique;
    }

    /**
     * @return int[]
     */
    public function getSequenceNumbers(): array
    {
        return $this->sequenceNumbers;
    }

    /**
     * @return array<int, array{0:int,1:int}> list of [start, end] ranges (inclusive)
     */
    private function toRanges(): array
    {
        $ranges = [];
        $count = count($this->sequenceNumbers);
        $i = 0;
        while ($i < $count) {
            $start = $this->sequenceNumbers[$i];
            $end = $start;
            $j = $i + 1;
            while ($j < $count && $this->sequenceNumbers[$j] === $end + 1) {
                $end = $this->sequenceNumbers[$j];
                $j++;
            }
            $ranges[] = [$start, $end];
            $i = $j;
        }
        return $ranges;
    }

    public function encode(): string
    {
        $stream = new BinaryStream();
        $stream->putByte($this->packetId);

        $ranges = $this->toRanges();
        $stream->putShort(count($ranges));

        foreach ($ranges as [$start, $end]) {
            if ($start === $end) {
                $stream->putBool(true); // single
                $stream->putUnsignedTriad($start);
            } else {
                $stream->putBool(false); // range
                $stream->putUnsignedTriad($start);
                $stream->putUnsignedTriad($end);
            }
        }

        return $stream->getBuffer();
    }

    public static function decode(string $buffer): self
    {
        $stream = BinaryStream::fromString($buffer);
        $packetId = $stream->getByte();
        $packet = new self($packetId);

        $recordCount = $stream->getShort();
        $sequenceNumbers = [];

        for ($i = 0; $i < $recordCount; $i++) {
            $isSingle = $stream->getBool();
            if ($isSingle) {
                $sequenceNumbers[] = $stream->getUnsignedTriad();
            } else {
                $start = $stream->getUnsignedTriad();
                $end = $stream->getUnsignedTriad();
                for ($seq = $start; $seq <= $end; $seq++) {
                    $sequenceNumbers[] = $seq;
                }
            }
        }

        $packet->setSequenceNumbers($sequenceNumbers);
        return $packet;
    }
}
