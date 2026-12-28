--------------------------- MODULE UnixSocketBind ---------------------------
(*
 * Coupled TLA+ safety specification for two concurrent Rust sidecar processes racing
 * Unix domain socket lifecycle:
 *   open(<socket>.lock, O_NOFOLLOW | O_CLOEXEC) -> verify regular+uid -> fchmod(fd, 0600)
 *   -> flock(LOCK_EX | LOCK_NB) -> clear_stale_socket (probe + inode check + unlink)
 *   -> bind(umask 0177, verify mode 0600 without path chmod TOCTOU) -> drop(lock)
 *   -> serving -> shutdown -> drain -> SocketFileGuard::drop (inode-checked unlink).
 *
 * Verified with TLC under `MAX_STEPS = 12`:
 * - `unix-bind-fixed.cfg`: 0 invariant violations across all 2-server + attacker interleavings.
 * - `unix-bind-buggy-*.cfg`: each intentionally triggers its matching invariant violation.
 *)
EXTENDS Naturals

CONSTANTS
    MAX_STEPS,
    MODEL_MODE

Servers == {1, 2}

VARIABLES
    step,
    \* Per-server lifecycle phase:
    \* "init" | "lock_opened" | "locked" | "probed_stale" | "bound" | "serving" | "draining" | "stopped" | "failed"
    pc,
    \* Which server currently holds advisory flock (0 = none, 1 or 2)
    lockHolder,
    \* Whether <socket>.lock path on disk is a regular file or an attacker symlink: "regular" | "symlink"
    lockPathKind,
    \* Socket path state on filesystem: "absent" | "stale_sock" | "live_sock" | "symlink"
    sockPathKind,
    \* Monotonic inode number currently at socket path (0 when absent)
    sockPathIno,
    \* Next inode counter
    nextIno,
    \* Each server's recorded (dev, ino) for SocketFileGuard (0 when none)
    guardIno,
    \* Each server's active listener inode (0 when not listening)
    liveIno,
    \* Whether bound socket permissions are strictly 0600 (vs momentarily permissive needing path chmod)
    sockModePermissive,
    \* Safety violation latches
    symlinkLockFollowed,
    pathChmodToctouHit,
    liveSocketUnlinked

vars == <<
    step, pc, lockHolder, lockPathKind, sockPathKind, sockPathIno,
    nextIno, guardIno, liveIno, sockModePermissive,
    symlinkLockFollowed, pathChmodToctouHit, liveSocketUnlinked
>>

TypeOK ==
    /\ step \in 0..MAX_STEPS
    /\ pc \in [Servers -> {"init", "lock_opened", "locked", "probed_stale", "bound", "serving", "draining", "stopped", "failed"}]
    /\ lockHolder \in {0, 1, 2}
    /\ lockPathKind \in {"regular", "symlink"}
    /\ sockPathKind \in {"absent", "stale_sock", "live_sock", "symlink"}
    /\ sockPathIno \in 0..6
    /\ nextIno \in 2..6
    /\ guardIno \in [Servers -> 0..6]
    /\ liveIno \in [Servers -> 0..6]
    /\ sockModePermissive \in BOOLEAN
    /\ symlinkLockFollowed \in BOOLEAN
    /\ pathChmodToctouHit \in BOOLEAN
    /\ liveSocketUnlinked \in BOOLEAN

Init ==
    /\ step = 0
    /\ pc = [s \in Servers |-> "init"]
    /\ lockHolder = 0
    /\ lockPathKind = "regular"
    \* Start with a stale socket left behind by an earlier SIGKILL crash (inode 1).
    /\ sockPathKind = "stale_sock"
    /\ sockPathIno = 1
    /\ nextIno = 2
    /\ guardIno = [s \in Servers |-> 0]
    /\ liveIno = [s \in Servers |-> 0]
    /\ sockModePermissive = FALSE
    /\ symlinkLockFollowed = FALSE
    /\ pathChmodToctouHit = FALSE
    /\ liveSocketUnlinked = FALSE

\* Attacker plants a symlink at `<socket>.lock` before a server opens it.
AttackerPlantLockSymlink ==
    /\ step < MAX_STEPS
    /\ lockHolder = 0
    /\ lockPathKind = "regular"
    /\ step' = step + 1
    /\ lockPathKind' = "symlink"
    /\ UNCHANGED <<
        pc, lockHolder, sockPathKind, sockPathIno, nextIno, guardIno,
        liveIno, sockModePermissive, symlinkLockFollowed, pathChmodToctouHit,
        liveSocketUnlinked
        >>

