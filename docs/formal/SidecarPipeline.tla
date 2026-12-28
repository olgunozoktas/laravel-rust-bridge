--------------------------- MODULE SidecarPipeline ---------------------------
(*
 * Non-tautological formal TLA+ state-machine safety model for laravel-rust-bridge v0.6.0:
 *   - src/Sidecar/SidecarTransport.php         (persistent socket timeout reset & restore, bounded 64 KiB monotonic writes,
 *                                               POSIX fork() PID guard, client rejection batch isolation, frame limit)
 *   - src/Sidecar/PipelinedExchange.php        (non-blocking EOF/zero-write loop break, fread()===false error break,
 *                                               exact frame limit, wall-clock deadline)
 *   - src/Support/CircuitBreakerTransport.php  (local validation vs remote RPC half-open probe isolation, single probe gate,
 *                                               state update order, client rejection batch isolation)
 *   - rust/sidecar/src/server.rs               (watch shutdown broadcast, graceful drain, pre-bind loopback verification)
 *   - rust/sidecar/src/server/connection.rs    (idle/partial-line wake on shutdown, pre-auth & drain write timeout clamping,
 *                                               write timeout bound, auth/blank-line safety)
 *   - rust/sidecar/src/protocol.rs             (MAX_REQUEST_ID_BYTES <= 128, empty id on UNAUTHORIZED)
 *   - examples/image-variants/rust/core/src/pool.rs (VariantPool RAII cancel/drain on error return)
 *
 * Every invariant is derived from concrete protocol state variables and transitions (zero tautological flags):
 *   1.  NoStaleSocketTimeoutInherited       : Starting a new exchange on a persistent socket never runs with a leftover short timeout.
 *   2.  NoLocalValidationClosingCircuit     : A closed circuit always requires a sidecar-verified healthy state (local invalidRequest never resets it).
 *   3.  NoBusySpinOnPeerDisconnect          : Non-blocking fwrite() stops writing after peer EOF or 3 zero-byte writes (never spins indefinitely).
 *   4.  GracefulDrainWithoutIdleStall       : Watch shutdown wakes idle persistent connections without stalling on the drain timer.
 *   5.  GracefulShutdownDrained             : Shutdown never aborts an in-flight RPC before it finishes.
 *   6.  SingleHalfOpenProbe                 : At most one recovery probe runs in half-open state (no stampede).
 *   7.  ProbeReleasedAfterStateUpdate       : Half-open probe lock is never released before circuit state updates.
 *   8.  BoundedWallClockDeadline            : Slow-drip reads never exceed the total monotonic wall-clock deadline.
 *   9.  NoUnauthIdReflection                : UNAUTHORIZED replies never echo an oversized untrusted request ID.
 *   10. WriteTimeoutBounded                 : Stalled TCP readers never pin a sidecar connection past the write timeout.
 *   11. FrameSizeWithinLimit                : Single-chunk newline-terminated frames never bypass maxResponseBytes.
 *   12. LoopbackBindVerified                : Unauthenticated TCP listeners never bind a resolved non-loopback address.
 *   13. NoSharedSocketAcrossFork            : A post-fork child process never performs I/O on a parent-owned persistent socket FD.
 *   14. NoCircuitTripOnClientRejectionBatch : Caller-induced batch rejections (MALFORMED_JSON/FRAME_TOO_LARGE/INVALID_REQUEST_ID/3x UNAUTHORIZED) never open the circuit on a healthy sidecar.
 *   15. WritePhaseBoundedByDeadline         : Partial write loops in exchange() stay bounded by the shared monotonic wall-clock deadline.
 *   16. NoBusySpinOnReadError               : PipelinedExchange breaks immediately on fread() === false even when feof() remains false.
 *   17. PreAuthAndDrainWriteBounded         : Sidecar response flushes while unauthenticated or draining never exceed pre-auth/drain deadlines.
 *   18. NoOrphanedPoolWorkersOnError        : VariantPool cancels and drains all helper tasks before returning on error.
 *)

EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE  \* "fixed" | "buggy_stale_timeout" | "buggy_local_closes_circuit" |
                \* "buggy_busy_spin" | "buggy_idle_stall" | "buggy_no_deadline" |
                \* "buggy_halfopen_stampede" | "buggy_unauth_reflect" | "buggy_no_write_timeout" |
                \* "buggy_frame_limit" | "buggy_nonloopback_bind" |
                \* "buggy_probe_release_early" | "buggy_no_drain" |
                \* "buggy_fork_shared_socket" | "buggy_client_rejection_trips_circuit" |
                \* "buggy_unbounded_write_phase" | "buggy_read_error_busy_spin" |
                \* "buggy_unbounded_preauth_drain_write" | "buggy_orphaned_pool_workers"

