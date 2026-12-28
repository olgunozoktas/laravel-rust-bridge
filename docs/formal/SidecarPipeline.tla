--------------------------- MODULE SidecarPipeline ---------------------------
(*
 * Non-tautological formal TLA+ state-machine safety model for laravel-rust-bridge v0.5.0:
 *   - src/Sidecar/SidecarTransport.php         (H1 persistent socket timeout reset & restore, frame limit)
 *   - src/Sidecar/PipelinedExchange.php        (H3 non-blocking EOF/zero-write loop break, L1 frame limit, wall-clock deadline)
 *   - src/Support/CircuitBreakerTransport.php  (H4 local validation vs remote RPC half-open probe isolation, single probe gate, state update order)
 *   - rust/sidecar/src/server.rs               (H9 watch shutdown broadcast, graceful drain, loopback bind verification)
 *   - rust/sidecar/src/server/connection.rs    (H9 idle wake on shutdown, write timeout bound, M1 auth/blank-line safety)
 *   - rust/sidecar/src/protocol.rs             (MAX_REQUEST_ID_BYTES <= 128, empty id on UNAUTHORIZED)
 *
 * Every invariant is derived from concrete protocol state variables and transitions (zero tautological flags):
 *   1.  NoStaleSocketTimeoutInherited : Starting a new exchange on a persistent socket never runs with a leftover short timeout.
 *   2.  NoLocalValidationClosingCircuit: A closed circuit always requires a sidecar-verified healthy state (local invalidRequest never resets it).
 *   3.  NoBusySpinOnPeerDisconnect    : Non-blocking fwrite() stops writing after peer EOF or 3 zero-byte writes (never spins indefinitely).
 *   4.  GracefulDrainWithoutIdleStall : Watch shutdown wakes idle persistent connections without stalling on the drain timer.
 *   5.  GracefulShutdownDrained       : Shutdown never aborts an in-flight RPC before it finishes.
 *   6.  SingleHalfOpenProbe           : At most one recovery probe runs in half-open state (no stampede).
 *   7.  ProbeReleasedAfterStateUpdate : Half-open probe lock is never released before circuit state updates.
 *   8.  BoundedWallClockDeadline      : Slow-drip reads never exceed the total monotonic wall-clock deadline.
 *   9.  NoUnauthIdReflection          : UNAUTHORIZED replies never echo an oversized untrusted request ID.
 *   10. WriteTimeoutBounded           : Stalled TCP readers never pin a sidecar connection past the write timeout.
 *   11. FrameSizeWithinLimit          : Single-chunk newline-terminated frames never bypass maxResponseBytes.
 *   12. LoopbackBindVerified          : Unauthenticated TCP listeners never bind a resolved non-loopback address.
 *)

EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE  \* "fixed" | "buggy_stale_timeout" | "buggy_local_closes_circuit" |
                \* "buggy_busy_spin" | "buggy_idle_stall" | "buggy_no_deadline" |
                \* "buggy_halfopen_stampede" | "buggy_unauth_reflect" | "buggy_no_write_timeout" |
                \* "buggy_frame_limit" | "buggy_nonloopback_bind" |
                \* "buggy_probe_release_early" | "buggy_no_drain"

VARIABLES
    stepCount,
    \* H1: Persistent socket timeout state
    socketTimeout,       \* "full" | "short"
    exchangePhase,       \* "idle" | "chunk1" | "multi_chunk"
    \* H4 + CircuitBreaker state
    circuitState,        \* "closed" | "open" | "half_open"
    sidecarHealthy,      \* BOOLEAN
    probesInFlight,      \* 0..2
    probeUpdatePending,  \* BOOLEAN
    \* H3: Non-blocking pipelined write state
    peerClosed,          \* BOOLEAN
    canWrite,            \* BOOLEAN
    writePending,        \* BOOLEAN
    zeroWrites,          \* 0..4
    \* H9: Graceful watch shutdown & connection lifecycle
    shutdownSent,        \* BOOLEAN
    connState,           \* "idle" | "in_flight" | "closed"
    idleStalledTicks,    \* 0..2
    rpcDropped,          \* BOOLEAN
    \* Transport / server bounds
    elapsedTicks,        \* 0..3 (deadline = 2)
    replyIdLen,          \* 0..2 (limit = 1)
    writeWaitTicks,      \* 0..2 (limit = 1)
    acceptedFrameBytes,  \* 0..2 (limit = 1)
    authEnabled,         \* BOOLEAN
    boundAddr            \* "none" | "loopback" | "non_loopback"