\* Step 1: open(<socket>.lock, O_NOFOLLOW | O_CLOEXEC) + is_file() + uid + fchmod(fd, 0600).
OpenLock(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "init"
    /\ step' = step + 1
    /\ IF lockPathKind = "symlink"
       THEN IF MODEL_MODE = "buggy-no-nofollow"
            THEN
                \* Buggy: opened symlink target without O_NOFOLLOW!
                /\ pc' = [pc EXCEPT ![s] = "lock_opened"]
                /\ symlinkLockFollowed' = TRUE
            ELSE
                \* Fixed: O_NOFOLLOW fails closed with ELOOP.
                /\ pc' = [pc EXCEPT ![s] = "failed"]
                /\ UNCHANGED symlinkLockFollowed
       ELSE
            /\ pc' = [pc EXCEPT ![s] = "lock_opened"]
            /\ UNCHANGED symlinkLockFollowed
    /\ UNCHANGED <<
        lockHolder, lockPathKind, sockPathKind, sockPathIno, nextIno,
        guardIno, liveIno, sockModePermissive, pathChmodToctouHit, liveSocketUnlinked
        >>

\* Step 2: acquire advisory flock(LOCK_EX | LOCK_NB).
AcquireFlock(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "lock_opened"
    /\ step' = step + 1
    /\ IF MODEL_MODE = "buggy-no-flock"
       THEN
            \* Buggy: skips flock serialization; both servers race stale probe & bind!
            /\ pc' = [pc EXCEPT ![s] = "locked"]
            /\ UNCHANGED lockHolder
       ELSE IF lockHolder = 0
       THEN
            /\ lockHolder' = s
            /\ pc' = [pc EXCEPT ![s] = "locked"]
       ELSE
            \* Another process holds flock -> AddrInUse.
            /\ pc' = [pc EXCEPT ![s] = "failed"]
            /\ UNCHANGED lockHolder
    /\ UNCHANGED <<
        lockPathKind, sockPathKind, sockPathIno, nextIno, guardIno,
        liveIno, sockModePermissive, symlinkLockFollowed, pathChmodToctouHit,
        liveSocketUnlinked
        >>

\* Step 3a: clear_stale_socket probes path; if stale (ECONNREFUSED), record stale probe.
ProbeStaleSocket(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "locked"
    /\ step' = step + 1
    /\ IF sockPathKind = "absent"
       THEN /\ pc' = [pc EXCEPT ![s] = "probed_stale"]
            /\ UNCHANGED <<sockPathKind, sockPathIno>>
       ELSE IF sockPathKind = "stale_sock"
       THEN /\ pc' = [pc EXCEPT ![s] = "probed_stale"]
            /\ UNCHANGED <<sockPathKind, sockPathIno>>
       ELSE
            \* Live socket or non-socket -> fail closed, release lock if held.
            /\ pc' = [pc EXCEPT ![s] = "failed"]
            /\ UNCHANGED <<sockPathKind, sockPathIno>>
    /\ lockHolder' = IF (sockPathKind \in {"live_sock", "symlink"} /\ lockHolder = s) THEN 0 ELSE lockHolder
    /\ UNCHANGED <<
        lockPathKind, nextIno, guardIno, liveIno, sockModePermissive,
        symlinkLockFollowed, pathChmodToctouHit, liveSocketUnlinked
        >>

\* Step 3b: clear_stale_socket unlinks stale socket and binds fresh 0600 socket with new inode.
UnlinkStaleAndBind(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "probed_stale"
    /\ nextIno <= 5
    /\ step' = step + 1
    /\ IF sockPathKind = "live_sock"
       THEN
            \* Under buggy-no-flock, a racing server unlinks the other server's live socket!
            /\ liveSocketUnlinked' = TRUE
            /\ sockPathKind' = "live_sock"
            /\ sockPathIno' = nextIno
            /\ nextIno' = nextIno + 1
            /\ guardIno' = [guardIno EXCEPT ![s] = nextIno]
            /\ liveIno' = [liveIno EXCEPT ![s] = nextIno]
            /\ pc' = [pc EXCEPT ![s] = "bound"]
            /\ UNCHANGED sockModePermissive
       ELSE
            /\ sockPathKind' = "live_sock"
            /\ sockPathIno' = nextIno
            /\ nextIno' = nextIno + 1
            /\ guardIno' = [guardIno EXCEPT ![s] = nextIno]
            /\ liveIno' = [liveIno EXCEPT ![s] = nextIno]
            /\ pc' = [pc EXCEPT ![s] = "bound"]
            /\ sockModePermissive' = (MODEL_MODE = "buggy-path-chmod")
            /\ UNCHANGED liveSocketUnlinked
    /\ UNCHANGED <<lockHolder, lockPathKind, symlinkLockFollowed, pathChmodToctouHit>>

\* Step 4: verify mode 0600 (fail closed vs buggy path chmod TOCTOU), then drop flock and enter serving.
VerifyModeAndDropLock(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "bound"
    /\ step' = step + 1
    /\ IF sockModePermissive
       THEN
            \* Buggy path-based chmod(2) after bind() is vulnerable to symlink swap TOCTOU!
            /\ pathChmodToctouHit' = TRUE
            /\ sockModePermissive' = FALSE
            /\ pc' = [pc EXCEPT ![s] = "serving"]
            /\ lockHolder' = IF lockHolder = s THEN 0 ELSE lockHolder
       ELSE
            /\ pc' = [pc EXCEPT ![s] = "serving"]
            /\ lockHolder' = IF lockHolder = s THEN 0 ELSE lockHolder
            /\ UNCHANGED <<sockModePermissive, pathChmodToctouHit>>
    /\ UNCHANGED <<
        lockPathKind, sockPathKind, sockPathIno, nextIno, guardIno,
        liveIno, symlinkLockFollowed, liveSocketUnlinked
        >>

\* Step 5: SIGTERM initiates shutdown -> drop listener -> drain active connections.
BeginShutdownAndDrain(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "serving"
    /\ step' = step + 1
    /\ pc' = [pc EXCEPT ![s] = "draining"]
    \* Listener dropped while SocketFileGuard still alive during drain.
    /\ liveIno' = [liveIno EXCEPT ![s] = 0]
    /\ sockPathKind' = IF sockPathIno = guardIno[s] THEN "stale_sock" ELSE sockPathKind
    /\ UNCHANGED <<
        lockHolder, lockPathKind, sockPathIno, nextIno, guardIno,
        sockModePermissive, symlinkLockFollowed, pathChmodToctouHit, liveSocketUnlinked
        >>

\* Step 6: drain finishes and SocketFileGuard::drop runs.
\* Note: during drain, a restarted server 2 may ALREADY have acquired flock, unlinked the stale socket,
\* and bound a brand new live socket at `path` with a newer inode!
DropSocketFileGuard(s) ==
    /\ step < MAX_STEPS
    /\ pc[s] = "draining"
    /\ step' = step + 1
    /\ pc' = [pc EXCEPT ![s] = "stopped"]
    /\ IF MODEL_MODE = "buggy-no-inode-guard"
       THEN
            \* Buggy: unlinks path unconditionally even if another server bound a newer live inode!
            /\ liveSocketUnlinked' = (sockPathKind = "live_sock" /\ sockPathIno /= guardIno[s])
            /\ sockPathKind' = "absent"
            /\ sockPathIno' = 0
            /\ guardIno' = [guardIno EXCEPT ![s] = 0]
       ELSE IF sockPathIno = guardIno[s] /\ guardIno[s] /= 0
       THEN
            \* Fixed: unlinks ONLY when (st_dev, st_ino) still matches guardIno[s].
            /\ sockPathKind' = "absent"
            /\ sockPathIno' = 0
            /\ guardIno' = [guardIno EXCEPT ![s] = 0]
            /\ UNCHANGED liveSocketUnlinked
       ELSE
            \* Path already replaced by a newer server's socket: leave it untouched!
            /\ guardIno' = [guardIno EXCEPT ![s] = 0]
            /\ UNCHANGED <<sockPathKind, sockPathIno, liveSocketUnlinked>>
    /\ UNCHANGED <<
        lockHolder, lockPathKind, nextIno, liveIno, sockModePermissive,
        symlinkLockFollowed, pathChmodToctouHit
        >>

Done ==
    /\ (step = MAX_STEPS \/ \A s \in Servers : pc[s] \in {"stopped", "failed"})
    /\ UNCHANGED vars

Next ==
    \/ AttackerPlantLockSymlink
    \/ \E s \in Servers :
        \/ OpenLock(s)
        \/ AcquireFlock(s)
        \/ ProbeStaleSocket(s)
        \/ UnlinkStaleAndBind(s)
        \/ VerifyModeAndDropLock(s)
        \/ BeginShutdownAndDrain(s)
        \/ DropSocketFileGuard(s)
    \/ Done

Spec == Init /\ [][Next]_vars

\* ---- Safety Invariants ----

NoSymlinkLockFollowed == ~symlinkLockFollowed

NoPathChmodToctou == ~pathChmodToctouHit

NoLiveSocketUnlinked == ~liveSocketUnlinked

SingleActiveListener ==
    ~(liveIno[1] /= 0 /\ liveIno[2] /= 0)

=============================================================================
