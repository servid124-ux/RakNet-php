<?php

declare(strict_types=1);

namespace RakNet\FrameSet;

/**
 * Handles in-order delivery for a single order channel (0-255 possible,
 * RakNet packets carry a channel byte per the wiki).
 *
 * - Reliable ordered: buffer out-of-order arrivals, release a contiguous
 *   run starting at the next expected index once it exists.
 * - Sequenced (unreliable/reliable sequenced): no buffering, just drop
 *   anything at or below the highest sequenced index already seen.
 */
final class OrderingChannel
{
    private int $expectedOrderedIndex = 0;
    private int $highestSequencedIndex = -1;

    /** @var array<int, string> orderedIndex => body, waiting for gap to fill */
    private array $outOfOrder = [];

    /**
     * @return string[] messages now ready for delivery, in order
     */
    public function receiveOrdered(int $orderedIndex, string $body): array
    {
        if ($orderedIndex < $this->expectedOrderedIndex) {
            // Duplicate / already delivered.
            return [];
        }

        $this->outOfOrder[$orderedIndex] = $body;

        $ready = [];
        while (isset($this->outOfOrder[$this->expectedOrderedIndex])) {
            $ready[] = $this->outOfOrder[$this->expectedOrderedIndex];
            unset($this->outOfOrder[$this->expectedOrderedIndex]);
            $this->expectedOrderedIndex++;
        }

        return $ready;
    }

    /**
     * Sequenced messages piggyback on an ordered index too (per the wiki,
     * "sequenced implies ordered"), but delivery rule is different: only
     * deliver if it's newer than the highest sequenced index seen so far,
     * and never buffer.
     */
    public function receiveSequenced(int $sequencedIndex, string $body): ?string
    {
        if ($sequencedIndex <= $this->highestSequencedIndex) {
            return null;
        }
        $this->highestSequencedIndex = $sequencedIndex;
        return $body;
    }
}