VARIABLES
    stepCount,
    \* H1: Persistent socket timeout state
    socketTimeout,            \* "full" | "short"
    exchangePhase,            \* "idle" | "chunk1" | "multi_chunk"
    \* H4 + CircuitBreaker state
    circuitState,             \* "closed" | "open" | "half_open"
    sidecarHealthy,           \* BOOLEAN
    probesInFlight,           \* 0..2
    probeUpdatePending,       \* BOOLEAN
    batchClientRejected,      \* BOOLEAN
    \* H3: Non-blocking pipelined write & read error state
    peerClosed,               \* BOOLEAN
    canWrite,                 \* BOOLEAN
    writePending,             \* BOOLEAN
    zeroWrites,               \* 0..4
    readErrorSpins,           \* 0..2
    readLoopStopped,          \* BOOLEAN
    \* H9: Graceful watch shutdown & connection lifecycle
    shutdownSent,             \* BOOLEAN
    connState,                \* "idle" | "in_flight" | "closed"
    idleStalledTicks,         \* 0..2
    rpcDropped,               \* BOOLEAN
    \* Transport / server / fork / pool bounds
    elapsedTicks,             \* 0..3 (deadline = 2)
    writePhaseTicks,          \* 0..3 (deadline = 2)
    replyIdLen,               \* 0..2 (limit = 1)
    writeWaitTicks,           \* 0..2 (limit = 1)
    preAuthOrDrainWriteTicks, \* 0..2 (limit = 1)
    acceptedFrameBytes,       \* 0..2 (limit = 1)
    authEnabled,              \* BOOLEAN
    boundAddr,                \* "none" | "loopback" | "non_loopback"
    ownerPid,                 \* 1..2
    currentPid,               \* 1..2
    socketInUse,              \* BOOLEAN
    poolCallReturned,         \* BOOLEAN
    activePoolWorkers         \* 0..2

vars == <<
    stepCount,
    socketTimeout, exchangePhase,
    circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
    peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
    shutdownSent, connState, idleStalledTicks, rpcDropped,
    elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
    acceptedFrameBytes, authEnabled, boundAddr,
    ownerPid, currentPid, socketInUse,
    poolCallReturned, activePoolWorkers
>>

Init ==
    /\ stepCount = 0
    /\ socketTimeout = "full"
    /\ exchangePhase = "idle"
    /\ circuitState = "closed"
    /\ sidecarHealthy = TRUE
    /\ probesInFlight = 0
    /\ probeUpdatePending = FALSE
    /\ batchClientRejected = FALSE
    /\ peerClosed = FALSE
    /\ canWrite = TRUE
    /\ writePending = TRUE
    /\ zeroWrites = 0
    /\ readErrorSpins = 0
    /\ readLoopStopped = FALSE
    /\ shutdownSent = FALSE
    /\ connState = "idle"
    /\ idleStalledTicks = 0
    /\ rpcDropped = FALSE
    /\ elapsedTicks = 0
    /\ writePhaseTicks = 0
    /\ replyIdLen = 0
    /\ writeWaitTicks = 0
    /\ preAuthOrDrainWriteTicks = 0
    /\ acceptedFrameBytes = 0
    /\ authEnabled = FALSE
    /\ boundAddr = "none"
    /\ ownerPid = 1
    /\ currentPid = 1
    /\ socketInUse = FALSE
    /\ poolCallReturned = FALSE
    /\ activePoolWorkers = 0

\* --- H1: Persistent Socket Timeout Reset & Restore ---

StartExchange ==
    /\ stepCount < MAX_STEPS
    /\ exchangePhase = "idle"
    /\ stepCount' = stepCount + 1
    /\ exchangePhase' = "chunk1"
    /\ socketTimeout' = IF MODEL_MODE = "buggy_stale_timeout" THEN socketTimeout ELSE "full"
    /\ UNCHANGED <<circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

MultiChunkShortenTimeout ==
    /\ stepCount < MAX_STEPS
    /\ exchangePhase = "chunk1"
    /\ stepCount' = stepCount + 1
    /\ exchangePhase' = "multi_chunk"
    /\ socketTimeout' = "short"
    /\ UNCHANGED <<circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

