------------------------- MODULE ClientConnectionPool -------------------------
(*
 * Coupled TLA+ safety specification for PHP `SidecarTransport` + `CircuitBreakerTransport`
 * persistent connection pooling, half-closed / trailing-bytes readiness probing,
 * `$timeoutDirty` restoration, scoped `EINTR` retries, idempotency, and Octane `WorkerStopping`.
 *
 * Verified with TLC under `MAX_STEPS = 12`:
 * - `client-pool-fixed.cfg`: 0 invariant violations across all reachable interleavings.
 * - `client-pool-buggy-*.cfg`: each intentionally triggers its matching invariant violation.
 *)
EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE

VARIABLES
    step,
    \* Underlying OS socket state from PHP's perspective:
    \* "closed" | "open" | "server_fin_unread" | "trailing_bytes"
    sockState,
    \* PHP's cached stream EOF flag (stays FALSE on server_fin_unread until a read sees EOF)
    phpFeofFlag,
    \* Current socket SO_RCVTIMEO/SO_SNDTIMEO setting: "full" | "short"
    sockTimeout,
    \* SidecarTransport::$timeoutDirty flag
    timeoutDirty,
    \* Client call phase: "idle" | "probing" | "writing" | "reading" | "done"
    phase,
    \* Whether the active RPC is idempotent (GET vs POST)
    idempotent,
    \* Whether connect() reused an existing stream
    reused,
    \* Whether a server execution already occurred for this logical RPC
    serverExecutedCount,
    \* Whether EINTR occurred during the current exchange
    eintrSeen,
    \* Remaining monotonic deadline budget (0..3)
    deadlineRem,
    \* CircuitBreakerTransport state: "closed" | "open"
    circuitState,
    \* Whether Octane WorkerStopping was dispatched
    workerStopping,
    \* Named sidecar Octane sandbox isolation state:
    rootNamedEndpoint,
    sandboxATransport,
    sandboxBObservedEndpoint,
    \* Diagnostic violation latches
    reusedDirtyOrHalfClosed,
    staleShortTimeoutObserved,
    circuitTrippedOnIdleFin,
    eintrFailedPrematurely,
    sandboxCrossTenantPoisoned

vars == <<
    step, sockState, phpFeofFlag, sockTimeout, timeoutDirty,
    phase, idempotent, reused, serverExecutedCount, eintrSeen,
    deadlineRem, circuitState, workerStopping,
    rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
    reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
    circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
>>

TypeOK ==
    /\ step \in 0..MAX_STEPS
    /\ sockState \in {"closed", "open", "server_fin_unread", "trailing_bytes"}
    /\ phpFeofFlag \in BOOLEAN
    /\ sockTimeout \in {"full", "short"}
    /\ timeoutDirty \in BOOLEAN
    /\ phase \in {"idle", "probing", "writing", "reading"}
    /\ idempotent \in BOOLEAN
    /\ reused \in BOOLEAN
    /\ serverExecutedCount \in 0..2
    /\ eintrSeen \in BOOLEAN
    /\ deadlineRem \in 0..3
    /\ circuitState \in {"closed", "open"}
    /\ workerStopping \in BOOLEAN
    /\ rootNamedEndpoint \in {"none", "root", "tenantA"}
    /\ sandboxATransport \in {"none", "tenantA_open", "closed"}
    /\ sandboxBObservedEndpoint \in {"none", "tenantB", "tenantA"}
    /\ reusedDirtyOrHalfClosed \in BOOLEAN
    /\ staleShortTimeoutObserved \in BOOLEAN
    /\ circuitTrippedOnIdleFin \in BOOLEAN
    /\ eintrFailedPrematurely \in BOOLEAN
    /\ sandboxCrossTenantPoisoned \in BOOLEAN

Init ==
    /\ step = 0
    /\ sockState = "closed"
    /\ phpFeofFlag = FALSE
    /\ sockTimeout = "full"
    /\ timeoutDirty = FALSE
    /\ phase = "idle"
    /\ idempotent = FALSE
    /\ reused = FALSE
    /\ serverExecutedCount = 0
    /\ eintrSeen = FALSE
    /\ deadlineRem = 3
    /\ circuitState = "closed"
    /\ workerStopping = FALSE
    /\ rootNamedEndpoint = "none"
    /\ sandboxATransport = "none"
    /\ sandboxBObservedEndpoint = "none"
    /\ reusedDirtyOrHalfClosed = FALSE
    /\ staleShortTimeoutObserved = FALSE
    /\ circuitTrippedOnIdleFin = FALSE
    /\ eintrFailedPrematurely = FALSE
    /\ sandboxCrossTenantPoisoned = FALSE

