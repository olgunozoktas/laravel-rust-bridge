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
    sandboxBTransport,
    sandboxBObservedEndpoint,
    \* Default sidecar Octane sandbox isolation state:
    rootDefaultEndpoint,
    sandboxADefaultTransport,
    sandboxBDefaultObserved,
    \* Octane single-tenant matching-config delegation vs tenant-override state:
    rootDelegatedBreaker,
    matchingSandboxStage,
    \* Octane sandbox-bound SidecarTransport::class override under circuit_breaker.enabled = true (F1):
    sandboxInnerOverrideState,
    \* Octane sandbox lazy singleton()/bind() override isolation (Wave 48 #3):
    sandboxLazyOverrideState,
    \* Octane sandbox extend(SidecarTransportInterface/CircuitBreakerTransport) isolation (Wave 49 P1-1/P1-2):
    sandboxExtenderState,
    \* Diagnostic violation latches
    reusedDirtyOrHalfClosed,
    staleShortTimeoutObserved,
    circuitTrippedOnIdleFin,
    eintrFailedPrematurely,
    sandboxCrossTenantPoisoned,
    defaultCrossTenantPoisoned,
    siblingSandboxDisconnected,
    matchingSandboxBreakerReset,
    tenantOverrideSharedRoot,
    innerOverrideDelegatedToRoot,
    lazyOverrideDelegatedToRoot,
    extenderRecursed,
    rootSocketClosedBySandboxBreaker

vars == <<
    step, sockState, phpFeofFlag, sockTimeout, timeoutDirty,
    phase, idempotent, reused, serverExecutedCount, eintrSeen,
    deadlineRem, circuitState, workerStopping,
    rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
    rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
    rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
    reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
    circuitTrippedOnIdleFin, eintrFailedPrematurely,
    sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
    matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
    /\ sandboxBTransport \in {"none", "tenantB_open", "closed"}
    /\ sandboxBObservedEndpoint \in {"none", "tenantB", "tenantA"}
    /\ rootDefaultEndpoint \in {"none", "root", "tenantA"}
    /\ sandboxADefaultTransport \in {"none", "tenantA_open", "closed"}
    /\ sandboxBDefaultObserved \in {"none", "tenantB", "tenantA"}
    /\ rootDelegatedBreaker \in {"closed", "open"}
    /\ matchingSandboxStage \in {"init", "req1_failed", "req1_terminated", "req2_checked"}
    /\ sandboxInnerOverrideState \in {"none", "wrapped_open", "closed"}
    /\ sandboxLazyOverrideState \in {"none", "isolated_open", "closed"}
    /\ sandboxExtenderState \in {"none", "isolated_open", "leaked_root_inner", "closed"}
    /\ reusedDirtyOrHalfClosed \in BOOLEAN
    /\ staleShortTimeoutObserved \in BOOLEAN
    /\ circuitTrippedOnIdleFin \in BOOLEAN
    /\ eintrFailedPrematurely \in BOOLEAN
    /\ sandboxCrossTenantPoisoned \in BOOLEAN
    /\ defaultCrossTenantPoisoned \in BOOLEAN
    /\ siblingSandboxDisconnected \in BOOLEAN
    /\ matchingSandboxBreakerReset \in BOOLEAN
    /\ tenantOverrideSharedRoot \in BOOLEAN
    /\ innerOverrideDelegatedToRoot \in BOOLEAN
    /\ lazyOverrideDelegatedToRoot \in BOOLEAN
    /\ extenderRecursed \in BOOLEAN
    /\ rootSocketClosedBySandboxBreaker \in BOOLEAN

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
    /\ sandboxBTransport = "none"
    /\ sandboxBObservedEndpoint = "none"
    /\ rootDefaultEndpoint = "none"
    /\ sandboxADefaultTransport = "none"
    /\ sandboxBDefaultObserved = "none"
    /\ rootDelegatedBreaker = "closed"
    /\ matchingSandboxStage = "init"
    /\ sandboxInnerOverrideState = "none"
    /\ sandboxLazyOverrideState = "none"
    /\ sandboxExtenderState = "none"
    /\ reusedDirtyOrHalfClosed = FALSE
    /\ staleShortTimeoutObserved = FALSE
    /\ circuitTrippedOnIdleFin = FALSE
    /\ eintrFailedPrematurely = FALSE
    /\ sandboxCrossTenantPoisoned = FALSE
    /\ defaultCrossTenantPoisoned = FALSE
    /\ siblingSandboxDisconnected = FALSE
    /\ matchingSandboxBreakerReset = FALSE
    /\ tenantOverrideSharedRoot = FALSE
    /\ innerOverrideDelegatedToRoot = FALSE
    /\ lazyOverrideDelegatedToRoot = FALSE
    /\ extenderRecursed = FALSE
    /\ rootSocketClosedBySandboxBreaker = FALSE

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
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        workerStopping, rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        idempotent, reused, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved, circuitTrippedOnIdleFin,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Octane Sandbox A overrides named sidecar `billing` to Tenant A (config differs from root).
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
            /\ UNCHANGED tenantOverrideSharedRoot
       ELSE IF MODEL_MODE = "buggy-octane-override-delegates-root"
       THEN
            \* Buggy: fails SidecarEndpointConfig::equals() check and delegates tenant override to root transport!
            /\ sandboxATransport' = "tenantA_open"
            /\ tenantOverrideSharedRoot' = TRUE
            /\ UNCHANGED rootNamedEndpoint
       ELSE
            \* Fixed: SidecarEndpointConfig::equals() is FALSE -> isolates Sandbox A strictly in WeakMap; root untouched!
            /\ sandboxATransport' = "tenantA_open"
            /\ UNCHANGED <<rootNamedEndpoint, tenantOverrideSharedRoot>>
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Octane Sandbox A overrides default sidecar (`rust_bridge.sidecar`) to Tenant A.
SandboxAResolveDefaultSidecar ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxADefaultTransport = "none"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-octane-default-poison"
       THEN
            \* Buggy: SidecarManager checks $name === 'default' BEFORE $container !== $this->app,
            \* resolving shared root SidecarTransport singleton and poisoning root + leaking socket!
            /\ rootDefaultEndpoint' = "tenantA"
            /\ sandboxADefaultTransport' = "tenantA_open"
       ELSE
            \* Fixed: resolves 'default' from Sandbox A config into WeakMap $sandboxTransports[$sandboxA]['default']!
            /\ sandboxADefaultTransport' = "tenantA_open"
            /\ UNCHANGED rootDefaultEndpoint
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Octane Sandbox A binds a distinct inner `SidecarTransport::class` while `circuit_breaker.enabled = true`
\* and sandbox config equals root config (F1).
SandboxBindInnerUnderCircuitBreaker ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxInnerOverrideState = "none"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-octane-inner-override-cb"
       THEN
            \* Buggy: SidecarManager checks only CircuitBreakerTransport::class, misses SidecarTransport::class,
            \* and delegates back to root's CircuitBreakerTransport!
            /\ innerOverrideDelegatedToRoot' = TRUE
            /\ UNCHANGED sandboxInnerOverrideState
       ELSE
            \* Fixed: SidecarManager detects the distinct sandbox SidecarTransport::class, wraps it in a
            \* sandbox-scoped CircuitBreakerTransport, and caches it in WeakMap $sandboxTransports[$sandbox]['default'].
            /\ sandboxInnerOverrideState' = "wrapped_open"
            /\ UNCHANGED innerOverrideDelegatedToRoot
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>


\* Octane Sandbox A registers a lazy singleton()/bind() transport override without resolving it first (Wave 48 #3).
SandboxLazyBindingOverride ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxLazyOverrideState = "none"
    /\ sandboxExtenderState = "none"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-octane-lazy-override"
       THEN
            \* Buggy: SidecarManager & RustBridgeServiceProvider only check sharedInstance(), miss lazy bindings,
            \* and delegate back to root's default transport!
            /\ lazyOverrideDelegatedToRoot' = TRUE
            /\ UNCHANGED sandboxLazyOverrideState
       ELSE
            \* Fixed: ContainerInspector::hasDistinctBinding() detects lazy singleton()/bind()/extend() overrides
            \* and isolates the resolved tenant transport in the sandbox!
            /\ sandboxLazyOverrideState' = "isolated_open"
            /\ UNCHANGED lazyOverrideDelegatedToRoot
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot,
        extenderRecursed, rootSocketClosedBySandboxBreaker
        >>


\* Octane Sandbox A registers extend(SidecarTransportInterface::class) or extend(CircuitBreakerTransport::class) (Wave 49 P1-1/P1-2).
SandboxExtenderOverride ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxExtenderState = "none"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-octane-extender-recursion"
       THEN
            \* Buggy (P1-1): SidecarManager treats extend() identically to replaced binding and re-calls
            \* $sandbox->make(SidecarTransportInterface::class) infinitely -> stack overflow / OOM.
            /\ extenderRecursed' = TRUE
            /\ UNCHANGED <<sandboxExtenderState, rootSocketClosedBySandboxBreaker>>
       ELSE IF MODEL_MODE = "buggy-octane-cb-extend-root-close"
       THEN
            \* Buggy (P1-2): CircuitBreakerTransport::class extender resolves inner SidecarTransport from root singleton.
            /\ sandboxExtenderState' = "leaked_root_inner"
            /\ UNCHANGED <<extenderRecursed, rootSocketClosedBySandboxBreaker>>
       ELSE
            \* Fixed: per-sandbox re-entry guard + fresh sandbox-isolated base transport & inner SidecarTransport.
            /\ sandboxExtenderState' = "isolated_open"
            /\ UNCHANGED <<extenderRecursed, rootSocketClosedBySandboxBreaker>>
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot
        >>

\* Octane RequestTerminated for Sandbox A disconnects ONLY Sandbox A (never sibling Sandbox B or root).
OctaneRequestTerminatedSandboxA ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ (sandboxATransport = "tenantA_open" \/ sandboxADefaultTransport = "tenantA_open" \/ sandboxInnerOverrideState = "wrapped_open" \/ sandboxLazyOverrideState = "isolated_open" \/ sandboxExtenderState \in {"isolated_open", "leaked_root_inner"})
    /\ step' = step + 1
    /\ sandboxATransport' = IF sandboxATransport = "tenantA_open" THEN "closed" ELSE sandboxATransport
    /\ sandboxADefaultTransport' =
        IF sandboxADefaultTransport = "tenantA_open" /\ MODEL_MODE /= "buggy-octane-default-poison"
        THEN "closed"
        ELSE sandboxADefaultTransport
    /\ sandboxInnerOverrideState' =
        IF sandboxInnerOverrideState = "wrapped_open" THEN "closed" ELSE sandboxInnerOverrideState
    /\ sandboxLazyOverrideState' =
        IF sandboxLazyOverrideState = "isolated_open" THEN "closed" ELSE sandboxLazyOverrideState
    /\ sandboxExtenderState' =
        IF sandboxExtenderState \in {"isolated_open", "leaked_root_inner"} THEN "closed" ELSE sandboxExtenderState
    /\ rootSocketClosedBySandboxBreaker' =
        IF sandboxExtenderState = "leaked_root_inner" THEN TRUE ELSE rootSocketClosedBySandboxBreaker
    /\ IF MODEL_MODE = "buggy-sibling-sandbox-flush" /\ sandboxBTransport = "tenantB_open"
       THEN
            \* Buggy: BridgeManager::flushResolvedModules($sandboxA) checked $sandbox !== $this->app,
            \* escalating to disconnectAllSandboxes() and killing sibling Sandbox B's open socket!
            /\ sandboxBTransport' = "closed"
            /\ siblingSandboxDisconnected' = TRUE
       ELSE
            /\ UNCHANGED <<sandboxBTransport, siblingSandboxDisconnected>>
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed
        >>

\* Octane Sandbox B resolves named sidecar `billing` (configured for Tenant B).
SandboxBResolveNamedSidecar ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxBObservedEndpoint = "none"
    /\ step' = step + 1
    /\ sandboxBTransport' = "tenantB_open"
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
        rootNamedEndpoint, sandboxATransport,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Octane Sandbox B resolves default sidecar (`rust_bridge.sidecar`, configured for Tenant B).
SandboxBResolveDefaultSidecar ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ sandboxBDefaultObserved = "none"
    /\ step' = step + 1
    /\ IF rootDefaultEndpoint = "tenantA"
       THEN
            \* Poisoned root default singleton returns Tenant A's endpoint to Sandbox B!
            /\ sandboxBDefaultObserved' = "tenantA"
            /\ defaultCrossTenantPoisoned' = TRUE
       ELSE
            /\ sandboxBDefaultObserved' = "tenantB"
            /\ UNCHANGED defaultCrossTenantPoisoned
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport,
        rootDelegatedBreaker, matchingSandboxStage, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Single-tenant Octane Request 1 (identical config to root) hits transport failure and trips shared root breaker.
MatchingSandboxReq1Fail ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ matchingSandboxStage = "init"
    /\ step' = step + 1
    /\ matchingSandboxStage' = "req1_failed"
    /\ IF MODEL_MODE = "buggy-octane-no-root-reuse"
       THEN
            \* Buggy: builds a fresh per-request transport/breaker instead of delegating to root;
            \* failure is lost when Sandbox 1 terminates!
            /\ UNCHANGED rootDelegatedBreaker
       ELSE
            \* Fixed: SidecarEndpointConfig::equals() is TRUE -> delegates to root persistent transport
            \* and shared CircuitBreakerTransport, tripping root breaker across requests.
            /\ rootDelegatedBreaker' = "open"
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Octane RequestTerminated for single-tenant Request 1 leaves root's shared transport and breaker intact.
MatchingSandboxReq1Terminated ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ matchingSandboxStage = "req1_failed"
    /\ step' = step + 1
    /\ matchingSandboxStage' = "req1_terminated"
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Single-tenant Octane Request 2 (identical config to root) MUST observe root's open breaker.
MatchingSandboxReq2Check ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ matchingSandboxStage = "req1_terminated"
    /\ step' = step + 1
    /\ matchingSandboxStage' = "req2_checked"
    /\ matchingSandboxBreakerReset' = (rootDelegatedBreaker /= "open")
    /\ UNCHANGED <<
        sockState, phpFeofFlag, sockTimeout, timeoutDirty, phase, idempotent, reused,
        serverExecutedCount, eintrSeen, deadlineRem, circuitState, workerStopping,
        rootNamedEndpoint, sandboxATransport, sandboxBTransport, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxADefaultTransport, sandboxBDefaultObserved,
        rootDelegatedBreaker, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
        >>

\* Octane WorkerStopping event tears down all cached persistent sockets (root + sandboxes).
OctaneWorkerStopping ==
    /\ step < MAX_STEPS
    /\ phase = "idle"
    /\ ~workerStopping
    /\ step' = step + 1
    /\ workerStopping' = TRUE
    /\ IF MODEL_MODE = "buggy-octane-no-disconnect"
       THEN UNCHANGED <<sockState, phpFeofFlag, sockTimeout, timeoutDirty, sandboxATransport, sandboxBTransport, sandboxADefaultTransport, sandboxInnerOverrideState, sandboxLazyOverrideState, sandboxExtenderState>>
       ELSE
            /\ sockState' = "closed"
            /\ phpFeofFlag' = FALSE
            /\ sockTimeout' = "full"
            /\ timeoutDirty' = FALSE
            /\ sandboxATransport' = IF sandboxATransport = "tenantA_open" THEN "closed" ELSE sandboxATransport
            /\ sandboxBTransport' = IF sandboxBTransport = "tenantB_open" THEN "closed" ELSE sandboxBTransport
            /\ sandboxADefaultTransport' =
                IF sandboxADefaultTransport = "tenantA_open" /\ MODEL_MODE /= "buggy-octane-default-poison"
                THEN "closed"
                ELSE sandboxADefaultTransport
            /\ sandboxInnerOverrideState' =
                IF sandboxInnerOverrideState = "wrapped_open" THEN "closed" ELSE sandboxInnerOverrideState
            /\ sandboxLazyOverrideState' =
                IF sandboxLazyOverrideState = "isolated_open" THEN "closed" ELSE sandboxLazyOverrideState
            /\ sandboxExtenderState' =
                IF sandboxExtenderState \in {"isolated_open", "leaked_root_inner"} THEN "closed" ELSE sandboxExtenderState
    /\ UNCHANGED <<
        phase, idempotent, reused, serverExecutedCount, eintrSeen,
        deadlineRem, circuitState, rootNamedEndpoint, sandboxBObservedEndpoint,
        rootDefaultEndpoint, sandboxBDefaultObserved,
        rootDelegatedBreaker, matchingSandboxStage,
        reusedDirtyOrHalfClosed, staleShortTimeoutObserved,
        circuitTrippedOnIdleFin, eintrFailedPrematurely,
        sandboxCrossTenantPoisoned, defaultCrossTenantPoisoned, siblingSandboxDisconnected,
        matchingSandboxBreakerReset, tenantOverrideSharedRoot, innerOverrideDelegatedToRoot, lazyOverrideDelegatedToRoot, extenderRecursed, rootSocketClosedBySandboxBreaker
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
    \/ SandboxAResolveDefaultSidecar
    \/ SandboxBindInnerUnderCircuitBreaker
    \/ SandboxLazyBindingOverride
    \/ SandboxExtenderOverride
    \/ OctaneRequestTerminatedSandboxA
    \/ SandboxBResolveNamedSidecar
    \/ SandboxBResolveDefaultSidecar
    \/ MatchingSandboxReq1Fail
    \/ MatchingSandboxReq1Terminated
    \/ MatchingSandboxReq2Check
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

NoCrossTenantDefaultSidecarPoisoning ==
    /\ ~defaultCrossTenantPoisoned
    /\ rootDefaultEndpoint /= "tenantA"
    /\ sandboxBDefaultObserved /= "tenantA"

NoSiblingSandboxDisconnectOnRequestTerminated == ~siblingSandboxDisconnected

NoPerRequestBreakerResetOnMatchingSandbox == ~matchingSandboxBreakerReset

NoTenantOverrideSharingRoot == ~tenantOverrideSharedRoot

NoInnerOverrideBypassUnderCircuitBreaker == ~innerOverrideDelegatedToRoot

NoLazyOverrideBypassToRoot == ~lazyOverrideDelegatedToRoot

NoExtenderRecursion == ~extenderRecursed

NoRootSocketTeardownOnBreakerExtend == ~rootSocketClosedBySandboxBreaker

WorkerStoppingClosesSocket ==
    workerStopping => (
        sockState = "closed"
        /\ sandboxATransport /= "tenantA_open"
        /\ sandboxBTransport /= "tenantB_open"
        /\ sandboxADefaultTransport /= "tenantA_open"
        /\ sandboxInnerOverrideState /= "wrapped_open"
        /\ sandboxLazyOverrideState /= "isolated_open"
        /\ sandboxExtenderState /= "isolated_open"
        /\ sandboxExtenderState /= "leaked_root_inner"
    )

=============================================================================