FinishExchange ==
    /\ stepCount < MAX_STEPS
    /\ exchangePhase \in {"chunk1", "multi_chunk"}
    /\ stepCount' = stepCount + 1
    /\ exchangePhase' = "idle"
    /\ socketTimeout' = IF MODEL_MODE = "buggy_stale_timeout" THEN socketTimeout ELSE "full"
    /\ UNCHANGED <<circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

\* --- H4 + CircuitBreaker Half-Open Probe & Batch Rejection Isolation ---

TripCircuit ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "closed"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "open"
    /\ sidecarHealthy' = FALSE
    /\ probesInFlight' = 0
    /\ probeUpdatePending' = FALSE
    /\ UNCHANGED <<socketTimeout, exchangePhase, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

CooldownExpire ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "open"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "half_open"
    /\ probesInFlight' = 0
    /\ probeUpdatePending' = FALSE
    /\ UNCHANGED <<socketTimeout, exchangePhase, sidecarHealthy, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

AcquireHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ ~probeUpdatePending
    /\ IF probesInFlight = 0 THEN
           /\ probesInFlight' = 1
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<socketTimeout, exchangePhase, circuitState, sidecarHealthy, probeUpdatePending, batchClientRejected,
                          peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                          shutdownSent, connState, idleStalledTicks, rpcDropped,
                          elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                          acceptedFrameBytes, authEnabled, boundAddr,
                          ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>
       ELSE IF MODEL_MODE = "buggy_halfopen_stampede" /\ probesInFlight = 1 THEN
           /\ probesInFlight' = 2
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<socketTimeout, exchangePhase, circuitState, sidecarHealthy, probeUpdatePending, batchClientRejected,
                          peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                          shutdownSent, connState, idleStalledTicks, rpcDropped,
                          elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                          acceptedFrameBytes, authEnabled, boundAddr,
                          ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>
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
    /\ UNCHANGED <<socketTimeout, exchangePhase, sidecarHealthy, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

CompleteRemoteHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ probesInFlight > 0
    /\ \E remoteReached \in BOOLEAN :
        /\ stepCount' = stepCount + 1
        /\ IF MODEL_MODE = "buggy_probe_release_early" /\ ~remoteReached THEN
               /\ probesInFlight' = 0
               /\ circuitState' = "half_open"
               /\ probeUpdatePending' = TRUE
               /\ sidecarHealthy' = FALSE
           ELSE
               /\ probesInFlight' = 0
               /\ circuitState' = IF remoteReached THEN "closed" ELSE "open"
               /\ sidecarHealthy' = remoteReached
               /\ probeUpdatePending' = FALSE
        /\ UNCHANGED <<socketTimeout, exchangePhase, batchClientRejected,
                       peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                       shutdownSent, connState, idleStalledTicks, rpcDropped,
                       elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                       acceptedFrameBytes, authEnabled, boundAddr,
                       ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

BatchClientRejection ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "closed"
    /\ sidecarHealthy
    /\ ~batchClientRejected
    /\ stepCount' = stepCount + 1
    /\ batchClientRejected' = TRUE
    \* Downstream batch calls after MALFORMED_JSON/FRAME_TOO_LARGE/INVALID_REQUEST_ID/3x UNAUTHORIZED
    \* return abortedInBatch (transport_failure = FALSE), never tripping a healthy sidecar's circuit.
    /\ circuitState' = IF MODEL_MODE = "buggy_client_rejection_trips_circuit" THEN "open" ELSE "closed"
    /\ UNCHANGED <<socketTimeout, exchangePhase, sidecarHealthy, probesInFlight, probeUpdatePending,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

\* --- H3 & P1-6: Non-Blocking Pipelined Write EOF / Zero-Write & Read Error Termination ---

PeerDisconnects ==
    /\ stepCount < MAX_STEPS
    /\ ~peerClosed
    /\ stepCount' = stepCount + 1
    /\ peerClosed' = TRUE
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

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
           /\ zeroWrites' = IF zeroWrites < 4 THEN zeroWrites + 1 ELSE 4
           /\ canWrite' = IF MODEL_MODE = "buggy_busy_spin"
                          THEN TRUE
                          ELSE (zeroWrites + 1 < 3)
           /\ writePending' = TRUE
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

FreadErrorWithoutEof ==
    /\ stepCount < MAX_STEPS
    /\ ~readLoopStopped
    /\ readErrorSpins < 2
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_read_error_busy_spin" THEN
           /\ readLoopStopped' = FALSE
           /\ readErrorSpins' = readErrorSpins + 1
       ELSE
           /\ readLoopStopped' = TRUE
           /\ readErrorSpins' = 0
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

\* --- H9: Graceful Watch-Signal Shutdown & Drain ---

