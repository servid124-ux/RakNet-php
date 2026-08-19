<?php

declare(strict_types=1);

/**
 * Example: standalone RakNet server that listens on a real port, accepts
 * connections, and echoes back any application message it receives
 * (prefixed with "echo:").
 *
 * Usage:
 *   php examples/server_echo.php [port=19132] [protocolVersion=11]
 *
 * Try it in two terminals:
 *   Terminal A: php examples/server_echo.php 19132
 *   Terminal B: php examples/client_connect.php 127.0.0.1 19132
 *
 * Or against any other RakNet client (including a real Bedrock client
 * pointed at this port, though it won't get past the RakNet handshake
 * since this example doesn't implement the gameplay protocol).
 */

require __DIR__ . '/../vendor/autoload.php';

use RakNet\FrameSet\Reliability;
use RakNet\Socket\RakNetServer;
use RakNet\Socket\ServerEventType;

$port = isset($argv[1]) ? (int) $argv[1] : 19132;
$protocolVersion = isset($argv[2]) ? (int) $argv[2] : 11;

$server = new RakNetServer('0.0.0.0', $port, $protocolVersion, function () use ($port, $protocolVersion) {
    // The MOTD is regenerated on every Unconnected Ping.
    // Exact format: see the "Unconnected Pong" table on minecraft.wiki/w/RakNet
    return "MCPE;RakNet-php echo server;{$protocolVersion};1.0.0;0;20;0;RakNet-php;Survival;1;{$port};{$port};";
});

$server->start();

echo "RakNet server listening on 0.0.0.0:{$port} (protocol version {$protocolVersion})\n";
echo "Server GUID: {$server->getGuid()}\n";
echo "Ctrl+C to stop.\n\n";

$running = true;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, function () use (&$running) {
        $running = false;
    });
}

$connectedClients = [];

while ($running) {
    $server->tick();

    foreach ($server->pollEvents() as $event) {
        switch ($event->type) {
            case ServerEventType::CONNECT:
                $connectedClients[$event->sessionKey] = true;
                echo "[+] Client connected: {$event->sessionKey} (guid={$event->guid}) - total: " . count($connectedClients) . "\n";
                break;

            case ServerEventType::MESSAGE:
                $preview = bin2hex(substr($event->message, 0, 16));
                echo "[msg] from {$event->sessionKey}: " . strlen($event->message) . " bytes (first 16 bytes hex: {$preview})\n";

                // Echo: send the same message back with a prefix.
                $server->send($event->sessionKey, "echo:" . $event->message, Reliability::RELIABLE_ORDERED);
                break;

            case ServerEventType::DISCONNECT:
                unset($connectedClients[$event->sessionKey]);
                echo "[-] Client disconnected: {$event->sessionKey} - total: " . count($connectedClients) . "\n";
                break;
        }
    }

    usleep(10_000);
}

echo "\nStopping server...\n";
foreach (array_keys($connectedClients) as $sessionKey) {
    $server->disconnectSession($sessionKey);
}
echo "Done.\n";
