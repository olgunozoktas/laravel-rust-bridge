# Sidecar checks the auth token on the frame envelope before it parses the payload

Date: 2026-12-06 02:22 +0200. Agent: claude.

- **What changed:** `ModuleRegistry::dispatch_frame(&str)` in `rust/sidecar/src/protocol.rs` reads a private
  `RequestEnvelope` first: `id`, `module`, `action` and `auth_token`, with the payload kept as
  `serde_json::value::RawValue` (the workspace `serde_json` has the `raw_value` feature). A wrong or missing token
  gets `UNAUTHORIZED` before the payload becomes a `serde_json::Value`. With the right token the payload is parsed
  and the request runs as before. `rust/sidecar/src/server/connection.rs` calls `dispatch_frame`. The public
  `RpcRequest` and `ModuleRegistry::dispatch` do not change. Closes audit item v-09. Measured 2026-12-06 (six
  4 MB frames with a wrong token): peak RSS 710 MB before, 18.5 MB after. Round trip and sidecar CPU per call did not
  change (10.1 us TCP, 8.1 us Unix).
- **The command:** `cargo test --release -p laravel-rust-bridge-sidecar --lib -- protocol:: server::`
- **When to run it:** after a change to frame decoding, the envelope fields or the token check.
- **What it must never do:** parse the payload into a JSON tree before the token check, or drop the request id
  from an `UNAUTHORIZED` reply.
