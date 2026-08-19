<?php

declare(strict_types=1);

namespace RakNet\FrameSet;

/**
 * Reassembles fragmented Frames (frames with the FLAG_FRAGMENTED bit set)
 * back into a single logical message body.
 *
 * Splitting is the mirror operation and lives in Session, since it needs
 * to assign reliable/ordered indexes per-fragment which is session state.
 */
final class FragmentAssembler
{
    /**
     * compoundId => [fragmentIndex => body]
     * @var array<int, array<int, string>>
     */
    private array $parts = [];

    /**
     * compoundId => expected compound size
     * @var array<int, int>
     */
    private array $expectedSize = [];

    /**
     * Feed a fragmented frame in. Returns the reassembled body once all
     * fragments for its compound id have arrived, otherwise null.
     */
    public function add(Frame $frame): ?string
    {
        $id = $frame->compoundId;

        $this->expectedSize[$id] = $frame->compoundSize;
        $this->parts[$id][$frame->fragmentIndex] = $frame->body;

        if (count($this->parts[$id]) < $this->expectedSize[$id]) {
            return null;
        }

        // All fragments present; make sure they're contiguous 0..n-1 before
        // concatenating, since a malicious/broken peer could otherwise send
        // a sparse set that happens to match the count.
        ksort($this->parts[$id], SORT_NUMERIC);
        $expectedIndex = 0;
        $body = '';
        foreach ($this->parts[$id] as $index => $chunk) {
            if ($index !== $expectedIndex) {
                // Incomplete/out of order compound; keep waiting.
                return null;
            }
            $body .= $chunk;
            $expectedIndex++;
        }

        unset($this->parts[$id], $this->expectedSize[$id]);
        return $body;
    }

    public function reset(): void
    {
        $this->parts = [];
        $this->expectedSize = [];
    }
}
