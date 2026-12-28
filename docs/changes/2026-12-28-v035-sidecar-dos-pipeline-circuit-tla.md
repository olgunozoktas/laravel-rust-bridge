# 2026-12-28 — v0.3.5: Sidecar Write-Timeout & Unauth ID Cap, Wall-Clock Pipelined Deadline, Half-Open Probe Gate, Module Memoization & TLA+ Verification

- **Sidecar Connection-Pool DoS Hardening (`rust/sidecar/src/server/connection.rs`, `protocol.rs`):**
  - Wrapped `write_response()` in `tokio::time::timeout(idle_timeout, ...)` so stalled TCP readers cannot pin semaphore permits indefinitely.
  - Added `MAX_REQUEST_ID_BYTES = 128` (`INVALID_REQUEST_ID`) and suppressed reflecting `id > 128 B` on `UNAUTHORIZED` while preserving short Protocol v1 ID correlation.
  - Coalesced response flushes when `reader.buffer()` still holds pipelined frames (`flush_now = is_unauthorized || reader.buffer().is_empty()`).
- **PHP Transport & Manager Hardening (`src/Sidecar/PipelinedExchange.php`, `src/Support/CircuitBreakerTransport.php`, `src/Data/SidecarEndpointConfig.php`, `src/BridgeManager.php`):**
  - Added monotonic `hrtime(true)` total wall-clock deadline to `PipelinedExchange::run()` stopping slow-drip DoS peers within budget.
  - Added single half-open probe gate (`$halfOpenProbeInFlight`) + `$this->inner->disconnect()` on transport failure in `CircuitBreakerTransport`.
  - Added `#[\SensitiveParameter]` to `SidecarEndpointConfig::$authToken`.
  - Memoized resolved module instances in `BridgeManager::module()` with automatic invalidation on `registerModule()`, `registerSidecar()`, and `overrideDetector()`.
- **Formal Verification (`docs/formal/SidecarPipeline.tla`):**
  - Exhaustively verified `BoundedWallClockDeadline`, `SingleHalfOpenProbe`, `NoUnauthIdReflection`, and `WriteTimeoutBounded` via TLC (`fixed.cfg` exit `0`, 4/4 `buggy-*.cfg` exit `12`) and `antt verify src/` (exit `0`).
