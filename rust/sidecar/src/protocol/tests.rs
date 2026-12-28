//! Unit tests of RPC dispatch: authentication, `system.health`, unknown modules and module results.

use serde_json::{Value, json};

use super::*;
use crate::module::ModuleFuture;

/// Test module: `echo` returns its payload, `fail` returns an `INVALID_PAYLOAD` error.
struct EchoModule;

impl SidecarModule for EchoModule {
    fn name(&self) -> &'static str {
        "echo"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["echo", "fail"]
    }

    fn handle<'a>(&'a self, action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move {
            match action {
                "echo" => Ok(payload),
                _ => Err(RpcError {
                    code: "INVALID_PAYLOAD".to_owned(),
                    message: format!("cannot {action}"),
                }),
            }
        })
    }
}

fn registry(auth: AuthGuard) -> ModuleRegistry {
    ModuleRegistry::new(auth, json!({"bind": "loopback"})).register(EchoModule)
}

fn request(module: &str, action: &str, token: Option<&str>, payload: Value) -> RpcRequest {
    RpcRequest {
        id: "r7".to_owned(),
        module: module.to_owned(),
        action: action.to_owned(),
        auth_token: token.map(str::to_owned),
        payload,
    }
}

fn to_json(response: &RpcResponse) -> Value {
    serde_json::to_value(response).expect("response serializes")
}

#[tokio::test]
async fn refuses_a_missing_or_wrong_token_before_any_module_runs() {
    let registry = registry(AuthGuard::with_token("s3cret".to_owned()));
    assert!(registry.is_auth_enabled());

    for token in [None, Some("wrong"), Some("")] {
        let response = registry
            .dispatch(request("system", "health", token, Value::Null))
            .await;
        let body = to_json(&response);
        assert_eq!(body["id"], "r7");
        assert_eq!(body["ok"], false);
        assert_eq!(body["error"]["code"], "UNAUTHORIZED");
        assert!(body.get("result").is_none());
    }

    let allowed = registry
        .dispatch(request("echo", "echo", Some("s3cret"), json!({"a": 1})))
        .await;
    assert!(allowed.ok);
}

#[tokio::test]
async fn health_lists_modules_actions_versions_and_security() {
    let registry = registry(AuthGuard::disabled());
    assert!(!registry.is_auth_enabled());

    let body = to_json(
        &registry
            .dispatch(request("system", "health", None, Value::Null))
            .await,
    );

    assert_eq!(body["ok"], true);
    assert!(body.get("error").is_none());
    let result = &body["result"];
    assert_eq!(result["status"], "ok");
    assert_eq!(result["protocol_version"], PROTOCOL_VERSION);
    assert_eq!(result["sidecar_version"], env!("CARGO_PKG_VERSION"));
    assert_eq!(result["auth_enabled"], false);
    assert_eq!(result["modules"], json!(["echo"]));
    assert_eq!(result["actions"], json!({"echo": ["echo", "fail"]}));
    assert_eq!(result["security"], json!({"bind": "loopback"}));
}

#[tokio::test]
async fn names_an_unknown_module_and_does_not_treat_other_system_actions_as_health() {
    let registry = registry(AuthGuard::disabled());

    let unknown = to_json(
        &registry
            .dispatch(request("ghost", "run", None, Value::Null))
            .await,
    );
    assert_eq!(unknown["error"]["code"], "UNKNOWN_MODULE");
    assert_eq!(unknown["error"]["message"], "unsupported module `ghost`");

    let system_other = to_json(
        &registry
            .dispatch(request("system", "shutdown", None, Value::Null))
            .await,
    );
    assert_eq!(system_other["error"]["code"], "UNKNOWN_MODULE");
}

#[tokio::test]
async fn returns_the_module_result_or_the_module_error_with_the_request_id() {
    let registry = registry(AuthGuard::disabled());

    let ok = to_json(
        &registry
            .dispatch(request("echo", "echo", None, json!({"n": [1, 2]})))
            .await,
    );
    assert_eq!(ok, json!({"id": "r7", "ok": true, "result": {"n": [1, 2]}}));

    let failed = to_json(
        &registry
            .dispatch(request("echo", "fail", None, Value::Null))
            .await,
    );
    assert_eq!(
        failed,
        json!({"id": "r7", "ok": false, "error": {"code": "INVALID_PAYLOAD", "message": "cannot fail"}})
    );
}

#[test]
fn a_request_without_payload_or_token_decodes_with_defaults() {
    let decoded: RpcRequest =
        serde_json::from_str(r#"{"id":"a","module":"m","action":"x"}"#).expect("valid frame");
    assert_eq!(decoded.payload, Value::Null);
    assert!(decoded.auth_token.is_none());

    assert!(serde_json::from_str::<RpcRequest>(r#"{"id":"a","module":"m"}"#).is_err());
}

#[test]
fn rpc_request_debug_redacts_auth_token() {
    let req = request("echo", "echo", Some("super-secret-token"), json!({"a": 1}));
    let debug = format!("{req:?}");
    assert!(!debug.contains("super-secret-token"), "{debug}");
    assert!(debug.contains("[REDACTED]"), "{debug}");

    let no_token = request("echo", "echo", None, Value::Null);
    let debug_none = format!("{no_token:?}");
    assert!(!debug_none.contains("[REDACTED]"), "{debug_none}");
}
