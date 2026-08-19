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
 * A RakNet server. Usage:
 *
 *   $server = new RakNetServer('0.0.0.0', 19132, serverIdStringCallback: fn() => "MCPE;My Server;390;1.14.60;0;10;{$guid};Bedrock level;Survival;1;19132;19133;");
 *   $server->start();
 *   while (true) {
 *       $server->tick();
 *       foreach ($server->pollEvents() as $event) { ... }
 *       usleep(10_000);
 *   }
 */
class RakNetServer
{
    private Socket $socket;
    private string $bindIp;
    private int $bindPort;
    private int $serverGuid;
    private int $protocolVersion;

    /** @var callable(): string produces the Server ID string for Unconnected Pong (MOTD line) */
    private $serverIdStringProvider;

    /** @var array<string, Session> keyed by "ip:port" */
    private array $sessions = [];

    /** @var ServerEvent[] */
    private array $eventQueue = [];

    private const SESSION_TIMEOUT_SECONDS = 15.0;

    public function __construct(
        string $bindIp,
        int $bindPort,
        int $protocolVersion = 11,
        ?callable $serverIdStringProvider = null
    ) {
        $this->bindIp = $bindIp;
        $this->bindPort = $bindPort;
        $this->protocolVersion = $protocolVersion;
        $this->serverGuid = self::randomGuid();
        $this->serverIdStringProvider = $serverIdStringProvider ?? fn () => "MCPE;RakNet PHP Server;{$protocolVersion};1.0.0;0;20;{$this->serverGuid};PHP Server;Survival;1;{$bindPort};{$bindPort};";
    }

    private static function randomGuid(): int
    {
        $high = random_int(0, 0x7fffffff);
        $low = random_int(0, 0xffffffff);
        return ($high << 32) | $low;
    }

    public function getGuid(): int
    {
        return $this->serverGuid;
    }

    public function start(): void
    {
        $sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($sock === false) {
            throw new RuntimeException('Failed to create UDP socket: ' . socket_strerror(socket_last_error()));
        }
        socket_set_option($sock, SOL_SOCKET, SO_REUSEADDR, 1);
        if (!@socket_bind($sock, $this->bindIp, $this->bindPort)) {
            throw new RuntimeException('Failed to bind UDP socket: ' . socket_strerror(socket_last_error($sock)));
        }
        socket_set_nonblock($sock);
        $this->socket = $sock;
    }

    /**
     * Drives all sessions' timers (resend, keepalive, timeout) and drains
     * the socket. Call frequently (e.g. every 10-50ms) from your loop.
     */
    public function tick(): void
    {
        $this->pollSocket();

        $now = microtime(true);
        foreach ($this->sessions as $key => $session) {
            if ($now - $session->lastPacketReceivedAt > self::SESSION_TIMEOUT_SECONDS) {
                $this->eventQueue[] = ServerEvent::disconnect($key, $session->remoteGuid);
                unset($this->sessions[$key]);
                continue;
            }

            // Process incoming application/session-control messages first so
            // that any reply they queue (e.g. Connection Request Accepted)
            // goes out in THIS tick's flush() rather than waiting a cycle.
            foreach ($session->drainIncomingMessages() as $message) {
                $this->handleSessionMessage($key, $session, $message);
            }

            foreach ($session->tickResend() as $payload) {
                $this->sendRawTo($session->remoteAddress, $payload);
            }
            foreach ($session->flush() as $payload) {
                $this->sendRawTo($session->remoteAddress, $payload);
            }
        }
    }

    /**
     * @return ServerEvent[]
     */
    public function pollEvents(): array
    {
        $out = $this->eventQueue;
        $this->eventQueue = [];
        return $out;
    }

    public function send(string $sessionKey, string $body, int $reliability = Reliability::RELIABLE_ORDERED, int $orderChannel = 0): void
    {
        $this->sessions[$sessionKey]?->send($body, $reliability, $orderChannel);
    }

    public function disconnectSession(string $sessionKey): void
    {
        $session = $this->sessions[$sessionKey] ?? null;
        if ($session === null) {
            return;
        }
        $session->send(ConnectedPackets::encodeDisconnectNotification(), Reliability::RELIABLE);
        foreach ($session->flush() as $payload) {
            $this->sendRawTo($session->remoteAddress, $payload);
        }
        unset($this->sessions[$sessionKey]);
    }

