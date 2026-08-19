<?php

declare(strict_types=1);

namespace RakNet\FrameSet;

/**
 * Reliability types from the "Frame Set Packet" table on the wiki.
 * Encoded in the top 3 bits of the frame's flags byte.
 */
final class Reliability
{
    public const UNRELIABLE = 0;
    public const UNRELIABLE_SEQUENCED = 1;
    public const RELIABLE = 2;
    public const RELIABLE_ORDERED = 3;
    public const RELIABLE_SEQUENCED = 4;
    public const UNRELIABLE_WITH_ACK_RECEIPT = 5;
    public const RELIABLE_WITH_ACK_RECEIPT = 6;
    public const RELIABLE_ORDERED_WITH_ACK_RECEIPT = 7;

    public static function isReliable(int $reliability): bool
    {
        return in_array($reliability, [
            self::RELIABLE,
            self::RELIABLE_ORDERED,
            self::RELIABLE_SEQUENCED,
            self::RELIABLE_WITH_ACK_RECEIPT,
            self::RELIABLE_ORDERED_WITH_ACK_RECEIPT,
        ], true);
    }

    public static function isSequenced(int $reliability): bool
    {
        return in_array($reliability, [
            self::UNRELIABLE_SEQUENCED,
            self::RELIABLE_SEQUENCED,
        ], true);
    }

    /**
     * Per the wiki: "Sequenced implies ordered." Both ordered-index and
     * order-channel fields are present for sequenced reliabilities too.
     */
    public static function isOrdered(int $reliability): bool
    {
        return in_array($reliability, [
            self::UNRELIABLE_SEQUENCED,
            self::RELIABLE_ORDERED,
            self::RELIABLE_SEQUENCED,
            self::RELIABLE_ORDERED_WITH_ACK_RECEIPT,
        ], true);
    }

    public static function hasAckReceipt(int $reliability): bool
    {
        return in_array($reliability, [
            self::UNRELIABLE_WITH_ACK_RECEIPT,
            self::RELIABLE_WITH_ACK_RECEIPT,
            self::RELIABLE_ORDERED_WITH_ACK_RECEIPT,
        ], true);
    }
}