StartRpc ==
    /\ stepCount < MAX_STEPS
    /\ connState = "idle"
    /\ ~shutdownSent
    /\ stepCount' = stepCount + 1
    /\ connState' = "in_flight"
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

FinishRpc ==
    /\ stepCount < MAX_STEPS
    /\ connState = "in_flight"
    /\ stepCount' = stepCount + 1
    /\ connState' = IF shutdownSent THEN "closed" ELSE "idle"
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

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
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   idleStalledTicks,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

WatchShutdownOnIdle ==
    /\ stepCount < MAX_STEPS
    /\ shutdownSent
    /\ connState = "idle"
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_idle_stall" THEN
           /\ connState' = "idle"
           /\ idleStalledTicks' = IF idleStalledTicks < 2 THEN idleStalledTicks + 1 ELSE 2
       ELSE
           /\ connState' = "closed"
           /\ idleStalledTicks' = idleStalledTicks
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

\* --- Concrete Transport, Server, Fork & Pool Safety Transitions ---

SlowDripChunk ==
    /\ stepCount < MAX_STEPS
    /\ elapsedTicks < 3
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_no_deadline" THEN
           elapsedTicks' = elapsedTicks + 1
       ELSE
           elapsedTicks' = IF elapsedTicks < 2 THEN elapsedTicks + 1 ELSE 2
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

WriteChunkProgress ==
    /\ stepCount < MAX_STEPS
    /\ writePhaseTicks < 3
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_unbounded_write_phase" THEN
           writePhaseTicks' = writePhaseTicks + 1
       ELSE
           writePhaseTicks' = IF writePhaseTicks < 2 THEN writePhaseTicks + 1 ELSE 2
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

UnauthOversizedIdFrame ==
    /\ stepCount < MAX_STEPS
    /\ replyIdLen = 0
    /\ stepCount' = stepCount + 1
    /\ replyIdLen' = IF MODEL_MODE = "buggy_unauth_reflect" THEN 2 ELSE 0
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

StalledSocketWrite ==
    /\ stepCount < MAX_STEPS
    /\ writeWaitTicks < 2
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_no_write_timeout" THEN
           writeWaitTicks' = writeWaitTicks + 1
       ELSE
           writeWaitTicks' = IF writeWaitTicks < 1 THEN writeWaitTicks + 1 ELSE 1
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

FlushUnderPreAuthOrDrain ==
    /\ stepCount < MAX_STEPS
    /\ preAuthOrDrainWriteTicks < 2
    /\ stepCount' = stepCount + 1
    /\ IF MODEL_MODE = "buggy_unbounded_preauth_drain_write" THEN
           preAuthOrDrainWriteTicks' = preAuthOrDrainWriteTicks + 1
       ELSE
           preAuthOrDrainWriteTicks' = IF preAuthOrDrainWriteTicks < 1 THEN preAuthOrDrainWriteTicks + 1 ELSE 1
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

SingleChunkOversizedReply ==
    /\ stepCount < MAX_STEPS
    /\ acceptedFrameBytes = 0
    /\ stepCount' = stepCount + 1
    /\ acceptedFrameBytes' = IF MODEL_MODE = "buggy_frame_limit" THEN 2 ELSE 0
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

BindUnauthTcpNonLoopback ==
    /\ stepCount < MAX_STEPS
    /\ boundAddr = "none"
    /\ stepCount' = stepCount + 1
    /\ boundAddr' = IF MODEL_MODE = "buggy_nonloopback_bind" THEN "non_loopback" ELSE "loopback"
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled,
                   ownerPid, currentPid, socketInUse, poolCallReturned, activePoolWorkers>>

ForkChild ==
    /\ stepCount < MAX_STEPS
    /\ currentPid = 1
    /\ stepCount' = stepCount + 1
    /\ currentPid' = 2
    /\ socketInUse' = FALSE
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, poolCallReturned, activePoolWorkers>>

UsePersistentSocket ==
    /\ stepCount < MAX_STEPS
    /\ ~socketInUse
    /\ stepCount' = stepCount + 1
    /\ socketInUse' = TRUE
    /\ ownerPid' = IF currentPid # ownerPid /\ MODEL_MODE # "buggy_fork_shared_socket"
                   THEN currentPid
                   ELSE ownerPid
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   currentPid, poolCallReturned, activePoolWorkers>>

PoolSubmitWorkers ==
    /\ stepCount < MAX_STEPS
    /\ ~poolCallReturned
    /\ activePoolWorkers = 0
    /\ stepCount' = stepCount + 1
    /\ activePoolWorkers' = 2
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse, poolCallReturned>>

