<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use RakNet\FrameSet\Reliability;
use RakNet\Session\SessionState;
use RakNet\Socket\RakNetClient;
use RakNet\Socket\RakNetServer;
use RakNet\Socket\ServerEventType;

// Pick a high, unlikely-to-collide loopback port for the test.
$port = 39132;

function log_line(string $msg): void
{
    fwrite(STDOUT, $msg . "\n");
}

$failures = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failures;
    if ($cond) {
        log_line("  [OK] {$msg}");
    } else {
        log_line("  [FAIL] {$msg}");
        $GLOBALS['failures']++;
    }
}

log_line("=== RakNet PHP loopback test ===");
log_line("Starting server on 127.0.0.1:{$port}");

$server = new RakNetServer('127.0.0.1', $port, 11, function () use ($port) {
    return "MCPE;Test Server;11;1.0.0;0;20;12345;Loopback Test;Survival;1;{$port};{$port};";
});
$server->start();

$client = new RakNetClient('127.0.0.1', $port, 11);
$client->connect();

$deadline = microtime(true) + 10.0;
$connectedSessionKey = null;
$serverConnectSeen = false;
$clientConnected = false;

log_line("Driving handshake...");

while (microtime(true) < $deadline) {
    $server->tick();
    $client->tick();

    foreach ($server->pollEvents() as $event) {
        if ($event->type === ServerEventType::CONNECT) {
            log_line("  server: client connected, key={$event->sessionKey}, guid={$event->guid}");
            $connectedSessionKey = $event->sessionKey;
            $serverConnectSeen = true;
        } elseif ($event->type === ServerEventType::MESSAGE) {
            log_line("  server: got message (" . strlen($event->message) . " bytes), first byte=0x" . dechex(ord($event->message[0])));
            if (ord($event->message[0]) === 0xfe) {
                // echo back a small reply on the game-packet channel
                $server->send($event->sessionKey, "\xfe" . "pong:" . substr($event->message, 1, 20), Reliability::RELIABLE_ORDERED);
            }
        } elseif ($event->type === ServerEventType::DISCONNECT) {
            log_line("  server: client disconnected, key={$event->sessionKey}");
        }
    }

    if ($client->getState() === SessionState::CONNECTED && !$clientConnected) {
        log_line("  client: reached CONNECTED state");
        $clientConnected = true;
    }

    if ($serverConnectSeen && $clientConnected) {
        break;
    }

    usleep(5_000);
}

assert_true($serverConnectSeen, "server observed a CONNECT event");
assert_true($clientConnected, "client reached SessionState::CONNECTED");

if (!$serverConnectSeen || !$clientConnected) {
    log_line("Handshake did not complete, aborting remaining tests.");
    exit(1);
}

// --- Test 1: small reliable-ordered message client -> server, with a reply ---
log_line("");
log_line("Test 1: small message roundtrip");

$smallPayload = "\xfe" . "hello from client";
$client->send($smallPayload, Reliability::RELIABLE_ORDERED);

$deadline = microtime(true) + 5.0;
$gotReply = false;
$replyBody = '';

while (microtime(true) < $deadline && !$gotReply) {
    $server->tick();
    $client->tick();

    foreach ($server->pollEvents() as $event) {
        if ($event->type === ServerEventType::MESSAGE && ord($event->message[0]) === 0xfe) {
            $server->send($event->sessionKey, "\xfe" . "pong:" . substr($event->message, 1, 20), Reliability::RELIABLE_ORDERED);
        }
    }

    foreach ($client->receive() as $msg) {
        if (str_starts_with($msg, "\xfe" . "pong:")) {
            $gotReply = true;
            $replyBody = $msg;
        }
    }

    usleep(5_000);
}

assert_true($gotReply, "client received echoed reply for small message");
if ($gotReply) {
    log_line("  reply body: " . substr($replyBody, 1));
}

// --- Test 2: large message forcing fragmentation ---
log_line("");
log_line("Test 2: large fragmented message roundtrip");

$bigBody = "\xfe" . str_repeat("A", 5000) . "END";
$client->send($bigBody, Reliability::RELIABLE_ORDERED);

$deadline = microtime(true) + 6.0;
$gotBigOnServer = false;

while (microtime(true) < $deadline && !$gotBigOnServer) {
    $server->tick();
    $client->tick();

    foreach ($server->pollEvents() as $event) {
        if ($event->type === ServerEventType::MESSAGE && strlen($event->message) > 4000) {
            $gotBigOnServer = true;
            assert_true(strlen($event->message) === strlen($bigBody), "reassembled length matches (" . strlen($event->message) . " == " . strlen($bigBody) . ")");
            assert_true($event->message === $bigBody, "reassembled bytes match exactly");
        }
    }

    usleep(5_000);
}

assert_true($gotBigOnServer, "server received the large fragmented message");

// --- Test 3: ordering - fire multiple small messages fast and check order ---
log_line("");
log_line("Test 3: ordering under rapid send");

for ($i = 0; $i < 10; $i++) {
    $client->send("\xfe" . "ord:{$i}", Reliability::RELIABLE_ORDERED, 1);
}

$deadline = microtime(true) + 5.0;
$received = [];

while (microtime(true) < $deadline && count($received) < 10) {
    $server->tick();
    $client->tick();

    foreach ($server->pollEvents() as $event) {
        if ($event->type === ServerEventType::MESSAGE && str_starts_with($event->message, "\xfe" . "ord:")) {
            $received[] = (int) substr($event->message, 5);
        }
    }

    usleep(5_000);
}

assert_true(count($received) === 10, "received all 10 ordered messages (" . count($received) . "/10)");
assert_true($received === range(0, 9), "messages arrived in correct order: [" . implode(',', $received) . "]");

log_line("");
if ($failures === 0) {
    log_line("=== ALL TESTS PASSED ===");
    exit(0);
} else {
    log_line("=== {$failures} TEST(S) FAILED ===");
    exit(1);
}
