//! Reusable hardened Tokio NDJSON RPC v1 sidecar runtime library for Laravel Rust Bridge plugins.
//!
//! Any standalone Rust extension or third-party package can depend on `laravel-rust-bridge-sidecar`,
//! implement [`SidecarModule`], register it into [`ModuleRegistry`], and call [`serve_with_config`]
//! to run a secure sidecar daemon compatible with `olgunozoktas/laravel-rust-bridge`.

pub mod auth;
pub mod cli;
pub mod module;
pub mod protocol;
pub mod server;

pub use auth::{AuthGuard, constant_time_eq};
pub use cli::{COMMON_USAGE, CommonOptions, DEFAULT_WORKER_THREADS};
pub use module::{
    HeldModuleFuture, HeldRawModuleFuture, ModuleFuture, RawModuleFuture, ReplyHold, SidecarModule,
};
pub use protocol::{ModuleRegistry, PROTOCOL_VERSION, RpcError, RpcRequest, RpcResponse};
#[cfg(unix)]
pub use server::serve_unix;
pub use server::{
    DEFAULT_MAX_RESPONSE_BYTES, MAX_ALLOWED_RESPONSE_BYTES, MAX_CONNECTIONS, MAX_LINE_BYTES,
    MIN_MAX_RESPONSE_BYTES, ServerConfig, bounded_frame_remaining_capacity,
    effective_max_connections, effective_max_response_bytes, effective_write_timeout_ms,
    next_write_buf_capacity, serve_tcp, serve_with_config, validate_tcp_bind_policy,
};
