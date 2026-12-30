------------------------- MODULE SidecarFramingDrain -------------------------
(*
 * Coupled TLA+ safety specification for Rust sidecar NDJSON connection framing,
 * cancel-safe `read_until(b'\n')` under `tokio::select!`, `MAX_LINE_BYTES` before UTF-8
 * validation, `BoundedFrameWriter` 3-tier response fallback, `timeout_at(drain_deadline)`
 * around dispatch, and `Semaphore` permit accounting vs `drain_active_connections`.
 *
 * Verified with TLC under `MAX_STEPS = 12`:
 * - `framing-drain-fixed.cfg`: 0 invariant violations across all reachable interleavings.
 * - `framing-drain-buggy-*.cfg`: each intentionally triggers its matching invariant violation.
 *)
EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE

\* Symbolic size constants (scaled for exhaustive TLC state space at MAX_STEPS = 12)
MAX_LINE == 4
MAX_RESP == 4

VARIABLES
    step,
    \* Active semaphore permits currently held by the connection (0 or 1)
    heldPermits,
    \* Server shutdown broadcast state: "running" | "draining" | "drained"
    serverState,
    \* Remaining ticks on global drain deadline (0..3)
    drainRem,
    \* Connection loop phase:
    \* "read_wait" | "checking_frame" | "dispatching" | "encoding" | "flushed" | "closed"
    connPhase,
    \* Bytes accumulated in line_buf (0..5)
    lineLen,
    \* Whether line_buf ends with '\n'
    lineHasNl,
    \* Whether reader.buffer() contains a trailing '\n'
    bufHasNl,
    \* Whether line_buf holds a multi-byte UTF-8 boundary split (invalid UTF-8 at MAX_LINE+1)
    multibyteSplit,
    \* Whether raw bytes inside MAX_LINE contain invalid UTF-8
    invalidUtf8InBound,
    \* Last error code emitted on wire: "none" | "OK" | "FRAME_TOO_LARGE" | "MALFORMED_JSON" | "RESPONSE_TOO_LARGE"
    lastCode,
    \* Serialized frame byte length emitted by BoundedFrameWriter (0..6)
    lastFrameBytes,
    \* Peak write_buf capacity observed during frame encoding (1..2*MAX_RESP)
    writeBufCap,
    \* Whether the connection has been promoted to authenticated
    authenticated,
    \* Remaining ticks on PRE_AUTH_TIMEOUT (0..1)
    preAuthRem,
    \* Safety violation latches
    partialBytesLost,
    wrongOversizedError,
    frameOverBudget,
    writeBufDoubledOverBudget,
    drainExceededDeadline,
    rawNewlineInjected,
    validFirstRpcDropped

vars == <<
    step, heldPermits, serverState, drainRem, connPhase,
    lineLen, lineHasNl, bufHasNl, multibyteSplit, invalidUtf8InBound,
    lastCode, lastFrameBytes, writeBufCap, authenticated, preAuthRem,
    partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
    drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
>>

TypeOK ==
    /\ step \in 0..MAX_STEPS
    /\ heldPermits \in 0..1
    /\ serverState \in {"running", "draining", "drained"}
    /\ drainRem \in 0..3
    /\ connPhase \in {"read_wait", "checking_frame", "dispatching", "encoding", "closed"}
    /\ lineLen \in 0..(MAX_LINE + 1)
    /\ lineHasNl \in BOOLEAN
    /\ bufHasNl \in BOOLEAN
    /\ multibyteSplit \in BOOLEAN
    /\ invalidUtf8InBound \in BOOLEAN
    /\ lastCode \in {"none", "OK", "FRAME_TOO_LARGE", "MALFORMED_JSON", "RESPONSE_TOO_LARGE", "SERIALIZATION_ERROR"}
    /\ lastFrameBytes \in 0..(MAX_RESP + 2)
    /\ writeBufCap \in 1..(2 * MAX_RESP)
    /\ authenticated \in BOOLEAN
    /\ preAuthRem \in 0..1
    /\ partialBytesLost \in BOOLEAN
    /\ wrongOversizedError \in BOOLEAN
    /\ frameOverBudget \in BOOLEAN
    /\ writeBufDoubledOverBudget \in BOOLEAN
    /\ drainExceededDeadline \in BOOLEAN
    /\ rawNewlineInjected \in BOOLEAN
    /\ validFirstRpcDropped \in BOOLEAN