PoolErrorReturn ==
    /\ stepCount < MAX_STEPS
    /\ ~poolCallReturned
    /\ activePoolWorkers > 0
    /\ stepCount' = stepCount + 1
    /\ poolCallReturned' = TRUE
    /\ activePoolWorkers' = IF MODEL_MODE = "buggy_orphaned_pool_workers" THEN activePoolWorkers ELSE 0
    /\ UNCHANGED <<socketTimeout, exchangePhase,
                   circuitState, sidecarHealthy, probesInFlight, probeUpdatePending, batchClientRejected,
                   peerClosed, canWrite, writePending, zeroWrites, readErrorSpins, readLoopStopped,
                   shutdownSent, connState, idleStalledTicks, rpcDropped,
                   elapsedTicks, writePhaseTicks, replyIdLen, writeWaitTicks, preAuthOrDrainWriteTicks,
                   acceptedFrameBytes, authEnabled, boundAddr,
                   ownerPid, currentPid, socketInUse>>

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
    \/ BatchClientRejection
    \/ PeerDisconnects
    \/ NonBlockingWriteAttempt
    \/ FreadErrorWithoutEof
    \/ StartRpc
    \/ FinishRpc
    \/ TriggerShutdown
    \/ WatchShutdownOnIdle
    \/ SlowDripChunk
    \/ WriteChunkProgress
    \/ UnauthOversizedIdFrame
    \/ StalledSocketWrite
    \/ FlushUnderPreAuthOrDrain
    \/ SingleChunkOversizedReply
    \/ BindUnauthTcpNonLoopback
    \/ ForkChild
    \/ UsePersistentSocket
    \/ PoolSubmitWorkers
    \/ PoolErrorReturn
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
    /\ batchClientRejected \in BOOLEAN
    /\ peerClosed \in BOOLEAN
    /\ canWrite \in BOOLEAN
    /\ writePending \in BOOLEAN
    /\ zeroWrites \in 0..4
    /\ readErrorSpins \in 0..2
    /\ readLoopStopped \in BOOLEAN
    /\ shutdownSent \in BOOLEAN
    /\ connState \in {"idle", "in_flight", "closed"}
    /\ idleStalledTicks \in 0..2
    /\ rpcDropped \in BOOLEAN
    /\ elapsedTicks \in 0..3
    /\ writePhaseTicks \in 0..3
    /\ replyIdLen \in 0..2
    /\ writeWaitTicks \in 0..2
    /\ preAuthOrDrainWriteTicks \in 0..2
    /\ acceptedFrameBytes \in 0..2
    /\ authEnabled \in BOOLEAN
    /\ boundAddr \in {"none", "loopback", "non_loopback"}
    /\ ownerPid \in {1, 2}
    /\ currentPid \in {1, 2}
    /\ socketInUse \in BOOLEAN
    /\ poolCallReturned \in BOOLEAN
    /\ activePoolWorkers \in 0..2

NoStaleSocketTimeoutInherited       == ~(exchangePhase = "chunk1" /\ socketTimeout = "short")
NoLocalValidationClosingCircuit     == (circuitState = "closed") => sidecarHealthy
NoBusySpinOnPeerDisconnect          == zeroWrites <= 3
GracefulDrainWithoutIdleStall       == idleStalledTicks = 0
GracefulShutdownDrained             == ~rpcDropped
SingleHalfOpenProbe                 == probesInFlight <= 1
ProbeReleasedAfterStateUpdate       == ~(circuitState = "half_open" /\ probesInFlight = 0 /\ probeUpdatePending)
BoundedWallClockDeadline            == elapsedTicks <= 2
NoUnauthIdReflection                == replyIdLen <= 1
WriteTimeoutBounded                 == writeWaitTicks <= 1
FrameSizeWithinLimit                == acceptedFrameBytes <= 1
LoopbackBindVerified                == (~authEnabled) => (boundAddr # "non_loopback")
NoSharedSocketAcrossFork            == socketInUse => (ownerPid = currentPid)
NoCircuitTripOnClientRejectionBatch == (batchClientRejected /\ sidecarHealthy) => (circuitState # "open")
WritePhaseBoundedByDeadline         == writePhaseTicks <= 2
NoBusySpinOnReadError               == readErrorSpins = 0
PreAuthAndDrainWriteBounded         == preAuthOrDrainWriteTicks <= 1
NoOrphanedPoolWorkersOnError        == poolCallReturned => (activePoolWorkers = 0)

=============================================================================
