<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Contracts;

use Olgun\RustBridge\Data\SidecarCall;
use Olgun\RustBridge\Data\SidecarReply;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

/**
 * A sidecar transport that can pipeline calls: it writes many request frames on one connection and reads the replies
 * after them, so a batch of N calls costs about one round trip in place of N.
 *
 * `SidecarTransport` and `CircuitBreakerTransport` implement it. It is a separate interface, so an existing
 * `SidecarTransportInterface` implementation stays valid.
 */
interface SidecarPipelineInterface extends SidecarTransportInterface
{
    /**
     * Sends every call on one connection and returns one reply for each call, in the same order.
     *
     * The sidecar runs the frames of one connection one after another, in order. A call that fails (an RPC error, a
     * timeout, a closed connection) gives a failed `SidecarReply`; the other replies stay. After a transport failure,
     * each later call gets a failed reply too: the sidecar may have run it, so do not repeat a non-idempotent call.
     *
     * Automatic reconnect-and-retry of the whole batch happens only when `$idempotent` is `true`, and only when a reused
     * connection closed before the first reply.
     *
     * @param  list<SidecarCall>  $calls
     * @return list<SidecarReply>
     *
     * @throws SidecarTransportException only before a frame is sent: a payload that cannot be encoded, an open circuit
     *                                   breaker, or no connection to the sidecar.
     * @throws \InvalidArgumentException when an item of `$calls` is not a `SidecarCall`.
     */
    public function callMany(array $calls, bool $idempotent = false): array;
}
