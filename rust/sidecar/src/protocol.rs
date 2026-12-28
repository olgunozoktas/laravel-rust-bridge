//! Shared NDJSON RPC framing, authentication enforcement, and dynamic plugin registry.

use std::borrow::Cow;
use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use serde::{Deserialize, Serialize};
use serde_json::value::RawValue;
use serde_json::{Value, json};

use crate::auth::AuthGuard;
use crate::module::{ReplyHold, SidecarModule};

/// Protocol contract version verified by PHP's `SidecarTransport`.
pub const PROTOCOL_VERSION: u32 = 1;

/// Maximum accepted byte length for an RPC request `id`, preventing oversized unauthenticated reflection.
pub const MAX_REQUEST_ID_BYTES: usize = 128;

/// Clamps an observed request ID length to `MAX_REQUEST_ID_BYTES` (formally verified by AnTT).
///
/// @antt ensures: result <= 128 && result <= len
#[must_use]
pub const fn clamp_request_id_len(len: usize) -> usize {
    if len > 128 { 128 } else { len }
}

/// Incoming NDJSON request frame from PHP.
///
/// Implements a manual [`fmt::Debug`] so `auth_token` is always redacted as `[REDACTED]`.
#[derive(Deserialize)]
pub struct RpcRequest {
    pub id: String,
    pub module: String,
    pub action: String,
    #[serde(default)]
    pub auth_token: Option<String>,
    #[serde(default)]
    pub payload: Value,
}

impl fmt::Debug for RpcRequest {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("RpcRequest")
            .field("id", &self.id)
            .field("module", &self.module)
            .field("action", &self.action)
            .field(
                "auth_token",
                &self.auth_token.as_ref().map(|_| "[REDACTED]"),
            )
            .field("payload", &self.payload)
            .finish()
    }
}

/// The envelope of a frame: every field of [`RpcRequest`], with borrowed strings and unparsed JSON payload.
///
/// The server reads this first, so a frame with a wrong token builds no JSON tree from its payload and
/// avoids heap allocations for unescaped envelope strings. `RawValue` checks payload JSON syntax in place.
#[derive(Deserialize)]
struct RequestEnvelope<'a> {
    #[serde(borrow)]
    id: Cow<'a, str>,
    #[serde(borrow)]
    module: Cow<'a, str>,
    #[serde(borrow)]
    action: Cow<'a, str>,
    #[serde(default, borrow)]
    auth_token: Option<Cow<'a, str>>,
    #[serde(default, borrow)]
    payload: Option<&'a RawValue>,
}

/// Outgoing NDJSON response frame returned to PHP.
#[derive(Debug, Serialize)]
pub struct RpcResponse {
    pub id: String,
    pub ok: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub result: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub error: Option<RpcError>,
}

/// Structured error returned inside an [`RpcResponse`].
#[derive(Debug, Serialize)]
pub struct RpcError {
    pub code: String,
    pub message: String,
}

impl RpcResponse {
    #[must_use]
    pub fn ok(id: String, result: Value) -> Self {
        Self {
            id,
            ok: true,
            result: Some(result),
            error: None,
        }
    }

    #[must_use]
    pub fn err(id: String, code: impl Into<String>, message: impl Into<String>) -> Self {
        Self {
            id,
            ok: false,
            result: None,
            error: Some(RpcError {
                code: code.into(),
                message: message.into(),
            }),
        }
    }
}

/// Dynamic plugin registry holding all registered [`SidecarModule`] instances.
pub struct ModuleRegistry {
    modules: BTreeMap<&'static str, Arc<dyn SidecarModule>>,
    auth: AuthGuard,
    security_summary: Value,
}

impl ModuleRegistry {
    #[must_use]
    pub fn new(auth: AuthGuard, security_summary: Value) -> Self {
        Self {
            modules: BTreeMap::new(),
            auth,
            security_summary,
        }
    }