Init ==
    /\ step = 0
    /\ heldPermits = 1
    /\ serverState = "running"
    /\ drainRem = 3
    /\ connPhase = "read_wait"
    /\ lineLen = 0
    /\ lineHasNl = FALSE
    /\ bufHasNl = FALSE
    /\ multibyteSplit = FALSE
    /\ invalidUtf8InBound = FALSE
    /\ lastCode = "none"
    /\ lastFrameBytes = 0
    /\ writeBufCap = 1
    /\ authenticated = FALSE
    /\ preAuthRem = 1
    /\ partialBytesLost = FALSE
    /\ wrongOversizedError = FALSE
    /\ frameOverBudget = FALSE
    /\ writeBufDoubledOverBudget = FALSE
    /\ drainExceededDeadline = FALSE
    /\ rawNewlineInjected = FALSE
    /\ validFirstRpcDropped = FALSE

\* Client streams partial bytes of a frame into line_buf while reader.buffer() may also hold '\n'.
ReadPartialChunk(hasBufferedNl) ==
    /\ step < MAX_STEPS
    /\ connPhase = "read_wait"
    /\ lineLen < 2
    /\ ~lineHasNl
    /\ step' = step + 1
    /\ lineLen' = lineLen + 1
    /\ bufHasNl' = (bufHasNl \/ hasBufferedNl)
    /\ UNCHANGED <<
        heldPermits, serverState, drainRem, connPhase, lineHasNl,
        multibyteSplit, invalidUtf8InBound, lastCode, lastFrameBytes, writeBufCap,
        authenticated, preAuthRem,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* Client finishes a normal valid line, an oversized multi-byte UTF-8 line, or an in-bound invalid UTF-8 line.
ReadFrameComplete(kind) ==
    /\ step < MAX_STEPS
    /\ connPhase = "read_wait"
    /\ step' = step + 1
    /\ connPhase' = "checking_frame"
    /\ IF kind = "normal"
       THEN
            /\ lineLen' = 2
            /\ lineHasNl' = TRUE
            /\ multibyteSplit' = FALSE
            /\ invalidUtf8InBound' = FALSE
       ELSE IF kind = "oversized_multibyte"
       THEN
            \* (MAX_LINE + 1) bytes stopping mid-codepoint (no '\n' yet, invalid trailing UTF-8 byte).
            /\ lineLen' = MAX_LINE + 1
            /\ lineHasNl' = FALSE
            /\ multibyteSplit' = TRUE
            /\ invalidUtf8InBound' = FALSE
       ELSE
            \* Invalid UTF-8 within MAX_LINE bytes.
            /\ lineLen' = 2
            /\ lineHasNl' = TRUE
            /\ multibyteSplit' = FALSE
            /\ invalidUtf8InBound' = TRUE
    /\ bufHasNl' = FALSE
    /\ UNCHANGED <<
        heldPermits, serverState, drainRem, lastCode, lastFrameBytes, writeBufCap,
        authenticated, preAuthRem,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* Server receives SIGTERM and broadcasts global drain_deadline via watch channel while connection is in select!
ShutdownDuringSelect ==
    /\ step < MAX_STEPS
    /\ serverState = "running"
    /\ connPhase = "read_wait"
    /\ step' = step + 1
    /\ serverState' = "draining"
    /\ IF ~lineHasNl /\ ~bufHasNl
       THEN
            \* No complete buffered frame: abort idle or incomplete partial line immediately & release permit.
            /\ connPhase' = "closed"
            /\ heldPermits' = 0
            /\ lineLen' = 0
            /\ UNCHANGED partialBytesLost
       ELSE IF MODEL_MODE = "buggy-readline-cancel"
       THEN
            \* Buggy read_line cancellation drops partial bytes already read from BufReader!
            /\ partialBytesLost' = (lineLen > 0)
            /\ lineLen' = 0
            /\ UNCHANGED <<connPhase, heldPermits>>
       ELSE
            \* Fixed read_until(b'\n', &mut line_buf) is cancel-safe: retains lineLen and completes buffered frame!
            /\ UNCHANGED <<connPhase, heldPermits, lineLen, partialBytesLost>>
    /\ UNCHANGED <<
        drainRem, lineHasNl, bufHasNl, multibyteSplit, invalidUtf8InBound,
        lastCode, lastFrameBytes, writeBufCap, authenticated, preAuthRem,
        wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* Validate frame size vs UTF-8 in connection loop.