\* Environment: sidecar idle_timeout sends TCP FIN while PHP worker is idle between requests.
ServerIdleTimeoutFin ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ sockState = "open"
    /\ ~workerStopping
    /\ step' = step + 1
    /\ sockState' = "server_fin_unread"
    \* PHP's cached feof() flag does NOT flip until a read observes EOF!
    /\ phpFeofFlag' = FALSE
    /\ UNCHANGED <<
        sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState,
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* Environment: peer pushes unexpected trailing bytes onto idle socket.
ServerInjectTrailingBytes ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ sockState = "open"
    /\ ~workerStopping
    /\ step' = step + 1
    /\ sockState' = "trailing_bytes"
    /\ UNCHANGED <<
        phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState,
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* Client begins an RPC (either non-idempotent POST or idempotent GET).
StartCall(isIdem) ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ circuitState = "closed"
    /\ step' = step + 1
    /\ phase' = "probing"
    /\ idempotent' = isIdem
    /\ reused' = FALSE
    /\ serverExecutedCount' = 0
    /\ eintrSeen' = FALSE
    /\ deadlineRem' = 3
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, circuitState,
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* SidecarTransport::connect(&$reused): probe existing stream via unread_bytes + non-blocking STREAM_PEEK.
ConnectOrReuse ==
    /\ step < MAX_STEPS
    /\ phase = "probing"
    /\ step' = step + 1
    /\ IF sockState = "closed" \/ phpFeofFlag
       THEN
            \* Fresh connection: always full timeout, reused = FALSE.
            /\ sockState' = "open"
            /\ phpFeofFlag' = FALSE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ reused' = FALSE
            /\ phase' = "writing"
            /\ UNCHANGED <<reusedDirtyOrHalfClosed, staleShortTimeoutObserved>>
       ELSE IF MODEL_MODE = "buggy-no-probe"
       THEN
            \* Buggy: relies only on !feof($stream), blindly reusing server_fin_unread or trailing_bytes!
            /\ reused' = TRUE
            /\ phase' = "writing"
            /\ reusedDirtyOrHalfClosed' = (sockState \in {"server_fin_unread", "trailing_bytes"})
            /\ staleShortTimeoutObserved' = (sockTimeout = "short" /\ ~timeoutDirty)
            /\ UNCHANGED <<sockState, phpFeofFlag, sockTimeout, timeoutDirty>>
       ELSE IF sockState \in {"server_fin_unread", "trailing_bytes"}
       THEN
            \* Fixed: unread_bytes > 0 or non-blocking STREAM_PEEK detects half-closed FIN/RST or trailing bytes
            \* and reconnects cleanly with reused = FALSE (zero FD_SETSIZE limit).
            /\ sockState' = "open"
            /\ phpFeofFlag' = FALSE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ reused' = FALSE
            /\ phase' = "writing"
            /\ UNCHANGED <<reusedDirtyOrHalfClosed, staleShortTimeoutObserved>>
       ELSE
            \* Healthy open stream reused; restore full timeout if timeoutDirty was set.
            /\ reused' = TRUE
            /\ phase' = "writing"
            /\ staleShortTimeoutObserved' = (sockTimeout = "short" /\ ~timeoutDirty)
            /\ sockTimeout' = IF timeoutDirty THEN "full" ELSE sockTimeout
            /\ timeoutDirty' = FALSE
            /\ UNCHANGED <<sockState, phpFeofFlag, reusedDirtyOrHalfClosed>>
    /\ UNCHANGED <<
        idempotent, serverExecutedCount, eintrSeen, deadlineRem,
        circuitState, workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* Multi-chunk write or EINTR tightens socket timeout to remaining deadline.
