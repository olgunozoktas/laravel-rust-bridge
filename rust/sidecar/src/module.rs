//! Plugin trait implemented by every out-of-process Rust module registered in the sidecar.

use std::fmt;
use std::future::Future;
use std::pin::Pin;

use serde_json::Value;

use crate::protocol::RpcError;

/// Boxed async result returned by a [`SidecarModule`].
pub type ModuleFuture<'a> = Pin<Box<dyn Future<Output = Result<Value, RpcError>> + Send + 'a>>;

/// Boxed async result of [`SidecarModule::handle_held`]: the result, and what to keep until the reply is written.
pub type HeldModuleFuture<'a> =
    Pin<Box<dyn Future<Output = (Result<Value, RpcError>, Option<ReplyHold>)> + Send + 'a>>;

/// A value that the server keeps alive until it has written the reply of one call, then drops.
///
/// A module uses it for a resource that the reply still uses, for example a memory budget reservation for the bytes
/// in the reply (RAII guard: its `Drop` gives the resource back).
pub struct ReplyHold(#[allow(dead_code)] Box<dyn Send + Sync>);

impl ReplyHold {
    /// Wraps `value`; the server drops it after the write.
    pub fn new<T: Send + Sync + 'static>(value: T) -> Self {
        Self(Box::new(value))
    }
}

impl fmt::Debug for ReplyHold {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("ReplyHold")
    }
}

/// Contract for registering a new Rust crate inside the shared Tokio sidecar daemon.
pub trait SidecarModule: Send + Sync {
    /// Unique RPC module identifier (for example `"laravel-http"`).
    fn name(&self) -> &'static str;

    /// List of action names exposed under this module (advertised by `system.health`).
    fn actions(&self) -> &'static [&'static str];

    /// Handles one validated RPC action and returns a JSON-serializable result or [`RpcError`].
    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a>;

    /// Handles one action like [`Self::handle`], and also returns a [`ReplyHold`] that the server keeps until the
    /// reply is written. The server calls this method. The default calls `handle` and holds nothing.
    fn handle_held<'a>(&'a self, action: &'a str, payload: Value) -> HeldModuleFuture<'a> {
        Box::pin(async move { (self.handle(action, payload).await, None) })
    }
}
