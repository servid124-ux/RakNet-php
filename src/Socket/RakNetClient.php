<?php

declare(strict_types=1);

namespace RakNet\Socket;

use RakNet\FrameSet\AcknowledgePacket;
use RakNet\FrameSet\FrameSetPacket;
use RakNet\FrameSet\Reliability;
use RakNet\Protocol\ConnectedPackets;
use RakNet\Protocol\DataType\InternetAddress;
use RakNet\Protocol\MessageIdentifiers;
use RakNet\Protocol\OfflinePackets;
use RakNet\Protocol\PacketDispatcher;
use RakNet\Session\Session;
use RakNet\Session\SessionState;
use RuntimeException;
use Socket;

/**
 * A RakNet client. Usage:
 *
 *   $client = new RakNetClient('127.0.0.1', 19132);
 *   $client->connect();
 *   while ($client->getState() !== SessionState::CONNECTED) {
 *       $client->tick();
 *       usleep(10_000);
 *   }
 *   $client->send($body);
 *   foreach ($client->receive() as $message) { ... }
 */
class RakNetClient
{
    private Socket $socket;
    private string $remoteIp;
    private int $remotePort;
    private int $protocolVersion;
    private int $clientGuid;

    private ?Session $session = null;
    private float $connectStartedAt = 0.0;
    private int $mtuAttemptIndex = 0;

    /** MTU sizes to try, largest first, shrinking until the server responds. */
    private const MTU_CANDIDATES = [1400, 1200, 576];
    private const OPEN_CONNECTION_RETRY_INTERVAL = 0.5;
    private const OPEN_CONNECTION_MAX_ATTEMPTS_PER_MTU = 4;

    private int $requestAttemptsAtCurrentMtu = 0;
    private float $lastRequestSentAt = 0.0;

    /** @var string[] fully processed application messages awaiting receive() */
    private array $applicationQueue = [];

    public function __construct(string $remoteIp, int $remotePort, int $protocolVersion = 11)
    {
        $this->remoteIp = $remoteIp;
        $this->remotePort = $remotePort;
        $this->protocolVersion = $protocolVersion;
        $this->clientGuid = self::randomGuid();

        $sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($sock === false) {
            throw new RuntimeException('Failed to create UDP socket: ' . socket_strerror(socket_last_error()));
        }
        socket_set_nonblock($sock);
        $this->socket = $sock;
    }

    private static function randomGuid(): int
    {
        // 63-bit random value packed into a signed 64-bit int.
        $high = random_int(0, 0x7fffffff);
        $low = random_int(0, 0xffffffff);
        return ($high << 32) | $low;
    }

    public function getState(): SessionState
    {
        return $this->session?->state ?? SessionState::UNCONNECTED;
    }

    public function getGuid(): int
    {
        return $this->clientGuid;
    }

    /**
     * Kick off the handshake. Call tick() repeatedly afterwards to drive it
     * (and to keep the connection alive / process incoming data).
     */
    public function connect(): void
    {
        $this->connectStartedAt = microtime(true);
        $this->mtuAttemptIndex = 0;
        $this->requestAttemptsAtCurrentMtu = 0;
        $this->sendOpenConnectionRequest1();
    }

    private function sendOpenConnectionRequest1(): void
    {
        $mtu = self::MTU_CANDIDATES[$this->mtuAttemptIndex] ?? end(self::MTU_CANDIDATES);
        // Padding length such that padding + 46 == desired mtu (see wiki notes)
        $padding = max(0, $mtu - 46);
        $payload = OfflinePackets::encodeOpenConnectionRequest1($this->protocolVersion, $padding);
        $this->sendRaw($payload);
        $this->lastRequestSentAt = microtime(true);
        $this->requestAttemptsAtCurrentMtu++;
    }