    private function pollSocket(): void
    {
        while (true) {
            $buf = '';
            $ip = '';
            $port = 0;
            $bytesRead = @socket_recvfrom($this->socket, $buf, 65535, 0, $ip, $port);
            if ($bytesRead === false || $bytesRead === 0 || $buf === '') {
                break;
            }
            $this->handleDatagram($ip, (int) $port, $buf);
        }
    }

    private function handleDatagram(string $ip, int $port, string $buffer): void
    {
        $key = "{$ip}:{$port}";
        $address = new InternetAddress($ip, $port, 4);
        $id = PacketDispatcher::idOf($buffer);

        if (isset($this->sessions[$key])) {
            $session = $this->sessions[$key];

            if (PacketDispatcher::isAck($buffer)) {
                $session->handleAck(AcknowledgePacket::decode($buffer));
                return;
            }
            if (PacketDispatcher::isNack($buffer)) {
                foreach ($session->handleNack(AcknowledgePacket::decode($buffer)) as $payload) {
                    $this->sendRawTo($address, $payload);
                }
                return;
            }
            if (PacketDispatcher::isFrameSet($buffer)) {
                $session->handleFrameSetPacket(FrameSetPacket::decode($buffer));
                return;
            }
            return;
        }

        // No session yet: this must be an offline handshake packet.
        switch ($id) {
            case MessageIdentifiers::ID_UNCONNECTED_PING:
            case MessageIdentifiers::ID_UNCONNECTED_PING_OPEN_CONNECTIONS:
                $ping = OfflinePackets::decodeUnconnectedPing($buffer);
                $idString = ($this->serverIdStringProvider)();
                $pong = OfflinePackets::encodeUnconnectedPong($ping['time'], $this->serverGuid, $idString);
                $this->sendRawTo($address, $pong);
                break;

            case MessageIdentifiers::ID_OPEN_CONNECTION_REQUEST_1:
                $req = OfflinePackets::decodeOpenConnectionRequest1($buffer);
                if ($req['protocolVersion'] !== $this->protocolVersion) {
                    $this->sendRawTo($address, OfflinePackets::encodeIncompatibleProtocolVersion($this->protocolVersion, $this->serverGuid));
                    break;
                }
                $reply = OfflinePackets::encodeOpenConnectionReply1($this->serverGuid, false, $req['mtu']);
                $this->sendRawTo($address, $reply);
                break;

            case MessageIdentifiers::ID_OPEN_CONNECTION_REQUEST_2:
                $req2 = OfflinePackets::decodeOpenConnectionRequest2($buffer, false);
                $reply2 = OfflinePackets::encodeOpenConnectionReply2($this->serverGuid, $address, $req2['mtu'], false);
                $this->sendRawTo($address, $reply2);

                $session = new Session($address, $req2['clientGuid'], $req2['mtu'], $this->serverGuid);
                $session->state = SessionState::CONNECTING_HANDSHAKE;
                $this->sessions[$key] = $session;
                break;

            default:
                // Unknown offline packet from an unrecognized peer; ignore.
                break;
        }
    }

    private function handleSessionMessage(string $key, Session $session, string $message): void
    {
        $id = PacketDispatcher::idOf($message);

        switch ($id) {
            case MessageIdentifiers::ID_CONNECTION_REQUEST:
                $req = ConnectedPackets::decodeConnectionRequest($message);
                $accepted = ConnectedPackets::encodeConnectionRequestAccepted(
                    $session->remoteAddress,
                    0,
                    $req['time'],
                    self::nowMillis()
                );
                $session->send($accepted, Reliability::RELIABLE);
                break;

            case MessageIdentifiers::ID_NEW_INCOMING_CONNECTION:
                $session->state = SessionState::CONNECTED;
                $this->eventQueue[] = ServerEvent::connect($key, $session->remoteGuid, $session->remoteAddress);
                break;

            case MessageIdentifiers::ID_DISCONNECT_NOTIFICATION:
                $this->eventQueue[] = ServerEvent::disconnect($key, $session->remoteGuid);
                unset($this->sessions[$key]);
                break;

            case MessageIdentifiers::ID_CONNECTED_PING:
                $ping = ConnectedPackets::decodeConnectedPing($message);
                $session->send(
                    ConnectedPackets::encodeConnectedPong($ping['time'], self::nowMillis()),
                    Reliability::UNRELIABLE
                );
                break;

            default:
                // Application-level payload (e.g. Game Packet 0xfe).
                $this->eventQueue[] = ServerEvent::message($key, $session->remoteGuid, $message);
                break;
        }
    }

    private function sendRawTo(InternetAddress $address, string $payload): void
    {
        @socket_sendto($this->socket, $payload, strlen($payload), 0, $address->address, $address->port);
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
