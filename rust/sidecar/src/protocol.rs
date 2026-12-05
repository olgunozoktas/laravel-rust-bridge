//! Shared NDJSON RPC framing, authentication enforcement, and dynamic plugin registry.

use std::collections::BTreeMap;
use std::sync::Arc;

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::auth::AuthGuard;
use crate::module::SidecarModule;

/// Protocol contract version verified by PHP's `SidecarTransport`.
pub const PROTOCOL_VERSION: u32 = 1;

/// Incoming NDJSON request frame from PHP.
#[derive(Debug, Deserialize)]
pub struct RpcRequest {
    pub id: String,
    pub module: String,
    pub action: String,
    #[serde(default)]
    pub auth_token: Option<String>,
    #[serde(default)]
    pub payload: Value,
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
        let id = request.id;

        if !self.auth.verify(request.auth_token.as_deref()) {
            return RpcResponse::err(id, "UNAUTHORIZED", "missing or invalid sidecar auth token");
        }

        if request.module == "system" && request.action == "health" {
            let module_names: Vec<&str> = self.modules.keys().copied().collect();
            let actions: BTreeMap<&str, &[&str]> = self
                .modules
                .iter()
                .map(|(&name, module)| (name, module.actions()))
                .collect();

            return RpcResponse::ok(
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
        }

        let Some(module) = self.modules.get(request.module.as_str()) else {
            return RpcResponse::err(
                id,
                "UNKNOWN_MODULE",
                format!("unsupported module `{}`", request.module),
            );
        };

        match module
            .handle(request.action.as_str(), request.payload)
            .await
        {
            Ok(value) => RpcResponse::ok(id, value),
            Err(error) => RpcResponse::err(id, error.code, error.message),
        }
    }
}

#[cfg(test)]
mod tests;