    /**
     * Drives timers (handshake retries, resend, keepalive) and processes
     * any datagrams currently waiting on the socket. Call this frequently
     * (e.g. every 10-50ms) from your own loop.
     */
    public function tick(): void
    {
        $this->pollSocket();

        if ($this->session === null || $this->session->state === SessionState::UNCONNECTED) {
            $this->tickHandshakeRetry();
            return;
        }

        if ($this->session->state === SessionState::CONNECTED
            || $this->session->state === SessionState::CONNECTING_HANDSHAKE) {
            foreach ($this->session->tickResend() as $payload) {
                $this->sendRaw($payload);
            }
            foreach ($this->session->flush() as $payload) {
                $this->sendRaw($payload);
            }
        }
    }

    private function tickHandshakeRetry(): void
    {
        if ($this->lastRequestSentAt === 0.0) {
            return;
        }
        $elapsed = microtime(true) - $this->lastRequestSentAt;
        if ($elapsed < self::OPEN_CONNECTION_RETRY_INTERVAL) {
            return;
        }

        if ($this->requestAttemptsAtCurrentMtu >= self::OPEN_CONNECTION_MAX_ATTEMPTS_PER_MTU) {
            $this->mtuAttemptIndex++;
            if (!isset(self::MTU_CANDIDATES[$this->mtuAttemptIndex])) {
                throw new RuntimeException("RakNet handshake failed: server did not respond to Open Connection Request 1 at any MTU size");
            }
            $this->requestAttemptsAtCurrentMtu = 0;
        }

        $this->sendOpenConnectionRequest1();
    }

    /**
     * Queue an application message for sending. No-op (silently dropped)
     * if the session isn't connected yet - check getState() first.
     */
    public function send(string $body, ?int $reliability = null, int $orderChannel = 0): void
    {
        if ($this->session === null) {
            return;
        }
        $reliability ??= Reliability::RELIABLE_ORDERED;
        $this->session->send($body, $reliability, $orderChannel);
    }

    /**
     * @return string[] application message bodies received since the last call
     */
    public function receive(): array
    {
        $out = $this->applicationQueue;
        $this->applicationQueue = [];
        return $out;
    }

    public function disconnect(): void
    {
        if ($this->session !== null && $this->session->state === SessionState::CONNECTED) {
            $this->session->send(ConnectedPackets::encodeDisconnectNotification(), Reliability::RELIABLE);
            foreach ($this->session->flush() as $payload) {
                $this->sendRaw($payload);
            }
        }
        $this->session = null;
    }

    private function pollSocket(): void
    {
        while (true) {
            $buf = '';
            $fromIp = '';
            $fromPort = 0;
            // socket_read() expects a connected stream-style socket; our UDP
            // socket only ever sends via socket_sendto(), so we must receive
            // via socket_recvfrom() too, or reads silently fail.
            $bytesRead = @socket_recvfrom($this->socket, $buf, 65535, 0, $fromIp, $fromPort);
            if ($bytesRead === false || $bytesRead === 0 || $buf === '') {
                break;
            }
            // Ignore stray datagrams from anyone other than the server we're
            // talking to (defends against off-path spoofed replies).
            if ($fromIp !== $this->remoteIp || $fromPort !== $this->remotePort) {
                continue;
            }
            $this->handleDatagram($buf);
        }
    }

    private function handleDatagram(string $buffer): void
    {
        $id = PacketDispatcher::idOf($buffer);

        if ($this->session === null) {
            $this->handleOfflineDatagram($id, $buffer);
            return;
        }

        if (PacketDispatcher::isAck($buffer)) {
            $this->session->handleAck(AcknowledgePacket::decode($buffer));
            return;
        }
        if (PacketDispatcher::isNack($buffer)) {
            foreach ($this->session->handleNack(AcknowledgePacket::decode($buffer)) as $payload) {
                $this->sendRaw($payload);
            }
            return;
        }
        if (PacketDispatcher::isFrameSet($buffer)) {
            $this->session->handleFrameSetPacket(FrameSetPacket::decode($buffer));
            $this->processSessionMessages();
            return;
        }
        // Unknown / offline-range packet arriving mid-session: ignore.
    }