WriteChunkAndTighten ==
    /\ step < MAX_STEPS
    /\ phase = "writing"
    /\ deadlineRem > 1
    /\ step' = step + 1
    /\ deadlineRem' = deadlineRem - 1
    /\ IF sockState = "server_fin_unread"
       THEN
            \* Writing to a half-closed socket fails on read; non-idempotent POST trips circuit breaker!
            /\ sockState' = "closed"
            /\ phpFeofFlag' = TRUE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ phase' = "idle"
            /\ circuitState' = IF ~idempotent THEN "open" ELSE circuitState
            /\ circuitTrippedOnIdleFin' = (~idempotent)
            /\ UNCHANGED <<serverExecutedCount, eintrSeen, eintrFailedPrematurely>>
       ELSE
            /\ sockTimeout' = "short"
            \* Fixed sets timeoutDirty = TRUE BEFORE mutating socket timeout; buggy forgets to mark dirty.
            /\ timeoutDirty' = IF MODEL_MODE = "buggy-timeout-dirty-order" THEN FALSE ELSE TRUE
            /\ phase' = "reading"
            /\ serverExecutedCount' = serverExecutedCount + 1
            /\ UNCHANGED <<
                sockState, phpFeofFlag, circuitState, eintrSeen,
                circuitTrippedOnIdleFin, eintrFailedPrematurely
                >>
    /\ UNCHANGED <<
        idempotent, reused, workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved, sandboxCrossTenantPoisoned
        >>

\* EINTR arrives during blocking fwrite() or fgets() while deadline budget remains.
EintrInterrupt ==
    /\ step < MAX_STEPS
    /\ phase \in {"writing", "reading"}
    /\ sockState = "open"
    /\ deadlineRem > 1
    /\ ~eintrSeen
    /\ step' = step + 1
    /\ eintrSeen' = TRUE
    /\ deadlineRem' = deadlineRem - 1
    /\ IF MODEL_MODE = "buggy-eintr-no-retry"
       THEN
            \* Buggy: treats EINTR as fatal socket drop, failing non-idempotent call prematurely!
            /\ sockState' = "closed"
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ phase' = "idle"
            /\ eintrFailedPrematurely' = TRUE
            /\ UNCHANGED <<phpFeofFlag, circuitState>>
       ELSE
            \* Fixed: scoped set_error_handler retries EINTR after tightening timeout within deadline.
            /\ sockTimeout' = "short"
            /\ timeoutDirty' = IF MODEL_MODE = "buggy-timeout-dirty-order" THEN FALSE ELSE TRUE
            /\ UNCHANGED <<sockState, phpFeofFlag, phase, circuitState, eintrFailedPrematurely>>
    /\ UNCHANGED <<
        idempotent, reused, serverExecutedCount, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved, circuitTrippedOnIdleFin,
        sandboxCrossTenantPoisoned
        >>

\* Mid-flight disconnect AFTER server already executed the RPC on a reused socket.
MidFlightDropAfterServerExec ==
    /\ step < MAX_STEPS
    /\ phase = "reading"
    /\ sockState = "open"
    /\ reused
    /\ serverExecutedCount = 1
    /\ step' = step + 1
    /\ IF idempotent \/ MODEL_MODE = "buggy-retry-non-idempotent"
       THEN
            \* Reconnect fresh and retry (safe ONLY when idempotent = TRUE).
            /\ sockState' = "open"
            /\ phpFeofFlag' = FALSE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ reused' = FALSE
            /\ phase' = "writing"
            /\ UNCHANGED circuitState
       ELSE
            \* Non-idempotent: disconnect and surface protocol error without re-executing!
            /\ sockState' = "closed"
            /\ phpFeofFlag' = FALSE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ phase' = "idle"
            /\ circuitState' = "open"
            /\ UNCHANGED reused
    /\ UNCHANGED <<
        idempotent, serverExecutedCount, eintrSeen, deadlineRem,
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* Normal reply received; `finally` restores full read timeout whenever timeoutDirty is TRUE.
CompleteReply ==
    /\ step < MAX_STEPS
    /\ phase = "reading"
    /\ sockState = "open"
    /\ step' = step + 1
    /\ phase' = "idle"
    /\ sockTimeout' = IF timeoutDirty THEN "full" ELSE sockTimeout
    /\ timeoutDirty' = FALSE
    /\ UNCHANGED <<
        sockState, phpFeofFlag, idempotent, reused, serverExecutedCount,
        eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* Octane Sandbox A overrides named sidecar `billing` to Tenant A.