CheckFrameAndRoute ==
    /\ step < MAX_STEPS
    /\ connPhase = "checking_frame"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-utf8-before-size" /\ multibyteSplit
       THEN
            \* Buggy: UTF-8 check runs before MAX_LINE_BYTES check -> wrongly emits MALFORMED_JSON!
            /\ lastCode' = "MALFORMED_JSON"
            /\ lastFrameBytes' = 2
            /\ wrongOversizedError' = TRUE
            /\ connPhase' = "closed"
            /\ heldPermits' = 0
            /\ lineLen' = 0
            /\ lineHasNl' = FALSE
       ELSE IF lineLen > MAX_LINE
       THEN
            \* Fixed: size check BEFORE UTF-8 guarantees FRAME_TOO_LARGE even across multi-byte UTF-8 split!
            /\ lastCode' = "FRAME_TOO_LARGE"
            /\ lastFrameBytes' = 2
            /\ connPhase' = "closed"
            /\ heldPermits' = 0
            /\ lineLen' = 0
            /\ lineHasNl' = FALSE
            /\ UNCHANGED wrongOversizedError
       ELSE IF invalidUtf8InBound
       THEN
            /\ lastCode' = "MALFORMED_JSON"
            /\ lastFrameBytes' = 2
            /\ connPhase' = "closed"
            /\ heldPermits' = 0
            /\ lineLen' = 0
            /\ lineHasNl' = FALSE
            /\ UNCHANGED wrongOversizedError
       ELSE
            \* Valid UTF-8 frame within MAX_LINE -> enter dispatch!
            /\ connPhase' = "dispatching"
            /\ lineLen' = 0
            /\ lineHasNl' = FALSE
            /\ UNCHANGED <<lastCode, lastFrameBytes, heldPermits, wrongOversizedError>>
    /\ UNCHANGED <<
        serverState, drainRem, bufHasNl, multibyteSplit, invalidUtf8InBound,
        writeBufCap, authenticated, preAuthRem,
        partialBytesLost, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* Valid first authenticated RPC runs longer than PRE_AUTH_TIMEOUT while executing in dispatch_frame_wire_held.
SlowDispatchTicksPreAuth ==
    /\ step < MAX_STEPS
    /\ connPhase = "dispatching"
    /\ ~authenticated
    /\ preAuthRem > 0
    /\ step' = step + 1
    /\ preAuthRem' = preAuthRem - 1
    /\ UNCHANGED <<
        heldPermits, serverState, drainRem, connPhase, lineLen, lineHasNl, bufHasNl,
        multibyteSplit, invalidUtf8InBound, lastCode, lastFrameBytes, writeBufCap, authenticated,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* Shutdown arrives while an RPC is executing inside dispatch_frame_wire_held.
ShutdownDuringDispatch ==
    /\ step < MAX_STEPS
    /\ serverState = "running"
    /\ connPhase = "dispatching"
    /\ step' = step + 1
    /\ serverState' = "draining"
    /\ UNCHANGED <<
        heldPermits, drainRem, connPhase, lineLen, lineHasNl, bufHasNl,
        multibyteSplit, invalidUtf8InBound, lastCode, lastFrameBytes, writeBufCap,
        authenticated, preAuthRem,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* Slow dispatch ticks during shutdown drain.
DispatchTickDuringDrain ==
    /\ step < MAX_STEPS
    /\ serverState = "draining"
    /\ connPhase = "dispatching"
    /\ step' = step + 1
    /\ IF drainRem > 1
       THEN
            /\ drainRem' = drainRem - 1
            /\ UNCHANGED <<connPhase, heldPermits, drainExceededDeadline>>
       ELSE IF MODEL_MODE = "buggy-unbounded-dispatch"
       THEN
            \* Buggy: dispatch ignores drain_deadline, keeping permit held past deadline!
            /\ drainRem' = 0
            /\ drainExceededDeadline' = TRUE
            /\ UNCHANGED <<connPhase, heldPermits>>
       ELSE
            \* Fixed: timeout_at(drain_deadline, dispatch_fut) cancels slow dispatch & releases permit!
            /\ drainRem' = 0
            /\ connPhase' = "closed"
            /\ heldPermits' = 0
            /\ UNCHANGED drainExceededDeadline
    /\ UNCHANGED <<
        serverState, lineLen, lineHasNl, bufHasNl, multibyteSplit,
        invalidUtf8InBound, lastCode, lastFrameBytes, writeBufCap, authenticated, preAuthRem,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        rawNewlineInjected, validFirstRpcDropped
        >>

