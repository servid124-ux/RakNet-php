<?php

declare(strict_types=1);

namespace RakNet\Session;

use RakNet\FrameSet\AcknowledgePacket;
use RakNet\FrameSet\Frame;
use RakNet\FrameSet\FragmentAssembler;
use RakNet\FrameSet\FrameSetPacket;
use RakNet\FrameSet\OrderingChannel;
use RakNet\FrameSet\Reliability;
use RakNet\Protocol\DataType\InternetAddress;
use RakNet\Protocol\MessageIdentifiers;

/**
 * Represents one RakNet peer connection (used both client-side, where
 * there's exactly one Session, and server-side, where the server keeps one
 * Session per connected client keyed by address).
 *
 * This class is transport-agnostic: it produces/consumes raw UDP payload
 * strings via queueDatagramOut()/handleDatagram(), and the actual socket
 * I/O lives in Socket/. This split makes the reliability logic unit
 * testable without a real network.
 */
class Session
{
    private const MAX_ORDER_CHANNELS = 32;

    // Resend an un-acked reliable frame after this many seconds.
    private const RESEND_TIMEOUT = 1.5;

    // Fragment outgoing bodies larger than (mtu - overhead) into this size.
    private const FRAME_HEADER_OVERHEAD = 4 + 3 + 3 + 4; // reliable+ordered+fragment worst case, generous

    public readonly InternetAddress $remoteAddress;
    public readonly int $remoteGuid;
    public int $mtu;

    public SessionState $state = SessionState::UNCONNECTED;

    // --- outgoing reliability bookkeeping ---
    private int $nextDatagramSequenceNumber = 0;
    private int $nextReliableIndex = 0;
    private int $nextSequencedIndex = 0;
    /** @var int[] one next-ordered-index counter per channel */
    private array $nextOrderedIndex = [];
    private int $nextCompoundId = 0;

    /** @var array<int, array{packet: FrameSetPacket, sentAt: float}> keyed by sequence number, only entries containing >=1 reliable frame */
    private array $sentDatagrams = [];

    /** @var Frame[] frames queued but not yet flushed into a datagram */
    private array $outgoingFrameQueue = [];

    // --- incoming reliability bookkeeping ---
    /** @var array<int, true> received datagram sequence numbers, for detecting gaps -> NACK */
    private array $receivedSequenceNumbers = [];
    private int $highestReceivedSequenceNumber = -1;

    /** @var array<int, true> reliable-frame indexes already delivered, to drop duplicates on resend */
    private array $receivedReliableIndexes = [];

    private FragmentAssembler $fragmentAssembler;
    /** @var OrderingChannel[] */
    private array $orderingChannels = [];

    /** @var string[] queue of fully-decoded, in-order message bodies ready for the application layer */
    private array $incomingMessageQueue = [];

    /** @var int[] sequence numbers to ACK on next flush */
    private array $pendingAcks = [];
    /** @var int[] sequence numbers to NACK on next flush */
    private array $pendingNacks = [];

    public float $lastPacketReceivedAt;
    private int $clientOrServerGuid;

    public function __construct(InternetAddress $remoteAddress, int $remoteGuid, int $mtu, int $localGuid)
    {
        $this->remoteAddress = $remoteAddress;
        $this->remoteGuid = $remoteGuid;
        $this->mtu = $mtu;
        $this->clientOrServerGuid = $localGuid;
        $this->fragmentAssembler = new FragmentAssembler();
        $this->lastPacketReceivedAt = microtime(true);

        for ($i = 0; $i < self::MAX_ORDER_CHANNELS; $i++) {
            $this->orderingChannels[$i] = new OrderingChannel();
            $this->nextOrderedIndex[$i] = 0;
        }
    }

    // =================================================================
    // Sending application-level messages (queues frames; actual UDP send
    // happens when the socket layer calls flush())
    // =================================================================