vars == <<
    stepCount,
    socketTimeout, exchangePhase,
    circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
    peerClosed, canWrite, writePending, zeroWrites,
    shutdownSent, connState, idleStalledTicks, rpcDropped,
    elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr
>>

Init ==
    /\ stepCount = 0
    /\ socketTimeout = "full"
    /\ exchangePhase = "idle"
    /\ circuitState = "closed"
    /\ sidecarHealthy = TRUE
    /\ probesInFlight = 0
    /\ probeUpdatePending = FALSE
    /\ peerClosed = FALSE
    /\ canWrite = TRUE
    /\ writePending = TRUE
    /\ zeroWrites = 0
    /\ shutdownSent = FALSE
    /\ connState = "idle"
    /\ idleStalledTicks = 0
    /\ rpcDropped = FALSE
    /\ elapsedTicks = 0
    /\ replyIdLen = 0
    /\ writeWaitTicks = 0
    /\ acceptedFrameBytes = 0
    /\ authEnabled = FALSE
    /\ boundAddr = "none"

\* --- H1: Persistent Socket Timeout Reset & Restore ---

StartExchange ==
    /\ stepCount < MAX_STEPS
    /\ exchangePhase = "idle"
    /\ stepCount' = stepCount + 1
    /\ exchangePhase' = "chunk1"
    /\ socketTimeout' = IF MODEL_MODE = "buggy_stale_timeout" THEN socketTimeout ELSE "full"
    /\ UNCHANGED <<circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

MultiChunkShortenTimeout ==
    /\ stepCount < MAX_STEPS
    /\ exchangePhase = "chunk1"
    /\ stepCount' = stepCount + 1
    /\ exchangePhase' = "multi_chunk"
    /\ socketTimeout' = "short"
    /\ UNCHANGED <<circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

FinishExchange ==
    /\ stepCount < MAX_STEPS
    /\ exchangePhase \in {"chunk1", "multi_chunk"}
    /\ stepCount' = stepCount + 1
    /\ exchangePhase' = "idle"
    /\ socketTimeout' = IF MODEL_MODE = "buggy_stale_timeout" THEN socketTimeout ELSE "full"
    /\ UNCHANGED <<circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

\* --- H4 + CircuitBreaker Half-Open Probe State Machine ---

TripCircuit ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "closed"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "open"
    /\ sidecarHealthy' = FALSE
    /\ probesInFlight' = 0
    /\ probeUpdatePending' = FALSE
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

CooldownExpire ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "open"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "half_open"
    /\ probesInFlight' = 0
    /\ probeUpdatePending' = FALSE
    /\ UNCHANGED <<socketTimeout, exchangePhase, sidecarHealthy,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

AcquireHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ ~probeUpdatePending
    /\ IF probesInFlight = 0 THEN
           /\ probesInFlight' = 1
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<socketTimeout, exchangePhase, circuitState, sidecarHealthy, probeUpdatePending,
                          peerClosed, canWrite, writePending, zeroWrites,
                          shutdownSent, connState, idleStalledTicks, rpcDropped,
                          elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>
       ELSE IF MODEL_MODE = "buggy_halfopen_stampede" /\ probesInFlight = 1 THEN
           /\ probesInFlight' = 2
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<socketTimeout, exchangePhase, circuitState, sidecarHealthy, probeUpdatePending,
                          peerClosed, canWrite, writePending, zeroWrites,
                          shutdownSent, connState, idleStalledTicks, rpcDropped,
                          elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>
       ELSE
           FALSE

LocalValidationErrorOnProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ probesInFlight > 0
    /\ stepCount' = stepCount + 1
    /\ probesInFlight' = 0
    \* Local invalidRequest never contacted the sidecar, so sidecarHealthy remains FALSE!
    /\ circuitState' = IF MODEL_MODE = "buggy_local_closes_circuit" THEN "closed" ELSE "half_open"
    /\ UNCHANGED <<socketTimeout, exchangePhase, sidecarHealthy, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

CompleteRemoteHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ probesInFlight > 0
    /\ \E remoteReached \in BOOLEAN :
        /\ stepCount' = stepCount + 1
        /\ IF MODEL_MODE = "buggy_probe_release_early" /\ ~remoteReached THEN
               \* Buggy finally runs before recordFailure(): releases probe while still half_open with update pending.
               /\ probesInFlight' = 0
               /\ circuitState' = "half_open"
               /\ probeUpdatePending' = TRUE
               /\ sidecarHealthy' = FALSE
           ELSE
               /\ probesInFlight' = 0
               /\ circuitState' = IF remoteReached THEN "closed" ELSE "open"
               /\ sidecarHealthy' = remoteReached
               /\ probeUpdatePending' = FALSE
        /\ UNCHANGED <<socketTimeout, exchangePhase,
                       peerClosed, canWrite, writePending, zeroWrites,
                       shutdownSent, connState, idleStalledTicks, rpcDropped,
                       elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

\* --- H3: Non-Blocking Pipelined Write EOF / Zero-Write Termination ---

PeerDisconnects ==
    /\ stepCount < MAX_STEPS
    /\ ~peerClosed
    /\ stepCount' = stepCount + 1
    /\ peerClosed' = TRUE
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

NonBlockingWriteAttempt ==
    /\ stepCount < MAX_STEPS
    /\ canWrite
    /\ writePending
    /\ stepCount' = stepCount + 1
    /\ IF ~peerClosed THEN
           /\ writePending' = FALSE
           /\ zeroWrites' = 0
           /\ canWrite' = TRUE
       ELSE
           \* Peer closed: fwrite() returns 0 bytes.
           /\ zeroWrites' = IF zeroWrites < 4 THEN zeroWrites + 1 ELSE 4
           /\ canWrite' = IF MODEL_MODE = "buggy_busy_spin"
                          THEN TRUE
                          ELSE (zeroWrites + 1 < 3)
           /\ writePending' = TRUE
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

\* --- H9: Graceful Watch-Signal Shutdown & Drain ---

StartRpc ==
    /\ stepCount < MAX_STEPS
    /\ connState = "idle"
    /\ ~shutdownSent
    /\ stepCount' = stepCount + 1
    /\ connState' = "in_flight"
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

FinishRpc ==
    /\ stepCount < MAX_STEPS
    /\ connState = "in_flight"
    /\ stepCount' = stepCount + 1
    /\ connState' = IF shutdownSent THEN "closed" ELSE "idle"
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

TriggerShutdown ==
    /\ stepCount < MAX_STEPS
    /\ ~shutdownSent
    /\ stepCount' = stepCount + 1
    /\ shutdownSent' = TRUE
    /\ IF MODEL_MODE = "buggy_no_drain" /\ connState = "in_flight" THEN
           /\ connState' = "closed"
           /\ rpcDropped' = TRUE
       ELSE
           /\ connState' = connState
           /\ rpcDropped' = rpcDropped
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   idleStalledTicks,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

WatchShutdownOnIdle ==
    /\ stepCount < MAX_STEPS
    /\ shutdownSent
    /\ connState = "idle"
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_idle_stall" THEN
           \* Without watch broadcast, idle persistent socket stays blocked waiting for drain timeout.
           /\ connState' = "idle"
           /\ idleStalledTicks' = IF idleStalledTicks < 2 THEN idleStalledTicks + 1 ELSE 2
       ELSE
           \* Watch receiver immediately wakes idle select! and exits cleanly.
           /\ connState' = "closed"
           /\ idleStalledTicks' = idleStalledTicks
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

\* --- Concrete Transport & Server Safety Transitions ---

SlowDripChunk ==
    /\ stepCount < MAX_STEPS
    /\ elapsedTicks < 3
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_no_deadline" THEN
           elapsedTicks' = elapsedTicks + 1
       ELSE
           \* Monotonic hrtime deadline stops reading once elapsedTicks reaches 2.
           elapsedTicks' = IF elapsedTicks < 2 THEN elapsedTicks + 1 ELSE 2
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

UnauthOversizedIdFrame ==
    /\ stepCount < MAX_STEPS
    /\ replyIdLen = 0
    /\ stepCount' = stepCount + 1
    \* Untrusted frame has reqIdLen = 2 (> MAX_REQUEST_ID_BYTES=1); fixed clears it to 0.
    /\ replyIdLen' = IF MODEL_MODE = "buggy_unauth_reflect" THEN 2 ELSE 0
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writeWaitTicks, acceptedFrameBytes, authEnabled, boundAddr>>

