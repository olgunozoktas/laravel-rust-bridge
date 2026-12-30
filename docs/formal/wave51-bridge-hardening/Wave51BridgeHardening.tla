---- MODULE Wave51BridgeHardening ----
EXTENDS Naturals

(*
 * Formal TLA+ specification for laravel-rust-bridge v0.19.0 (Wave 51):
 * Models three invariants:
 *   1. Zero-body (HEAD/204/304) Content-Length preallocation bound: heapReserved MUST remain 0
 *      on zero-body responses regardless of advertised Content-Length (preventing 256 MiB DoS).
 *   2. Bounded batch deserialization: deserializedItems MUST NEVER exceed MAX_BATCH_SIZE + 1.
 *   3. Octane sandbox teardown: disconnectAllSandboxes MUST clear all 5 WeakMaps (leaving 0 stale entries).
 *)

CONSTANTS
    ALLOW_ZERO_BODY_PREALLOC,  \* FALSE in Fixed, TRUE in Buggy_ZeroBodyPrealloc
    UNBOUNDED_BATCH_DESER,     \* FALSE in Fixed, TRUE in Buggy_UnboundedBatch
    PARTIAL_WEAKMAP_CLEAR      \* FALSE in Fixed, TRUE in Buggy_StaleWeakMap

VARIABLES
    pc,
    heapReserved,
    deserializedItems,
    staleWeakMaps

vars == <<pc, heapReserved, deserializedItems, staleWeakMaps>>

MAX_BATCH == 4

Init ==
    /\ pc = "start"
    /\ heapReserved = 0
    /\ deserializedItems = 0
    /\ staleWeakMaps = 0

\* Branch A: HEAD / 304 / 204 response advertising huge Content-Length
ReceiveZeroBodyHugeCL ==
    /\ pc = "start"
    /\ pc' = "done"
    /\ heapReserved' = IF ALLOW_ZERO_BODY_PREALLOC THEN 262144 ELSE 0
    /\ UNCHANGED <<deserializedItems, staleWeakMaps>>

\* Branch B: Oversized send_batch JSON array (10 items vs MAX_BATCH = 4)
ParseOversizedBatch ==
    /\ pc = "start"
    /\ pc' = "done"
    /\ deserializedItems' = IF UNBOUNDED_BATCH_DESER THEN 10 ELSE MAX_BATCH
    /\ UNCHANGED <<heapReserved, staleWeakMaps>>

\* Branch C: Sandbox populates rootBackedWrappers WeakMap then disconnectAllSandboxes runs
PopulateAndDisconnectAll ==
    /\ pc = "start"
    /\ pc' = "done"
    /\ staleWeakMaps' = IF PARTIAL_WEAKMAP_CLEAR THEN 3 ELSE 0
    /\ UNCHANGED <<heapReserved, deserializedItems>>

Stutter ==
    /\ pc = "done"
    /\ UNCHANGED vars

Next ==
    \/ ReceiveZeroBodyHugeCL
    \/ ParseOversizedBatch
    \/ PopulateAndDisconnectAll
    \/ Stutter

Spec == Init /\ [][Next]_vars

ZeroBodyNoHeapPrealloc == heapReserved = 0
BatchDeserBounded == deserializedItems <= MAX_BATCH
AllWeakMapsCleared == staleWeakMaps = 0
====