    public function send(string $body, int $reliability = Reliability::RELIABLE_ORDERED, int $orderChannel = 0): void
    {
        $maxBodySize = max(64, $this->mtu - 28 /* udp/ip */ - 1 /* frameset id */ - 3 /* seq num */ - self::FRAME_HEADER_OVERHEAD);

        if (strlen($body) <= $maxBodySize) {
            $this->outgoingFrameQueue[] = $this->buildFrame($body, $reliability, $orderChannel);
            return;
        }

        // Needs fragmentation: split into chunks and mark each with the
        // same compound id, incrementing fragment index.
        $chunks = str_split($body, $maxBodySize);
        $compoundId = $this->nextCompoundId++ & 0xffff;
        $compoundSize = count($chunks);

        // A fragmented reliable-ordered message must share ONE reliable
        // index sequence per fragment (each fragment is its own reliable
        // frame) but only ONE ordered index for the whole compound, since
        // the higher layer treats it as a single ordered message once
        // reassembled server/client-side implementations agree on this by
        // assigning the ordered index to every fragment identically.
        $orderedIndex = Reliability::isOrdered($reliability) ? $this->nextOrderedIndex[$orderChannel]++ : 0;
        $sequencedIndex = Reliability::isSequenced($reliability) ? $this->nextSequencedIndex++ : 0;

        foreach ($chunks as $index => $chunk) {
            $frame = new Frame($reliability, $chunk);
            $frame->fragmented = true;
            $frame->compoundId = $compoundId;
            $frame->compoundSize = $compoundSize;
            $frame->fragmentIndex = $index;

            if (Reliability::isReliable($reliability)) {
                $frame->reliableIndex = $this->nextReliableIndex++;
            }
            if (Reliability::isOrdered($reliability)) {
                $frame->orderedIndex = $orderedIndex;
                $frame->orderChannel = $orderChannel;
            }
            if (Reliability::isSequenced($reliability)) {
                $frame->sequencedIndex = $sequencedIndex;
            }

            $this->outgoingFrameQueue[] = $frame;
        }
    }

    private function buildFrame(string $body, int $reliability, int $orderChannel): Frame
    {
        $frame = new Frame($reliability, $body);

        if (Reliability::isReliable($reliability)) {
            $frame->reliableIndex = $this->nextReliableIndex++;
        }
        if (Reliability::isSequenced($reliability)) {
            $frame->sequencedIndex = $this->nextSequencedIndex++;
        }
        if (Reliability::isOrdered($reliability)) {
            $frame->orderedIndex = $this->nextOrderedIndex[$orderChannel]++;
            $frame->orderChannel = $orderChannel;
        }

        return $frame;
    }

    /**
     * Pack all queued frames into one or more FrameSetPacket datagrams,
     * respecting MTU, and return the raw bytes ready to hand to the socket.
     * Also produces any pending ACK/NACK datagrams.
     *
     * @return string[] raw UDP payloads to send, in order
     */
    public function flush(): array
    {
        $out = [];

        if (!empty($this->pendingAcks)) {
            $out[] = AcknowledgePacket::forSequenceNumbers(MessageIdentifiers::ID_ACK, $this->pendingAcks)->encode();
            $this->pendingAcks = [];
        }
        if (!empty($this->pendingNacks)) {
            $out[] = AcknowledgePacket::forSequenceNumbers(MessageIdentifiers::ID_NACK, $this->pendingNacks)->encode();
            $this->pendingNacks = [];
        }

        if (empty($this->outgoingFrameQueue)) {
            return $out;
        }

        $maxDatagramSize = max(128, $this->mtu - 28);
        $current = new FrameSetPacket();
        $currentSize = 1 + 3; // id + seq num

        foreach ($this->outgoingFrameQueue as $frame) {
            $frameLen = $frame->getByteLength();
            if ($currentSize + $frameLen > $maxDatagramSize && !empty($current->frames)) {
                $out[] = $this->sealDatagram($current);
                $current = new FrameSetPacket();
                $currentSize = 1 + 3;
            }
            $current->addFrame($frame);
            $currentSize += $frameLen;
        }

        if (!empty($current->frames)) {
            $out[] = $this->sealDatagram($current);
        }

        $this->outgoingFrameQueue = [];

        return $out;
    }

    private function sealDatagram(FrameSetPacket $packet): string
    {
        $packet->sequenceNumber = $this->nextDatagramSequenceNumber++;

        $hasReliable = false;
        foreach ($packet->frames as $frame) {
            if (Reliability::isReliable($frame->reliability)) {
                $hasReliable = true;
                break;
            }
        }
        if ($hasReliable) {
            $this->sentDatagrams[$packet->sequenceNumber] = ['packet' => $packet, 'sentAt' => microtime(true)];
        }

        return $packet->encode();
    }

    /**
     * Should be called periodically (e.g. every tick) to resend any
     * reliable datagrams that haven't been ACKed within the timeout.
     *
     * @return string[] raw UDP payloads to resend
     */
    public function tickResend(): array
    {
        $now = microtime(true);
        $out = [];

        foreach ($this->sentDatagrams as $seq => $entry) {
            if ($now - $entry['sentAt'] < self::RESEND_TIMEOUT) {
                continue;
            }
            // Resend under a NEW sequence number, per standard RakNet
            // behaviour: reliable frame indexes are preserved (so the
            // remote peer's dedup logic still recognizes it), but the
            // datagram sequence number is fresh.
            unset($this->sentDatagrams[$seq]);
            /** @var FrameSetPacket $packet */
            $packet = $entry['packet'];
            $out[] = $this->sealDatagram($packet);
        }

        return $out;
    }