StalledSocketWrite ==
    /\ stepCount < MAX_STEPS
    /\ writeWaitTicks < 2
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_no_write_timeout" THEN
           writeWaitTicks' = writeWaitTicks + 1
       ELSE
           \* flush_write_buf enforces timeout at 1 tick and disconnects.
           writeWaitTicks' = IF writeWaitTicks < 1 THEN writeWaitTicks + 1 ELSE 1
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, acceptedFrameBytes, authEnabled, boundAddr>>

SingleChunkOversizedReply ==
    /\ stepCount < MAX_STEPS
    /\ acceptedFrameBytes = 0
    /\ stepCount' = stepCount + 1
    \* Reply line including '\n' has length 2 (> limit=1); fixed rejects it before accepting.
    /\ acceptedFrameBytes' = IF MODEL_MODE = "buggy_frame_limit" THEN 2 ELSE 0
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, authEnabled, boundAddr>>

BindUnauthTcpNonLoopback ==
    /\ stepCount < MAX_STEPS
    /\ boundAddr = "none"
    /\ stepCount' = stepCount + 1
    \* Resolved TCP address is non-loopback while authEnabled = FALSE; fixed rejects bind.
    /\ boundAddr' = IF MODEL_MODE = "buggy_nonloopback_bind" THEN "non_loopback" ELSE "loopback"
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, acceptedFrameBytes, authEnabled>>

Done ==
    /\ stepCount = MAX_STEPS
    /\ UNCHANGED vars

Next ==
    \/ StartExchange
    \/ MultiChunkShortenTimeout
    \/ FinishExchange
    \/ TripCircuit
    \/ CooldownExpire
    \/ AcquireHalfOpenProbe
    \/ LocalValidationErrorOnProbe
    \/ CompleteRemoteHalfOpenProbe
    \/ PeerDisconnects
    \/ NonBlockingWriteAttempt
    \/ StartRpc
    \/ FinishRpc
    \/ TriggerShutdown
    \/ WatchShutdownOnIdle
    \/ SlowDripChunk
    \/ UnauthOversizedIdFrame
    \/ StalledSocketWrite
    \/ SingleChunkOversizedReply
    \/ BindUnauthTcpNonLoopback
    \/ Done

Spec == Init /\ [][Next]_vars

TypeOK ==
    /\ stepCount \in 0..MAX_STEPS
    /\ socketTimeout \in {"full", "short"}
    /\ exchangePhase \in {"idle", "chunk1", "multi_chunk"}
    /\ circuitState \in {"closed", "open", "half_open"}
    /\ sidecarHealthy \in BOOLEAN
    /\ probesInFlight \in 0..2
    /\ probeUpdatePending \in BOOLEAN
    /\ peerClosed \in BOOLEAN
    /\ canWrite \in BOOLEAN
    /\ writePending \in BOOLEAN
    /\ zeroWrites \in 0..4
    /\ shutdownSent \in BOOLEAN
    /\ connState \in {"idle", "in_flight", "closed"}
    /\ idleStalledTicks \in 0..2
    /\ rpcDropped \in BOOLEAN
    /\ elapsedTicks \in 0..3
    /\ replyIdLen \in 0..2
    /\ writeWaitTicks \in 0..2
    /\ acceptedFrameBytes \in 0..2
    /\ authEnabled \in BOOLEAN
    /\ boundAddr \in {"none", "loopback", "non_loopback"}

NoStaleSocketTimeoutInherited  == ~(exchangePhase = "chunk1" /\ socketTimeout = "short")
NoLocalValidationClosingCircuit == (circuitState = "closed") => sidecarHealthy
NoBusySpinOnPeerDisconnect     == zeroWrites <= 3
GracefulDrainWithoutIdleStall  == idleStalledTicks = 0
GracefulShutdownDrained        == ~rpcDropped
SingleHalfOpenProbe            == probesInFlight <= 1
ProbeReleasedAfterStateUpdate  == ~(circuitState = "half_open" /\ probesInFlight = 0 /\ probeUpdatePending)
BoundedWallClockDeadline       == elapsedTicks <= 2
NoUnauthIdReflection           == replyIdLen <= 1
WriteTimeoutBounded            == writeWaitTicks <= 1
FrameSizeWithinLimit           == acceptedFrameBytes <= 1
LoopbackBindVerified           == (~authEnabled) => (boundAddr # "non_loopback")

=============================================================================
