//! Reusable Tokio sidecar RPC library for Laravel Rust Bridge plugins.
//!
//! Third-party Rust crates can depend on `laravel-rust-bridge-sidecar` as a library, implement
//! [`SidecarModule`], register it into [`ModuleRegistry`], and call [`serve_with_config`] to run
//! a standalone hardened sidecar daemon compatible with Laravel's `RustBridge::registerSidecar()`.

pub mod auth;
pub mod module;
pub mod modules;
pub mod protocol;
pub mod server;

pub use auth::{AuthGuard, constant_time_eq};
pub use module::{ModuleFuture, SidecarModule};
pub use protocol::{ModuleRegistry, PROTOCOL_VERSION, RpcError, RpcRequest, RpcResponse};
#[cfg(unix)]
pub use server::serve_unix;
pub use server::{
    MAX_LINE_BYTES, ServerConfig, serve_tcp, serve_with_config, validate_tcp_bind_policy,
};