SandboxAResolveNamedSidecar ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxATransport = "none"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-octane-sandbox-poison"
       THEN
            \* Buggy: caches Sandbox A's transport/config into root SidecarManager::$transports/$configs!
            /\ rootNamedEndpoint' = "tenantA"
            /\ sandboxATransport' = "tenantA_open"
       ELSE
            \* Fixed: isolates Sandbox A strictly in WeakMap<Application, array>; root stays untouched!
            /\ sandboxATransport' = "tenantA_open"
            /\ UNCHANGED rootNamedEndpoint
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        sandboxBObservedEndpoint, reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

\* Octane RequestTerminated for Sandbox A disconnects its isolated transport without touching root socket.
OctaneRequestTerminatedSandboxA ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ sandboxATransport = "tenantA_open"
    /\ step' = step + 1
    /\ sandboxATransport' = "closed"
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxBObservedEndpoint, reusedDirtyOrHalfClosed,
        staleShortTimeoutObserved, circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned
        >>

\* Octane Sandbox B resolves named sidecar `billing` (configured for Tenant B).
SandboxBResolveNamedSidecar ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxBObservedEndpoint = "none"
    /\ step' = step + 1
    /\ IF rootNamedEndpoint = "tenantA"
       THEN
            \* Poisoned root cache returns Tenant A's transport to Sandbox B!
            /\ sandboxBObservedEndpoint' = "tenantA"
            /\ sandboxCrossTenantPoisoned' = TRUE
       ELSE
            /\ sandboxBObservedEndpoint' = "tenantB"
            /\ UNCHANGED sandboxCrossTenantPoisoned
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, reusedDirtyOrHalfClosed,
        staleShortTimeoutObserved, circuitTrippedOnIdleFin, eintrFailedPrematurely
        >>

\* Octane WorkerStopping event tears down all cached persistent sockets (root + sandboxes).
OctaneWorkerStopping ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ step' = step + 1
    /\ workerStopping' = TRUE
    /\ IF MODEL_MODE = "buggy-octane-no-disconnect"
       THEN UNCHANGED <<sockState, phpFeofFlag, sockTimeout, timeoutDirty, sandboxATransport>>
       ELSE
            /\ sockState' = "closed"
            /\ phpFeofFlag' = FALSE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ sandboxATransport' = IF sandboxATransport = "tenantA_open" THEN "closed" ELSE sandboxATransport
    /\ UNCHANGED <<
        phase, idempotent, reused, serverExecutedCount, eintrSeen,
        deadlineRem, circuitState, rootNamedEndpoint, sandboxBObservedEndpoint,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely, sandboxCrossTenantPoisoned
        >>

Done ==
    /\ (step = MAX_STEPS \/ workerStopping \/ (phase = "idle" /\ circuitState = "open") \/ (phase = "writing" /\ deadlineRem <= 1) \/ (phase = "reading" /\ sockState /= "open"))
    /\ UNCHANGED vars

Next ==
    \/ ServerIdleTimeoutFin
    \/ ServerInjectTrailingBytes
    \/ StartCall(FALSE)
    \/ StartCall(TRUE)
    \/ ConnectOrReuse
    \/ WriteChunkAndTighten
    \/ EintrInterrupt
    \/ MidFlightDropAfterServerExec
    \/ CompleteReply
    \/ SandboxAResolveNamedSidecar
    \/ OctaneRequestTerminatedSandboxA
    \/ SandboxBResolveNamedSidecar
    \/ OctaneWorkerStopping
    \/ Done

Spec == Init /\ [][Next]_vars

\* ---- Safety Invariants ----

NoReuseOfDirtyOrHalfClosedSocket == ~reusedDirtyOrHalfClosed

NoCircuitTripOnIdleTimeoutPost == ~circuitTrippedOnIdleFin

NoStaleShortTimeoutAfterExchange ==
    /\ ~staleShortTimeoutObserved
    /\ (phase = "idle" /\ sockState /= "closed") => sockTimeout = "full"

EintrRecoveredWithinDeadline == ~eintrFailedPrematurely

NoDuplicateNonIdempotentExecution ==
    (~idempotent) => serverExecutedCount <= 1

NoCrossTenantSandboxPoisoning ==
    /\ ~sandboxCrossTenantPoisoned
    /\ rootNamedEndpoint /= "tenantA"
    /\ sandboxBObservedEndpoint /= "tenantA"

WorkerStoppingClosesSocket ==
    workerStopping => (sockState = "closed" /\ sandboxATransport /= "tenantA_open")

=============================================================================
