//! Plugin trait implemented by every out-of-process Rust module registered in the sidecar.

use std::fmt;
use std::future::Future;
use std::pin::Pin;

use serde_json::Value;
use serde_json::value::RawValue;

use crate::protocol::RpcError;

/// Boxed async result returned by a [`SidecarModule`].
pub type ModuleFuture<'a> = Pin<Box<dyn Future<Output = Result<Value, RpcError>> + Send + 'a>>;

/// Boxed async result of [`SidecarModule::handle_held`]: the result, and what to keep until the reply is written.
pub type HeldModuleFuture<'a> =
    Pin<Box<dyn Future<Output = (Result<Value, RpcError>, Option<ReplyHold>)> + Send + 'a>>;

/// Boxed async result of [`SidecarModule::handle_raw`]: a pre-serialized raw JSON result or [`RpcError`].
pub type RawModuleFuture<'a> =
    Pin<Box<dyn Future<Output = Result<Box<RawValue>, RpcError>> + Send + 'a>>;

/// Boxed async result of [`SidecarModule::handle_raw_held`]: a raw JSON result plus an optional [`ReplyHold`].
pub type HeldRawModuleFuture<'a> =
    Pin<Box<dyn Future<Output = (Result<Box<RawValue>, RpcError>, Option<ReplyHold>)> + Send + 'a>>;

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

    /// Opt-in zero-DOM fast path: accepts the raw JSON payload slice and returns pre-serialized JSON,
    /// avoiding intermediate `serde_json::Value` DOM copies on large payloads/responses.
    ///
    /// Defaults to deserializing `payload` into `serde_json::Value`, delegating to [`Self::handle_held`],
    /// and serializing the result into `Box<RawValue>` for full backwards compatibility.
    fn handle_raw<'a>(&'a self, action: &'a str, payload: &'a RawValue) -> RawModuleFuture<'a> {
        Box::pin(async move {
            let value: Value = serde_json::from_str(payload.get()).map_err(|error| RpcError {
                code: "MALFORMED_JSON".to_owned(),
                message: format!("invalid JSON payload: {error}"),
            })?;
            let (result, _hold) = self.handle_held(action, value).await;
            let val = result?;
            serde_json::value::to_raw_value(&val).map_err(|error| RpcError {
                code: "SERIALIZATION_ERROR".to_owned(),
                message: format!("failed to serialize module result: {error}"),
            })
        })
    }

    /// Server-side raw-JSON dispatch hook with optional [`ReplyHold`].
    ///
    /// Returns `None` by default so existing `Value`-based modules keep their exact `handle_held` dispatch
    /// semantics. Modules that implement [`Self::handle_raw`] can override this to return `Some(...)` and
    /// run zero-DOM framing directly on the connection hot path.
    fn handle_raw_held<'a>(
        &'a self,
        _action: &'a str,
        _payload: &'a RawValue,
    ) -> Option<HeldRawModuleFuture<'a>> {
        None
    }
}