    // =================================================================
    // Receiving raw datagrams from the socket layer
    // =================================================================

    public function handleAck(AcknowledgePacket $ack): void
    {
        foreach ($ack->getSequenceNumbers() as $seq) {
            unset($this->sentDatagrams[$seq]);
        }
    }

    public function handleNack(AcknowledgePacket $nack): array
    {
        $out = [];
        foreach ($nack->getSequenceNumbers() as $seq) {
            if (!isset($this->sentDatagrams[$seq])) {
                continue;
            }
            $entry = $this->sentDatagrams[$seq];
            unset($this->sentDatagrams[$seq]);
            $out[] = $this->sealDatagram($entry['packet']);
        }
        return $out;
    }

    /**
     * Feed in a decoded FrameSetPacket (already identified via
     * MessageIdentifiers::isFrameSetPacket() by the caller). Handles gap
     * detection for ACK/NACK and reassembly; fully-ready application
     * message bodies become available via drainIncomingMessages().
     */
    public function handleFrameSetPacket(FrameSetPacket $packet): void
    {
        $seq = $packet->sequenceNumber;
        $this->lastPacketReceivedAt = microtime(true);

        if (isset($this->receivedSequenceNumbers[$seq])) {
            // Duplicate datagram (peer resent before our ACK arrived); we
            // still must ACK it again but don't reprocess frames.
            $this->pendingAcks[] = $seq;
            return;
        }
        $this->receivedSequenceNumbers[$seq] = true;
        $this->pendingAcks[] = $seq;

        if ($seq > $this->highestReceivedSequenceNumber) {
            // Any sequence numbers strictly between the previous highest
            // and this one that we haven't seen yet are gaps -> NACK them.
            for ($missing = $this->highestReceivedSequenceNumber + 1; $missing < $seq; $missing++) {
                if (!isset($this->receivedSequenceNumbers[$missing])) {
                    $this->pendingNacks[] = $missing;
                }
            }
            $this->highestReceivedSequenceNumber = $seq;
        }

        foreach ($packet->frames as $frame) {
            $this->handleFrame($frame);
        }
    }

    private function handleFrame(Frame $frame): void
    {
        if (Reliability::isReliable($frame->reliability)) {
            if (isset($this->receivedReliableIndexes[$frame->reliableIndex])) {
                return; // duplicate
            }
            $this->receivedReliableIndexes[$frame->reliableIndex] = true;
        }

        if ($frame->fragmented) {
            $body = $this->fragmentAssembler->add($frame);
            if ($body === null) {
                return; // waiting on more fragments
            }
            $this->deliverReassembled($body, $frame->reliability, $frame->orderChannel, $frame->orderedIndex, $frame->sequencedIndex);
            return;
        }

        $this->deliverReassembled($frame->body, $frame->reliability, $frame->orderChannel, $frame->orderedIndex, $frame->sequencedIndex);
    }

    private function deliverReassembled(string $body, int $reliability, int $orderChannel, int $orderedIndex, int $sequencedIndex): void
    {
        if (Reliability::isSequenced($reliability)) {
            $channel = $this->orderingChannels[$orderChannel] ?? null;
            $ready = $channel?->receiveSequenced($sequencedIndex, $body);
            if ($ready !== null) {
                $this->incomingMessageQueue[] = $ready;
            }
            return;
        }

        if (Reliability::isOrdered($reliability)) {
            $channel = $this->orderingChannels[$orderChannel] ?? null;
            $ready = $channel?->receiveOrdered($orderedIndex, $body) ?? [$body];
            foreach ($ready as $msg) {
                $this->incomingMessageQueue[] = $msg;
            }
            return;
        }

        // Unreliable / reliable (unordered): deliver immediately.
        $this->incomingMessageQueue[] = $body;
    }

    /**
     * @return string[] application message bodies ready for processing, in delivery order
     */
    public function drainIncomingMessages(): array
    {
        $out = $this->incomingMessageQueue;
        $this->incomingMessageQueue = [];
        return $out;
    }

    public function hasPendingAckWork(): bool
    {
        return !empty($this->pendingAcks) || !empty($this->pendingNacks) || !empty($this->outgoingFrameQueue);
    }
}
