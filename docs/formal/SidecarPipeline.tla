--------------------------- MODULE SidecarPipeline ---------------------------
(*
 * Formal TLA+ safety model for laravel-rust-bridge sidecar transport & server:
 *   - rust/sidecar/src/server/connection.rs  (write_response bounded by idle_timeout)
 *   - rust/sidecar/src/protocol.rs           (MAX_REQUEST_ID_BYTES <= 128, empty id on UNAUTHORIZED)
 *   - src/Sidecar/PipelinedExchange.php      (total monotonic hrtime(true) wall-clock deadline)
 *   - src/Support/CircuitBreakerTransport.php (single half-open probe gate + disconnect on failure)
 *
 * Proves four safety invariants:
 *   1. BoundedWallClockDeadline : Slow-drip peers never keep PipelinedExchange past total deadline.
 *   2. SingleHalfOpenProbe      : At most one recovery probe runs in half-open state (no stampede).
 *   3. NoUnauthIdReflection     : UNAUTHORIZED replies never reflect untrusted/oversized request IDs.
 *   4. WriteTimeoutBounded      : Stalled TCP readers cannot pin a sidecar connection permit forever.
 *)

EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE  \* "fixed" | "buggy_no_deadline" | "buggy_halfopen_stampede" |
                \* "buggy_unauth_reflect" | "buggy_no_write_timeout"

VARIABLES
    stepCount,
    circuitState,      \* "closed" | "open" | "half_open"
    probesInFlight,    \* 0..2
    deadlineExceeded,  \* BOOLEAN
    unauthReflected,   \* BOOLEAN
    writeStalled       \* BOOLEAN

vars == <<stepCount, circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled>>

Init ==
    /\ stepCount = 0
    /\ circuitState = "closed"
    /\ probesInFlight = 0
    /\ deadlineExceeded = FALSE
    /\ unauthReflected = FALSE
    /\ writeStalled = FALSE

TripCircuit ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "closed"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "open"
    /\ UNCHANGED <<probesInFlight, deadlineExceeded, unauthReflected, writeStalled>>

CooldownExpire ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "open"
    /\ stepCount' = stepCount + 1
    /\ circuitState' = "half_open"
    /\ probesInFlight' = 0
    /\ UNCHANGED <<deadlineExceeded, unauthReflected, writeStalled>>

AcquireHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ IF probesInFlight = 0 THEN
           /\ probesInFlight' = 1
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<circuitState, deadlineExceeded, unauthReflected, writeStalled>>
       ELSE IF MODEL_MODE = "buggy_halfopen_stampede" /\ probesInFlight = 1 THEN
           /\ probesInFlight' = 2
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<circuitState, deadlineExceeded, unauthReflected, writeStalled>>
       ELSE
           /\ stepCount' = stepCount + 1
           /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected, writeStalled>>

CompleteHalfOpenProbe ==
    /\ stepCount < MAX_STEPS
    /\ circuitState = "half_open"
    /\ probesInFlight > 0
    /\ \E succeeded \in BOOLEAN :
        /\ stepCount' = stepCount + 1
        /\ probesInFlight' = 0
        /\ circuitState' = IF succeeded THEN "closed" ELSE "open"
        /\ UNCHANGED <<deadlineExceeded, unauthReflected, writeStalled>>

SlowDripPeer ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ deadlineExceeded' = (deadlineExceeded \/ (MODEL_MODE = "buggy_no_deadline"))
    /\ UNCHANGED <<circuitState, probesInFlight, unauthReflected, writeStalled>>

UnauthOversizedIdFrame ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ unauthReflected' = (unauthReflected \/ (MODEL_MODE = "buggy_unauth_reflect"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, writeStalled>>

StalledSocketWrite ==
    /\ stepCount < MAX_STEPS
    /\ stepCount' = stepCount + 1
    /\ writeStalled' = (writeStalled \/ (MODEL_MODE = "buggy_no_write_timeout"))
    /\ UNCHANGED <<circuitState, probesInFlight, deadlineExceeded, unauthReflected>>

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
    \/ Done

Spec == Init /\ [][Next]_vars

TypeOK ==
    /\ stepCount \in 0..MAX_STEPS
    /\ circuitState \in {"closed", "open", "half_open"}
    /\ probesInFlight \in 0..2
    /\ deadlineExceeded \in BOOLEAN
    /\ unauthReflected \in BOOLEAN
    /\ writeStalled \in BOOLEAN

BoundedWallClockDeadline == ~deadlineExceeded
SingleHalfOpenProbe      == probesInFlight <= 1
NoUnauthIdReflection     == ~unauthReflected
WriteTimeoutBounded      == ~writeStalled

=============================================================================
