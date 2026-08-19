<?php

declare(strict_types=1);

/**
 * Example: client that connects to a real RakNet server (e.g. a Minecraft
 * Bedrock/PE server) and performs the full handshake.
 *
 * Usage:
 *   php examples/client_connect.php <ip> <port> [protocolVersion]
 *
 * Example against a local Bedrock server:
 *   php examples/client_connect.php 127.0.0.1 19132
 *
 * This example does NOT speak the Bedrock gameplay protocol (that's a
 * layer on top of RakNet, outside this scope) - it only demonstrates that
 * the RakNet handshake itself reaches CONNECTED against a real peer.
 */

require __DIR__ . '/../vendor/autoload.php';

use RakNet\FrameSet\Reliability;
use RakNet\Protocol\ConnectedPackets;
use RakNet\Protocol\OfflinePackets;
use RakNet\Protocol\PacketDispatcher;
use RakNet\Session\SessionState;
use RakNet\Socket\RakNetClient;

$ip = $argv[1] ?? null;
$port = isset($argv[2]) ? (int) $argv[2] : 19132;
$protocolVersion = isset($argv[3]) ? (int) $argv[3] : 11;

if ($ip === null) {
    fwrite(STDERR, "Usage: php client_connect.php <ip> [port=19132] [protocolVersion=11]\n");
    exit(1);
}

echo "Connecting to {$ip}:{$port} (protocol version {$protocolVersion})...\n";

// --- Step 1: Unconnected Ping, just to confirm the server responds before
// spending time on the full handshake. This uses raw sockets because
// RakNetClient doesn't expose unconnected ping directly (it happens before
// the session exists).
$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
socket_set_nonblock($sock);
$clientGuid = random_int(0, PHP_INT_MAX);
$pingPayload = OfflinePackets::encodeUnconnectedPing((int) round(microtime(true) * 1000), $clientGuid);
socket_sendto($sock, $pingPayload, strlen($pingPayload), 0, $ip, $port);

$pongDeadline = microtime(true) + 3.0;
$gotPong = false;
while (microtime(true) < $pongDeadline) {
    $buf = '';
    $fromIp = '';
    $fromPort = 0;
    $bytes = @socket_recvfrom($sock, $buf, 2048, 0, $fromIp, $fromPort);
    if ($bytes !== false && $bytes > 0) {
        $pong = OfflinePackets::decodeUnconnectedPong($buf);
        echo "Unconnected Pong received:\n";
        echo "  serverGuid: {$pong['serverGuid']}\n";
        echo "  MOTD: {$pong['serverIdString']}\n";
        $gotPong = true;
        break;
    }
    usleep(10_000);
}
socket_close($sock);

if (!$gotPong) {
    echo "No response to Unconnected Ping within 3s (the server may not respond to pings, continuing with the handshake anyway).\n";
}

// --- Step 2: full handshake via RakNetClient ---
echo "\nStarting connection handshake...\n";

$client = new RakNetClient($ip, $port, $protocolVersion);
$client->connect();

$deadline = microtime(true) + 10.0;
$lastState = null;

while (microtime(true) < $deadline) {
    try {
        $client->tick();
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "Error: {$e->getMessage()}\n");
        exit(1);
    }

    $state = $client->getState();
    if ($state !== $lastState) {
        echo "  state: " . $state->name . "\n";
        $lastState = $state;
    }

    if ($state === SessionState::CONNECTED) {
        break;
    }

    usleep(10_000);
}

if ($client->getState() !== SessionState::CONNECTED) {
    fwrite(STDERR, "Failed to connect within 10s.\n");
    exit(1);
}

echo "\nConnected! local guid: {$client->getGuid()}\n";
echo "Sending Connected Ping every 2s for 10s (Ctrl+C to exit early)...\n\n";

$lastPing = 0.0;
$endAt = microtime(true) + 10.0;

while (microtime(true) < $endAt) {
    $client->tick();

    if (microtime(true) - $lastPing > 2.0) {
        $client->send(
            ConnectedPackets::encodeConnectedPing((int) round(microtime(true) * 1000)),
            Reliability::UNRELIABLE
        );
        $lastPing = microtime(true);
        echo "  -> Connected Ping sent\n";
    }

    foreach ($client->receive() as $message) {
        $id = PacketDispatcher::idOf($message);
        echo "  <- message received, " . strlen($message) . " bytes, id=0x" . dechex($id) . "\n";
    }

    usleep(10_000);
}

echo "\nDisconnecting...\n";
$client->disconnect();
echo "Done.\n";
