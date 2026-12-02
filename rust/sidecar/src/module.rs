//! Plugin trait implemented by every out-of-process Rust module registered in the sidecar.

use std::future::Future;
use std::pin::Pin;

use serde_json::Value;

use crate::protocol::RpcError;

/// Boxed async result returned by a [`SidecarModule`].
pub type ModuleFuture<'a> = Pin<Box<dyn Future<Output = Result<Value, RpcError>> + Send + 'a>>;

/// Contract for registering a new Rust crate inside the shared Tokio sidecar daemon.
pub trait SidecarModule: Send + Sync {
    /// Unique RPC module identifier (for example `"laravel-http"`).
    fn name(&self) -> &'static str;

    /// List of action names exposed under this module (advertised by `system.health`).
    fn actions(&self) -> &'static [&'static str];

    /// Handles one validated RPC action and returns a JSON-serializable result or [`RpcError`].
    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a>;
}