    private function handleOfflineDatagram(int $id, string $buffer): void
    {
        switch ($id) {
            case MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_1:
                $reply = OfflinePackets::decodeOpenConnectionReply1($buffer);
                $mtu = $reply['mtu'];
                // hasSecurityChallenge only matters when a cookie was actually
                // sent (useSecurity=true); we don't implement the challenge
                // itself, just echo the cookie back per the wiki's minimum flow.
                $req2 = OfflinePackets::encodeOpenConnectionRequest2(
                    new InternetAddress($this->remoteIp, $this->remotePort, 4),
                    $mtu,
                    $this->clientGuid,
                    $reply['cookie'],
                    $reply['useSecurity'] ? true : null
                );
                $this->sendRaw($req2);
                break;

            case MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_2:
                $reply = OfflinePackets::decodeOpenConnectionReply2($buffer);
                $this->session = new Session(
                    new InternetAddress($this->remoteIp, $this->remotePort, 4),
                    $reply['serverGuid'],
                    $reply['mtu'],
                    $this->clientGuid
                );
                $this->session->state = SessionState::CONNECTING_HANDSHAKE;

                $now = self::nowMillis();
                $this->session->send(
                    ConnectedPackets::encodeConnectionRequest($this->clientGuid, $now, false),
                    Reliability::RELIABLE
                );
                foreach ($this->session->flush() as $payload) {
                    $this->sendRaw($payload);
                }
                break;

            case MessageIdentifiers::ID_INCOMPATIBLE_PROTOCOL_VERSION:
                $info = OfflinePackets::decodeIncompatibleProtocolVersion($buffer);
                throw new RuntimeException(sprintf(
                    'RakNet handshake rejected: server expects protocol version %d (we sent %d)',
                    $info['protocolVersion'],
                    $this->protocolVersion
                ));

            default:
                // Ignore anything else (e.g. stray unconnected pong) while connecting.
                break;
        }
    }

    private function processSessionMessages(): void
    {
        if ($this->session === null) {
            return;
        }

        foreach ($this->session->drainIncomingMessages() as $message) {
            $id = PacketDispatcher::idOf($message);

            if ($id === MessageIdentifiers::ID_CONNECTION_REQUEST_ACCEPTED
                && $this->session->state === SessionState::CONNECTING_HANDSHAKE) {
                $accepted = ConnectedPackets::decodeConnectionRequestAccepted($message);
                $nic = ConnectedPackets::encodeNewIncomingConnection(
                    new InternetAddress($this->remoteIp, $this->remotePort, 4),
                    self::nowMillis(),
                    $accepted['time']
                );
                $this->session->send($nic, Reliability::RELIABLE);
                foreach ($this->session->flush() as $payload) {
                    $this->sendRaw($payload);
                }
                $this->session->state = SessionState::CONNECTED;
                continue;
            }

            if ($id === MessageIdentifiers::ID_DISCONNECT_NOTIFICATION) {
                $this->session->state = SessionState::DISCONNECTED;
                continue;
            }

            if ($id === MessageIdentifiers::ID_CONNECTED_PING) {
                $ping = ConnectedPackets::decodeConnectedPing($message);
                $this->session->send(
                    ConnectedPackets::encodeConnectedPong($ping['time'], self::nowMillis()),
                    Reliability::UNRELIABLE
                );
                continue;
            }

            // Everything else (including Game Packet 0xfe) is handed back
            // to the application via receive(); re-queue it there.
            $this->pushBackToApplicationQueue($message);
        }
    }

    private function pushBackToApplicationQueue(string $message): void
    {
        $this->applicationQueue[] = $message;
    }

    private function sendRaw(string $payload): void
    {
        @socket_sendto($this->socket, $payload, strlen($payload), 0, $this->remoteIp, $this->remotePort);
    }

    private static function nowMillis(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    public function __destruct()
    {
        if (isset($this->socket)) {
            @socket_close($this->socket);
        }
    }
}
