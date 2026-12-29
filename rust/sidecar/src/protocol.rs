//! Shared NDJSON RPC framing, authentication enforcement, and dynamic plugin registry.

use std::borrow::Cow;
use std::collections::BTreeMap;
use std::fmt;
use std::sync::{Arc, LazyLock};

use serde::{Deserialize, Serialize};
use serde_json::value::RawValue;
use serde_json::{Value, json};

use crate::auth::AuthGuard;
use crate::module::{ReplyHold, SidecarModule};

/// Reusable raw JSON `"null"` literal avoiding per-call parsing/allocation when `payload` is omitted.
static NULL_RAW_PAYLOAD: LazyLock<Box<RawValue>> =
    LazyLock::new(|| RawValue::from_string("null".to_owned()).expect("valid JSON null literal"));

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
/// Implements a manual [`fmt::Debug`] so `auth_token` is always redacted as `[REDACTED]`, and a
/// custom [`Drop`] that volatile-zeroizes `auth_token` before freeing heap memory.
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

impl Drop for RpcRequest {
    fn drop(&mut self) {
        if let Some(mut token) = self.auth_token.take() {
            crate::auth::zeroize_string(&mut token);
        }
    }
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

impl Drop for RequestEnvelope<'_> {
    fn drop(&mut self) {
        if let Some(Cow::Owned(mut token)) = self.auth_token.take() {
            crate::auth::zeroize_string(&mut token);
        }
    }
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

/// Zero-DOM outgoing NDJSON response frame carrying a pre-serialized `Box<RawValue>` result.
#[derive(Debug, Serialize)]
pub(crate) struct RawRpcResponse {
    pub(crate) id: String,
    pub(crate) ok: bool,
    pub(crate) result: Box<RawValue>,
}

/// Unified wire response emitted by [`ModuleRegistry::dispatch_frame_wire_held`].
#[derive(Debug, Serialize)]
#[serde(untagged)]
pub(crate) enum WireResponse {
    Value(RpcResponse),
    Raw(RawRpcResponse),
}

impl WireResponse {
    pub(crate) fn id(&self) -> &str {
        match self {
            Self::Value(resp) => &resp.id,
            Self::Raw(resp) => &resp.id,
        }
    }

    pub(crate) fn is_unauthorized(&self) -> bool {
        match self {
            Self::Value(resp) => resp
                .error
                .as_ref()
                .is_some_and(|err| err.code == "UNAUTHORIZED"),
            Self::Raw(_) => false,
        }
    }

    pub(crate) fn is_invalid_request_id(&self) -> bool {
        match self {
            Self::Value(resp) => resp
                .error
                .as_ref()
                .is_some_and(|err| err.code == "INVALID_REQUEST_ID"),
            Self::Raw(_) => false,
        }
    }
}

/// Synchronously authenticated dispatch plan produced by [`ModuleRegistry::prepare_wire_dispatch`]
/// so the connection loop can volatile-zeroize raw frame auth bytes before awaiting async modules.
pub(crate) enum PreparedWireDispatch {
    Immediate(WireResponse),
    Async {
        id: String,
        module: Arc<dyn SidecarModule>,
        action: String,
        payload_range: Option<(usize, usize)>,
    },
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
    pub async fn dispatch(&self, mut request: RpcRequest) -> RpcResponse {
        let auth_ok = self.auth.verify(request.auth_token.as_deref());
        if let Some(mut tok) = request.auth_token.take() {
            crate::auth::zeroize_string(&mut tok);
        }
        if !auth_ok {
            return unauthorized(&request.id);
        }
        if request.id.len() > MAX_REQUEST_ID_BYTES {
            return invalid_request_id();
        }

        let id = std::mem::take(&mut request.id);
        let payload = std::mem::take(&mut request.payload);
        self.route(id, &request.module, &request.action, payload)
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
        let mut envelope: RequestEnvelope<'_> = serde_json::from_str(frame)?;
        let auth_ok = self.auth.verify(envelope.auth_token.as_deref());
        if let Some(Cow::Owned(mut tok)) = envelope.auth_token.take() {
            crate::auth::zeroize_string(&mut tok);
        }

        if !auth_ok {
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
                envelope.id.as_ref().to_owned(),
                envelope.module.as_ref(),
                envelope.action.as_ref(),
                payload,
            )
            .await)
    }