    /// Registers a [`SidecarModule`] under its declared name.
    pub fn register<M: SidecarModule + 'static>(mut self, module: M) -> Self {
        self.modules.insert(module.name(), Arc::new(module));
        self
    }

    /// Returns `true` when shared-secret authentication is active.
    #[must_use]
    pub fn is_auth_enabled(&self) -> bool {
        self.auth.is_enabled()
    }

    /// Authenticates and dispatches a decoded RPC request to the matching registered module.
    pub async fn dispatch(&self, request: RpcRequest) -> RpcResponse {
        if !self.auth.verify(request.auth_token.as_deref()) {
            return unauthorized(&request.id);
        }
        if request.id.len() > MAX_REQUEST_ID_BYTES {
            return invalid_request_id();
        }

        self.route(
            request.id,
            &request.module,
            &request.action,
            request.payload,
        )
        .await
        .0
    }

    /// Decodes one NDJSON frame, checks its token, and dispatches it.
    ///
    /// The token check runs on the envelope, before the payload becomes a `serde_json::Value`: a peer without the
    /// token cannot make the sidecar build a large JSON tree.
    ///
    /// # Errors
    ///
    /// Returns the JSON error when the frame is not a valid request envelope.
    pub async fn dispatch_frame(&self, frame: &str) -> Result<RpcResponse, serde_json::Error> {
        Ok(self.dispatch_frame_held(frame).await?.0)
    }

    /// Like [`Self::dispatch_frame`], and also returns the module's [`ReplyHold`]: the caller drops it after it has
    /// written the response.
    pub(crate) async fn dispatch_frame_held(
        &self,
        frame: &str,
    ) -> Result<(RpcResponse, Option<ReplyHold>), serde_json::Error> {
        let envelope: RequestEnvelope<'_> = serde_json::from_str(frame)?;

        if !self.auth.verify(envelope.auth_token.as_deref()) {
            return Ok((unauthorized(envelope.id.as_ref()), None));
        }
        if envelope.id.len() > MAX_REQUEST_ID_BYTES {
            return Ok((invalid_request_id(), None));
        }

        let payload = match envelope.payload {
            Some(raw) => serde_json::from_str(raw.get())?,
            None => Value::Null,
        };

        Ok(self
            .route(
                envelope.id.into_owned(),
                envelope.module.as_ref(),
                envelope.action.as_ref(),
                payload,
            )
            .await)
    }

    /// Runs an authenticated request: the built-in health action, or the registered module.
    async fn route(
        &self,
        id: String,
        module_name: &str,
        action: &str,
        payload: Value,
    ) -> (RpcResponse, Option<ReplyHold>) {
        if module_name == "system" && action == "health" {
            let module_names: Vec<&str> = self.modules.keys().copied().collect();
            let actions: BTreeMap<&str, &[&str]> = self
                .modules
                .iter()
                .map(|(&name, module)| (name, module.actions()))
                .collect();

            let health = RpcResponse::ok(
                id,
                json!({
                    "status": "ok",
                    "protocol_version": PROTOCOL_VERSION,
                    "sidecar_version": env!("CARGO_PKG_VERSION"),
                    "auth_enabled": self.auth.is_enabled(),
                    "modules": module_names,
                    "actions": actions,
                    "security": self.security_summary,
                }),
            );
            return (health, None);
        }

        let Some(module) = self.modules.get(module_name) else {
            let unknown = RpcResponse::err(
                id,
                "UNKNOWN_MODULE",
                format!("unsupported module `{module_name}`"),
            );
            return (unknown, None);
        };

        let (result, hold) = module.handle_held(action, payload).await;
        let response = match result {
            Ok(value) => RpcResponse::ok(id, value),
            Err(error) => RpcResponse::err(id, error.code, error.message),
        };
        (response, hold)
    }
}

fn unauthorized(id: &str) -> RpcResponse {
    let safe_id = if id.len() == clamp_request_id_len(id.len()) {
        id.to_owned()
    } else {
        String::new()
    };
    RpcResponse::err(
        safe_id,
        "UNAUTHORIZED",
        "missing or invalid sidecar auth token",
    )
}

fn invalid_request_id() -> RpcResponse {
    RpcResponse::err(
        String::new(),
        "INVALID_REQUEST_ID",
        format!("request id exceeds {MAX_REQUEST_ID_BYTES} byte limit"),
    )
}

#[cfg(test)]
mod frame_tests;
#[cfg(test)]
mod tests;
