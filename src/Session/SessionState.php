<?php

declare(strict_types=1);

namespace RakNet\Session;

/**
 * Handshake lifecycle, following the sequence documented on the wiki:
 *
 *   C->S Open Connection Request 1
 *   S->C Open Connection Reply 1
 *   C->S Open Connection Request 2
 *   S->C Open Connection Reply 2      <- RakNet connection established
 *   ---- everything below is inside Frame Set Packets ----
 *   C->S Connection Request
 *   S->C Connection Request Accepted
 *   C->S New Incoming Connection      <- session fully connected
 */
enum SessionState
{
    case UNCONNECTED;
    case CONNECTING_1;   // sent/received Open Connection Request 1 / Reply 1
    case CONNECTING_2;   // sent/received Open Connection Request 2 / Reply 2
    case CONNECTING_HANDSHAKE; // in Connection Request / Accepted exchange
    case CONNECTED;
    case DISCONNECTING;
    case DISCONNECTED;
}