    /// Synchronously parses the NDJSON envelope, verifies `auth_token`, immediately zeroizes any
    /// owned token allocation, and resolves the target module so the connection loop can scrub
    /// raw frame auth bytes in `line_buf` BEFORE awaiting any slow async module future.
    pub(crate) fn prepare_wire_dispatch(
        &self,
        frame: &str,
        frame_buf_base_ptr: usize,
    ) -> Result<PreparedWireDispatch, serde_json::Error> {
        let mut envelope: RequestEnvelope<'_> = serde_json::from_str(frame)?;
        let auth_ok = self.auth.verify(envelope.auth_token.as_deref());
        if let Some(Cow::Owned(mut tok)) = envelope.auth_token.take() {
            crate::auth::zeroize_string(&mut tok);
        }

        if !auth_ok {
            return Ok(PreparedWireDispatch::Immediate(WireResponse::Value(
                unauthorized(envelope.id.as_ref()),
            )));
        }
        if envelope.id.len() > MAX_REQUEST_ID_BYTES {
            return Ok(PreparedWireDispatch::Immediate(WireResponse::Value(
                invalid_request_id(),
            )));
        }

        let id = envelope.id.as_ref().to_owned();
        let module_name = envelope.module.as_ref();
        let action = envelope.action.as_ref();

        if module_name == "system" && action == "health" {
            return Ok(PreparedWireDispatch::Immediate(WireResponse::Value(
                self.health_response(id),
            )));
        }

        let Some(module) = self.modules.get(module_name) else {
            let unknown = RpcResponse::err(
                id,
                "UNKNOWN_MODULE",
                format!("unsupported module `{module_name}`"),
            );
            return Ok(PreparedWireDispatch::Immediate(WireResponse::Value(
                unknown,
            )));
        };

        let payload_range = envelope.payload.map(|raw| {
            let raw_str = raw.get();
            let start = raw_str.as_ptr() as usize - frame_buf_base_ptr;
            (start, start + raw_str.len())
        });

        Ok(PreparedWireDispatch::Async {
            id,
            module: Arc::clone(module),
            action: action.to_owned(),
            payload_range,
        })
    }

    /// Executes an already-authenticated [`PreparedWireDispatch`] against the (auth-scrubbed) frame buffer.
    ///
    /// Returns [`WireResponse::Raw`] directly without a redundant pre-scan for CR/LF: `BoundedFrameWriter`
    /// enforces single-line NDJSON in a single pass while copying into `write_buf`, and the connection loop
    /// compacts only on the rare `InvalidData` fallback when a custom module emits pretty-printed JSON.
    pub(crate) async fn execute_prepared_wire_dispatch(
        &self,
        prepared: PreparedWireDispatch,
        frame_buf: &[u8],
    ) -> Result<(WireResponse, Option<ReplyHold>), serde_json::Error> {
        let PreparedWireDispatch::Async {
            id,
            module,
            action,
            payload_range,
        } = prepared
        else {
            let PreparedWireDispatch::Immediate(resp) = prepared else {
                unreachable!()
            };
            return Ok((resp, None));
        };

        let raw_payload: &RawValue = match payload_range {
            Some((start, end)) => {
                let payload_str = std::str::from_utf8(&frame_buf[start..end])
                    .expect("validated UTF-8 payload slice inside frame_buf");
                serde_json::from_str(payload_str)?
            }
            None => &NULL_RAW_PAYLOAD,
        };

        if let Some(raw_fut) = module.handle_raw_held(&action, raw_payload) {
            let (result, hold) = raw_fut.await;
            let response = match result {
                Ok(raw_result) => WireResponse::Raw(RawRpcResponse {
                    id,
                    ok: true,
                    result: raw_result,
                }),
                Err(error) => WireResponse::Value(RpcResponse::err(id, error.code, error.message)),
            };
            return Ok((response, hold));
        }

        let payload = match payload_range {
            Some((start, end)) => {
                let payload_str = std::str::from_utf8(&frame_buf[start..end])
                    .expect("validated UTF-8 payload slice inside frame_buf");
                serde_json::from_str(payload_str)?
            }
            None => Value::Null,
        };
        let (result, hold) = module.handle_held(&action, payload).await;
        let response = match result {
            Ok(value) => RpcResponse::ok(id, value),
            Err(error) => RpcResponse::err(id, error.code, error.message),
        };
        Ok((WireResponse::Value(response), hold))
    }

    /// Zero-DOM connection hot path: dispatches via [`SidecarModule::handle_raw_held`] when the target
    /// module opts in, falling back to `Value` + [`SidecarModule::handle_held`] for all other modules.
    #[cfg(test)]
    pub(crate) async fn dispatch_frame_wire_held(
        &self,
        frame: &str,
    ) -> Result<(WireResponse, Option<ReplyHold>), serde_json::Error> {
        let prepared = self.prepare_wire_dispatch(frame, frame.as_ptr() as usize)?;
        self.execute_prepared_wire_dispatch(prepared, frame.as_bytes())
            .await
    }

    fn health_response(&self, id: String) -> RpcResponse {
        let module_names: Vec<&str> = self.modules.keys().copied().collect();
        let actions: BTreeMap<&str, &[&str]> = self
            .modules
            .iter()
            .map(|(&name, module)| (name, module.actions()))
            .collect();

        RpcResponse::ok(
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
        )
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
            return (self.health_response(id), None);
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
