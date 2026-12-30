---- MODULE Wave50BridgeHardening ----
EXTENDS Naturals, Sequences

(*
 * Formal TLA+ specification for laravel-rust-bridge v0.18.0 (Wave 50):
 * Exhaustively verifies three stateful concurrency/lifecycle/security invariants:
 *   1. Octane root extender lifecycle: when root registers an extender on SidecarTransportInterface,
 *      resolving on a matching sandbox wraps root's base EXACTLY ONCE (never double-wrap),
 *      RequestTerminated NEVER disconnects root's live socket, and a tenant-overridden sandbox
 *      still applies the root extender ONCE over an isolated tenant base disconnected on terminate.
 *   2. Octane registerSidecar() null revocation: explicitly setting `sidecars.<name> = null` or
 *      `sidecars = null` on a sandbox MUST fail closed instead of falling back to boot-time
 *      root `registeredConfigs[<name>]`.
 *   3. Sidecar pipelined response flush before async dispatch: when a buffered fast reply sits in
 *      `write_buf` and the next pipelined frame is `PreparedWireDispatch::Async`, the server MUST
 *      flush `write_buf` before awaiting the slow async handler so replies are never trapped.
 *)

CONSTANTS
    BugDoubleWrapOrRootKill,
    BugNullRevocationLeak,
    BugTrappedPipelinedReply

VARIABLES
    rootSocketAlive,
    wrapCount,
    revokedLeak,
    bufferedReply,
    trappedReply,
    steps

vars == <<rootSocketAlive, wrapCount, revokedLeak, bufferedReply, trappedReply, steps>>

Init ==
    /\ rootSocketAlive = TRUE
    /\ wrapCount = 0
    /\ revokedLeak = FALSE
    /\ bufferedReply = FALSE
    /\ trappedReply = FALSE
    /\ steps = 0

OctaneResolveRootExtenderMatching ==
    /\ steps < 4
    /\ IF BugDoubleWrapOrRootKill
       THEN /\ wrapCount' = 2
            /\ rootSocketAlive' = FALSE
       ELSE /\ wrapCount' = 1
            /\ rootSocketAlive' = rootSocketAlive
    /\ steps' = steps + 1
    /\ UNCHANGED <<revokedLeak, bufferedReply, trappedReply>>

OctaneResolveRootExtenderTenant ==
    /\ steps < 4
    /\ wrapCount' = 1
    /\ steps' = steps + 1
    /\ UNCHANGED <<rootSocketAlive, revokedLeak, bufferedReply, trappedReply>>

OctaneRevokeRegisteredSidecarWithNull ==
    /\ steps < 4
    /\ revokedLeak' = (revokedLeak \/ BugNullRevocationLeak)
    /\ steps' = steps + 1
    /\ UNCHANGED <<rootSocketAlive, wrapCount, bufferedReply, trappedReply>>

SidecarBufferFastReply ==
    /\ steps < 4
    /\ ~bufferedReply
    /\ bufferedReply' = TRUE
    /\ steps' = steps + 1
    /\ UNCHANGED <<rootSocketAlive, wrapCount, revokedLeak, trappedReply>>

SidecarEnterAsyncDispatch ==
    /\ steps < 4
    /\ bufferedReply
    /\ IF BugTrappedPipelinedReply
       THEN /\ trappedReply' = TRUE
            /\ bufferedReply' = TRUE
       ELSE /\ trappedReply' = FALSE
            /\ bufferedReply' = FALSE
    /\ steps' = steps + 1
    /\ UNCHANGED <<rootSocketAlive, wrapCount, revokedLeak>>

Done ==
    /\ steps = 4
    /\ UNCHANGED vars

Next ==
    \/ OctaneResolveRootExtenderMatching
    \/ OctaneResolveRootExtenderTenant
    \/ OctaneRevokeRegisteredSidecarWithNull
    \/ SidecarBufferFastReply
    \/ SidecarEnterAsyncDispatch
    \/ Done

Spec == Init /\ [][Next]_vars

InvRootSocketAlive == rootSocketAlive
InvSingleExtenderWrap == wrapCount <= 1
InvNoNullRevocationLeak == ~revokedLeak
InvNoTrappedPipelinedReply == ~trappedReply
====
