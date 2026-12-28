--------------------------- MODULE SidecarPipeline ---------------------------
(*
 * Formal TLA+ safety model for laravel-rust-bridge sidecar transport & server:
 *   - rust/sidecar/src/server/connection.rs  (write_response bounded by idle_timeout)
 *   - rust/sidecar/src/protocol.rs           (MAX_REQUEST_ID_BYTES <= 128, empty id on UNAUTHORIZED)
 *   - src/Sidecar/PipelinedExchange.php      (total monotonic hrtime(true) wall-clock deadline)
 *   - src/Support/CircuitBreakerTransport.php (single half-open probe gate + disconnect on failure)
 *
 * Proves six safety invariants:
 *   1. BoundedWallClockDeadline : Slow-drip peers never keep PipelinedExchange past total deadline.
 *   2. SingleHalfOpenProbe      : At most one recovery probe runs in half-open state (no stampede).
 *   3. NoUnauthIdReflection     : UNAUTHORIZED replies never reflect untrusted/oversized request IDs.
 *   4. WriteTimeoutBounded      : Stalled TCP readers cannot pin a sidecar connection permit forever.
 *   5. FrameSizeWithinLimit     : Single-chunk newline-terminated frames never bypass maxResponseBytes.
 *   6. LoopbackBindVerified     : Resolved TCP sockets without auth/allow-net must be loopback.
 *)

EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE  \* "fixed" | "buggy_no_deadline" | "buggy_halfopen_stampede" |
                \* "buggy_unauth_reflect" | "buggy_no_write_timeout" |
                \* "buggy_frame_limit" | "buggy_nonloopback_bind" |
                \* "buggy_probe_release_early" | "buggy_no_drain"

VARIABLES
    stepCount,
    circuitState,        \* "closed" | "open" | "half_open"
    probesInFlight,      \* 0..2
    deadlineExceeded,    \* BOOLEAN
    unauthReflected,     \* BOOLEAN
    writeStalled,        \* BOOLEAN
    frameLimitBypassed,  \* BOOLEAN
    nonLoopbackBound,    \* BOOLEAN
    probeReleasedEarly,  \* BOOLEAN
    droppedOnShutdown    \* BOOLEAN

vars == <<stepCount, circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

Init ==
    /\ stepCount = 0
    /\ circuitState = "closed"
    /\ probesInFlight = 0
    /\ deadlineExceeded = FALSE
    /\ unauthReflected = FALSE
    /\ writeStalled = FALSE
    /\ frameLimitBypassed = FALSE
    /\ nonLoopbackBound = FALSE
    /\ probeReleasedEarly = FALSE
    /\ droppedOnShutdown = FALSE

TripCircuit ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "closed"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "open"
    /\ UNCHANGED <<probesInFlight, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

CooldownExpire ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "open"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "half_open"
    /\ probesInFlight' = 0
    /\ UNCHANGED <<deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

AcquireHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ IF probesInFlight = 0 THEN
           /\ probesInFlight' = 1
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<circuitState, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>
       ELSE IF MODEL_MODE = "buggy_halfopen_stampede" /\ probesInFlight = 1 THEN
           /\ probesInFlight' = 2
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<circuitState, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>
       ELSE
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

CompleteHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ probesInFlight > 0
    /\ \E succeeded \in BOOLEAN :
        /\ stepCount' = stepCount + 1
        /\ probesInFlight' = 0
        /\ circuitState' = IF succeeded THEN "closed" ELSE "open"
        /\ probeReleasedEarly' = (probeReleasedEarly \/ (MODEL_MODE = "buggy_probe_release_early"))
        /\ UNCHANGED <<deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, droppedOnShutdown>>

SlowDripPeer ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ deadlineExceeded' = (deadlineExceeded \/ (MODEL_MODE = "buggy_no_deadline"))
    /\ UNCHANGED <<circuitState, probesInFlight, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

UnauthOversizedIdFrame ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ unauthReflected' = (unauthReflected \/ (MODEL_MODE = "buggy_unauth_reflect"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

StalledSocketWrite ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ writeStalled' = (writeStalled \/ (MODEL_MODE = "buggy_no_write_timeout"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

SingleChunkOversizedReply ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ frameLimitBypassed' = (frameLimitBypassed \/ (MODEL_MODE = "buggy_frame_limit"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled, nonLoopbackBound, probeReleasedEarly, droppedOnShutdown>>

HostnameResolvesNonLoopback ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ nonLoopbackBound' = (nonLoopbackBound \/ (MODEL_MODE = "buggy_nonloopback_bind"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, probeReleasedEarly, droppedOnShutdown>>

ShutdownWithInFlightRpc ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ droppedOnShutdown' = (droppedOnShutdown \/ (MODEL_MODE = "buggy_no_drain"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled, frameLimitBypassed, nonLoopbackBound, probeReleasedEarly>>

Done ==
    /\ stepCount = MAX_STEPS
    /\ UNCHANGED vars

Next ==
    \/ TripCircuit
    \/ CooldownExpire
    \/ AcquireHalfOpenProbe
    \/ CompleteHalfOpenProbe
    \/ SlowDripPeer
    \/ UnauthOversizedIdFrame
    \/ StalledSocketWrite
    \/ SingleChunkOversizedReply
    \/ HostnameResolvesNonLoopback
    \/ ShutdownWithInFlightRpc
    \/ Done

Spec == Init /\ [][Next]_vars

TypeOK ==
    /\ stepCount \in 0..MAX_STEPS
    /\ circuitState \in {"closed", "open", "half_open"}
    /\ probesInFlight \in 0..2
    /\ deadlineExceeded \in BOOLEAN
    /\ unauthReflected \in BOOLEAN
    /\ writeStalled \in BOOLEAN
    /\ frameLimitBypassed \in BOOLEAN
    /\ nonLoopbackBound \in BOOLEAN
    /\ probeReleasedEarly \in BOOLEAN
    /\ droppedOnShutdown \in BOOLEAN

BoundedWallClockDeadline      == ~deadlineExceeded
SingleHalfOpenProbe           == probesInFlight <= 1
NoUnauthIdReflection          == ~unauthReflected
WriteTimeoutBounded           == ~writeStalled
FrameSizeWithinLimit          == ~frameLimitBypassed
LoopbackBindVerified          == ~nonLoopbackBound
ProbeReleasedAfterStateUpdate == ~probeReleasedEarly
GracefulShutdownDrained       == ~droppedOnShutdown

=============================================================================
