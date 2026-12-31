---- MODULE Wave52BridgeHardening ----
EXTENDS Naturals

CONSTANTS
    BUG_ISATAP_EARLY_RETURN,
    BUG_STALE_ROOT_WRAPPER,
    BUG_COARSE_ROOT_FLAG

VARIABLES
    \* ISATAP SSRF state
    isatapNonGlobalAllowed,
    \* Octane sandbox state
    sandboxConfigTenant,
    cachedRootWrapper,
    rootBaseUsed,
    pendingRootMarker,
    servedTenantEndpoint,
    customTracked,
    customDisconnected,
    rootDisconnected,
    phase

vars == <<
    isatapNonGlobalAllowed,
    sandboxConfigTenant,
    cachedRootWrapper,
    rootBaseUsed,
    pendingRootMarker,
    servedTenantEndpoint,
    customTracked,
    customDisconnected,
    rootDisconnected,
    phase
>>

Init ==
    /\ isatapNonGlobalAllowed = FALSE
    /\ sandboxConfigTenant = FALSE
    /\ cachedRootWrapper = FALSE
    /\ rootBaseUsed = FALSE
    /\ pendingRootMarker = FALSE
    /\ servedTenantEndpoint = "none"
    /\ customTracked = FALSE
    /\ customDisconnected = FALSE
    /\ rootDisconnected = FALSE
    /\ phase = "init"

\* Step 1: Evaluate non-global IPv6 (e.g. fe80::5efe:8.8.8.8) with ISATAP public IPv4 tail
EvalIsatapNonGlobal ==
    /\ phase = "init"
    /\ isatapNonGlobalAllowed' = BUG_ISATAP_EARLY_RETURN
    /\ phase' = "pre_tenant"
    /\ UNCHANGED <<sandboxConfigTenant, cachedRootWrapper, rootBaseUsed, pendingRootMarker, servedTenantEndpoint, customTracked, customDisconnected, rootDisconnected>>

\* Step 2: Early default transport resolution before tenant middleware (matches root)
ResolveDefaultEarly ==
    /\ phase = "pre_tenant"
    /\ cachedRootWrapper' = TRUE
    /\ rootBaseUsed' = TRUE
    /\ pendingRootMarker' = FALSE \* consumed by resolving() for the root-backed wrapper
    /\ phase' = "custom_resolve"
    /\ UNCHANGED <<isatapNonGlobalAllowed, sandboxConfigTenant, servedTenantEndpoint, customTracked, customDisconnected, rootDisconnected>>

\* Step 3: Resolve custom non-shared SidecarTransportInterface in the same sandbox
ResolveCustomTransport ==
    /\ phase = "custom_resolve"
    /\ IF BUG_COARSE_ROOT_FLAG
       THEN customTracked' = ~rootBaseUsed
       ELSE customTracked' = ~pendingRootMarker
    /\ phase' = "tenant_override"
    /\ UNCHANGED <<isatapNonGlobalAllowed, sandboxConfigTenant, cachedRootWrapper, rootBaseUsed, pendingRootMarker, servedTenantEndpoint, customDisconnected, rootDisconnected>>

\* Step 4: Tenant middleware mutates sandbox config mid-request & resolves default transport
TenantOverrideAndResolve ==
    /\ phase = "tenant_override"
    /\ sandboxConfigTenant' = TRUE
    /\ IF BUG_STALE_ROOT_WRAPPER /\ cachedRootWrapper
       THEN servedTenantEndpoint' = "root"
       ELSE servedTenantEndpoint' = "tenant"
    /\ phase' = "terminate"
    /\ UNCHANGED <<isatapNonGlobalAllowed, cachedRootWrapper, rootBaseUsed, pendingRootMarker, customTracked, customDisconnected, rootDisconnected>>

\* Step 5: Octane RequestTerminated disconnects tracked sandbox transports, never root
RequestTerminated ==
    /\ phase = "terminate"
    /\ customDisconnected' = customTracked
    /\ rootDisconnected' = FALSE
    /\ phase' = "done"
    /\ UNCHANGED <<isatapNonGlobalAllowed, sandboxConfigTenant, cachedRootWrapper, rootBaseUsed, pendingRootMarker, servedTenantEndpoint, customTracked>>

DoneStutter ==
    /\ phase = "done"
    /\ UNCHANGED vars

Next ==
    \/ EvalIsatapNonGlobal
    \/ ResolveDefaultEarly
    \/ ResolveCustomTransport
    \/ TenantOverrideAndResolve
    \/ RequestTerminated
    \/ DoneStutter

Spec == Init /\ [][Next]_vars

\* Safety Invariants
InvIsatapNonGlobalBlocked == ~isatapNonGlobalAllowed
InvTenantIsolated == (phase \in {"terminate", "done"}) => (servedTenantEndpoint = "tenant")
InvCustomTransportDisconnected == (phase = "done") => customDisconnected
InvRootNeverDisconnected == ~rootDisconnected

Safety ==
    /\ InvIsatapNonGlobalBlocked
    /\ InvTenantIsolated
    /\ InvCustomTransportDisconnected
    /\ InvRootNeverDisconnected
====