\* Authenticated dispatch finishes normally and moves to BoundedFrameWriter encoding + write timeout.
DispatchComplete ==
    /\ step < MAX_STEPS
    /\ connPhase = "dispatching"
    /\ (serverState /= "draining" \/ drainRem > 0)
    /\ step' = step + 1
    /\ connPhase' = "encoding"
    /\ IF MODEL_MODE = "buggy-late-auth-promote"
       THEN
            \* Buggy: waits until AFTER flush_write_buf() to set authenticated = TRUE!
            UNCHANGED authenticated
       ELSE
            \* Fixed: promotes authenticated = TRUE immediately BEFORE compute_write_timeout()!
            authenticated' = TRUE
    /\ UNCHANGED <<
        heldPermits, serverState, drainRem, lineLen, lineHasNl, bufHasNl,
        multibyteSplit, invalidUtf8InBound, lastCode, lastFrameBytes, writeBufCap, preAuthRem,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

\* BoundedFrameWriter 3-tier response encoding + P0-1 raw CR/LF NDJSON guard + Wave 48 bounded write_buf + compute_write_timeout.
EncodeAndFlush(tier) ==
    /\ step < MAX_STEPS
    /\ connPhase = "encoding"
    /\ step' = step + 1
    /\ IF ~authenticated /\ preAuthRem = 0
       THEN
            \* compute_write_timeout() sees !authenticated && pre_auth_deadline elapsed -> drops valid response!
            /\ validFirstRpcDropped' = TRUE
            /\ connPhase' = "closed"
            /\ heldPermits' = 0
            /\ UNCHANGED <<lastCode, lastFrameBytes, writeBufCap, authenticated, frameOverBudget, writeBufDoubledOverBudget, rawNewlineInjected>>
       ELSE
            /\ UNCHANGED validFirstRpcDropped
            /\ authenticated' = TRUE
            /\ IF tier = "fits"
               THEN
                    /\ lastCode' = "OK"
                    /\ lastFrameBytes' = MAX_RESP
                    /\ IF MODEL_MODE = "buggy-write-buf-doubling"
                       THEN
                            \* Buggy: unguarded Vec::extend_from_slice / push(b'\n') near MAX_RESP doubles capacity to 2 * MAX_RESP!
                            /\ writeBufCap' = 2 * MAX_RESP
                            /\ writeBufDoubledOverBudget' = TRUE
                       ELSE
                            \* Fixed: next_write_buf_capacity + reserve_exact + WireResponse::Raw pre-reserve caps capacity at MAX_RESP!
                            /\ writeBufCap' = MAX_RESP
                            /\ UNCHANGED writeBufDoubledOverBudget
                    /\ UNCHANGED <<frameOverBudget, rawNewlineInjected>>
               ELSE IF tier = "raw_with_crlf"
               THEN
                    \* Module returned a RawValue containing raw '\n' or '\r' (pretty-printed or smuggled).
                    IF MODEL_MODE = "buggy-raw-newline"
                    THEN
                        \* Buggy: emits raw CR/LF directly into NDJSON stream, injecting extra frames!
                        /\ lastCode' = "OK"
                        /\ lastFrameBytes' = 3
                        /\ rawNewlineInjected' = TRUE
                        /\ UNCHANGED <<frameOverBudget, writeBufCap, writeBufDoubledOverBudget>>
                    ELSE
                        \* Fixed: dispatch_frame_wire_held compacts or returns SERIALIZATION_ERROR AND
                        \* BoundedFrameWriter::write() rejects any raw '\n'/'\r' byte!
                        /\ lastCode' = "OK"
                        /\ lastFrameBytes' = 3
                        /\ UNCHANGED <<frameOverBudget, writeBufCap, writeBufDoubledOverBudget, rawNewlineInjected>>
               ELSE IF tier = "fallback_with_id"
               THEN
                    /\ lastCode' = "RESPONSE_TOO_LARGE"
                    /\ lastFrameBytes' = 3
                    /\ UNCHANGED <<frameOverBudget, writeBufCap, writeBufDoubledOverBudget, rawNewlineInjected>>
               ELSE
                    \* Tier 3: even id-carrying fallback exceeded MAX_RESP (e.g. 128-byte escaped control-char id).
                    IF MODEL_MODE = "buggy-unbounded-fallback"
                    THEN
                        /\ lastCode' = "RESPONSE_TOO_LARGE"
                        /\ lastFrameBytes' = MAX_RESP + 2
                        /\ frameOverBudget' = TRUE
                        /\ UNCHANGED <<writeBufCap, writeBufDoubledOverBudget, rawNewlineInjected>>
                    ELSE
                        \* Fixed: 3rd-tier minimal empty-id RESPONSE_TOO_LARGE fits strictly <= MAX_RESP!
                        /\ lastCode' = "RESPONSE_TOO_LARGE"
                        /\ lastFrameBytes' = 2
                        /\ UNCHANGED <<frameOverBudget, writeBufCap, writeBufDoubledOverBudget, rawNewlineInjected>>
            /\ IF (serverState = "draining" /\ ~bufHasNl) \/ (tier = "fallback_minimal" /\ MODEL_MODE /= "buggy-unbounded-fallback")
               THEN
                    \* Drain done OR Tier-3 empty-id fallback closes connection cleanly (matching PHP REQUEST_REJECTION_CODES).
                    /\ connPhase' = "closed"
                    /\ heldPermits' = 0
               ELSE
                    /\ connPhase' = "read_wait"
                    /\ UNCHANGED heldPermits
    /\ UNCHANGED <<
        serverState, drainRem, lineLen, lineHasNl, bufHasNl,
        multibyteSplit, invalidUtf8InBound, preAuthRem,
        partialBytesLost, wrongOversizedError, drainExceededDeadline
        >>

