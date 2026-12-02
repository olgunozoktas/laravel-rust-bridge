# Laravel Rust Bridge — Documentation

> If any guide here disagrees with [AGENTS.md](../AGENTS.md), `AGENTS.md` is authoritative.

Welcome to the documentation for **`olgunozoktas/laravel-rust-bridge`** — a pure Laravel `11 / 12 / 13` + PHP `8.2–8.6` bridge for connecting independent Rust native extensions (`ext-php-rs`) and long-lived Tokio sidecar daemons.

- **Project Website (GitHub Pages):** [olgunozoktas.github.io/laravel-rust-bridge](https://olgunozoktas.github.io/laravel-rust-bridge/) (`docs/index.html`)

---

## Start Here

| Guide | What You Will Learn |
| --- | --- |
| **[`ext-php-rs` vs Tokio Sidecar](ext-php-rs-vs-sidecar.md)** | Understand the differences between native extensions and sidecar modules, compare latency/memory/isolation, and choose the right transport for your crate. |
| **[Building & Installing Extensions and Sidecars](building-the-extension.md)** | Compile the Rust binaries on Linux (PHP 8.4 primary target) and macOS, enable `.so`/`.dylib` modules, and supervise sidecar daemons. |
| **[Laravel 13 Example Application](../examples/laravel-app/README.md)** | Run a full Laravel 13 app that wires all three standalone extensions (`image-variants`, `laravel-http`, `async-fanout`) via DI and Horizon jobs. |

---

## Build Your Own Rust Extension

| Guide | What You Will Learn |
| --- | --- |
| **[Building a Third-Party Package (No Fork Needed)](building-a-third-party-package.md)** | Ship an independent Composer package + Rust extension or sidecar that registers cleanly with `RustBridge::registerNativeModule()` or `RustBridge::registerSidecarModule()`. |
| **[Integrating a Crate Inside This Workspace](adding-a-crate.md)** | Add a new standalone example crate under `examples/` inside this monorepo. |
| **[Sidecar NDJSON RPC Wire Protocol v1](protocol-v1.md)** | Wire framing, `system.health`, authentication, and error codes for custom sidecar daemons. |
| **[AI Agent Skill (`laravel-rust-bridge`)](../.claude/skills/laravel-rust-bridge/SKILL.md)** | Use the bundled agent skill to design, optimize, secure, and register new `ext-php-rs` or Tokio sidecar extensions automatically. |

---

## Standalone Reference Extensions (`examples/`)

| Example | Execution Model | README |
| --- | --- | --- |
| `examples/image-variants` | In-process `ext-php-rs` + PHP GD fallback | [examples/image-variants/README.md](../examples/image-variants/README.md) |
| `examples/laravel-http` | Standalone Tokio sidecar (`laravel-rust =0.1.4`) | [examples/laravel-http/README.md](../examples/laravel-http/README.md) |
| `examples/async-fanout` | Standalone Tokio sidecar (100k concurrent tasks) | [examples/async-fanout/README.md](../examples/async-fanout/README.md) |
| `examples/laravel-app` | Real Laravel 13 application integrating all three | [examples/laravel-app/README.md](../examples/laravel-app/README.md) |

---

## Architecture, Security & Benchmarks

| Document | Topic |
| --- | --- |
| **[Architecture, Design Patterns & Security](architecture-and-security.md)** | SOLID plugin design, zero-copy/pool optimizations, panic guards, decompression-bomb caps, anti-DNS-rebinding SSRF, constant-time auth, and circuit breaking. |
| **[Benchmark Report](benchmarks.md)** | Three-tier WebP benchmarks (PHP GD vs PHP→Rust vs Direct Rust), 100k async fan-out vs PHP 8.4 Fibers, and 200-request HTTP vs `curl_multi`. |
| **[ADR 0001: Dual Transport & `laravel-rust`](adr/0001-dual-transport-and-laravel-rust-integration.md)** | Why the bridge supports both `ext-php-rs` and Tokio sidecars, and why `laravel-rust =0.1.4` runs in a sidecar. |
| **[Laravel Rust Ecosystem Audit](laravel-rust-ecosystem-audit.md)** | Verified public APIs, features, and MSRV findings across official `laravel-rust` crates. |