\* Server drain_active_connections acquires all permits once connection exits.
CompleteServerDrain ==
    /\ step < MAX_STEPS
    /\ serverState = "draining"
    /\ heldPermits = 0
    /\ step' = step + 1
    /\ serverState' = "drained"
    /\ UNCHANGED <<
        heldPermits, drainRem, connPhase, lineLen, lineHasNl, bufHasNl,
        multibyteSplit, invalidUtf8InBound, lastCode, lastFrameBytes, writeBufCap,
        authenticated, preAuthRem,
        partialBytesLost, wrongOversizedError, frameOverBudget, writeBufDoubledOverBudget,
        drainExceededDeadline, rawNewlineInjected, validFirstRpcDropped
        >>

Done ==
    /\ (step = MAX_STEPS \/ (connPhase = "closed" /\ serverState \in {"running", "drained"}) \/ (serverState = "draining" /\ drainRem = 0))
    /\ UNCHANGED vars

Next ==
    \/ ReadPartialChunk(FALSE)
    \/ ReadPartialChunk(TRUE)
    \/ ReadFrameComplete("normal")
    \/ ReadFrameComplete("oversized_multibyte")
    \/ ReadFrameComplete("invalid_utf8")
    \/ ShutdownDuringSelect
    \/ CheckFrameAndRoute
    \/ SlowDispatchTicksPreAuth
    \/ ShutdownDuringDispatch
    \/ DispatchTickDuringDrain
    \/ DispatchComplete
    \/ EncodeAndFlush("fits")
    \/ EncodeAndFlush("raw_with_crlf")
    \/ EncodeAndFlush("fallback_with_id")
    \/ EncodeAndFlush("fallback_minimal")
    \/ CompleteServerDrain
    \/ Done

Spec == Init /\ [][Next]_vars

\* ---- Safety Invariants ----

NoPartialFrameBytesLost == ~partialBytesLost

OversizedMultibyteEmitsFrameTooLarge == ~wrongOversizedError

EmittedFrameWithinBudget ==
    /\ ~frameOverBudget
    /\ lastFrameBytes <= MAX_RESP

NoRawNewlineInEmittedFrame == ~rawNewlineInjected

ValidFirstAuthRpcNeverDroppedByPreAuth == ~validFirstRpcDropped

WriteBufCapacityBounded ==
    /\ ~writeBufDoubledOverBudget
    /\ writeBufCap <= MAX_RESP

DrainCompletesWithinDeadline ==
    /\ ~drainExceededDeadline
    /\ (serverState = "drained") => (heldPermits = 0 /\ connPhase = "closed")

PermitMatchesConnectionLiveness ==
    (connPhase = "closed") <=> (heldPermits = 0)

=============================================================================
