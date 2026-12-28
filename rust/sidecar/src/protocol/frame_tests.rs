//! Unit tests of `ModuleRegistry::dispatch_frame`: the token check runs on the envelope, before the payload is
//! parsed into a JSON tree, and an authorized frame reaches its module with the same payload as before.

use serde_json::{Value, json};

use super::*;
use crate::module::ModuleFuture;

/// Test module: `echo` returns its payload.
struct EchoModule;

impl SidecarModule for EchoModule {
    fn name(&self) -> &'static str {
        "echo"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["echo"]
    }

    fn handle<'a>(&'a self, _action: &'a str, payload: Value) -> ModuleFuture<'a> {
        Box::pin(async move { Ok(payload) })
    }
}

fn registry(auth: AuthGuard) -> ModuleRegistry {
    ModuleRegistry::new(auth, json!({})).register(EchoModule)
}

fn secured() -> ModuleRegistry {
    registry(AuthGuard::with_token("s3cret".to_owned()))
}

/// A payload nested deeper than serde_json's recursion limit (128): a `Value` cannot hold it, but the envelope
/// keeps it as raw text.
fn too_deep_payload() -> String {
    format!("{}{}", "[".repeat(200), "]".repeat(200))
}

async fn frame(registry: &ModuleRegistry, frame: &str) -> Value {
    let response = registry.dispatch_frame(frame).await.expect("frame decodes");
    serde_json::to_value(&response).expect("response serializes")
}

#[tokio::test]
async fn a_wrong_token_is_refused_before_the_payload_becomes_a_json_tree() {
    let registry = secured();
    let payload = too_deep_payload();

    for token in [r#""auth_token":"wrong","#, ""] {
        let line =
            format!(r#"{{"id":"a1","module":"echo","action":"echo",{token}"payload":{payload}}}"#);
        let body = frame(&registry, &line).await;
        assert_eq!(body["id"], "a1");
        assert_eq!(body["ok"], false);
        assert_eq!(body["error"]["code"], "UNAUTHORIZED", "{body}");
    }
}

#[tokio::test]
async fn the_right_token_parses_the_payload_and_a_too_deep_payload_is_an_error() {
    let registry = secured();
    let line = format!(
        r#"{{"id":"a2","module":"echo","action":"echo","auth_token":"s3cret","payload":{}}}"#,
        too_deep_payload()
    );

    let error = registry.dispatch_frame(&line).await.unwrap_err();
    assert!(error.to_string().contains("recursion limit"), "{error}");
}

#[tokio::test]
async fn an_authorized_frame_reaches_the_module_with_its_payload() {
    let registry = secured();
    let body = frame(
        &registry,
        r#"{"id":"a3","module":"echo","action":"echo","auth_token":"s3cret","payload":{"n":[1,2.5,"x",null,true],"s":"café"}}"#,
    )
    .await;

    assert_eq!(body["ok"], true, "{body}");
    assert_eq!(body["id"], "a3");
    assert_eq!(
        body["result"],
        json!({"n": [1, 2.5, "x", null, true], "s": "café"})
    );
}

#[tokio::test]
async fn a_missing_or_null_payload_reaches_the_module_as_null() {
    let registry = registry(AuthGuard::disabled());

    for line in [
        r#"{"id":"a4","module":"echo","action":"echo"}"#,
        r#"{"id":"a4","module":"echo","action":"echo","payload":null}"#,
    ] {
        let body = frame(&registry, line).await;
        assert_eq!(body["ok"], true, "{body}");
        assert_eq!(body["result"], Value::Null);
    }
}

#[tokio::test]
async fn health_and_unknown_modules_work_through_frames() {
    let registry = secured();

    let health = frame(
        &registry,
        r#"{"id":"h","module":"system","action":"health","auth_token":"s3cret"}"#,
    )
    .await;
    assert_eq!(health["result"]["status"], "ok", "{health}");

    let unknown = frame(
        &registry,
        r#"{"id":"u","module":"nope","action":"x","auth_token":"s3cret"}"#,
    )
    .await;
    assert_eq!(unknown["error"]["code"], "UNKNOWN_MODULE");
}

#[tokio::test]
async fn oversized_request_id_is_never_reflected_or_accepted() {
    let registry = secured();
    let huge_id = "x".repeat(crate::protocol::MAX_REQUEST_ID_BYTES + 64);

    let unauth = frame(
        &registry,
        &format!(r#"{{"id":"{huge_id}","module":"echo","action":"echo","auth_token":"wrong"}}"#),
    )
    .await;
    assert_eq!(unauth["ok"], false);
    assert_eq!(unauth["error"]["code"], "UNAUTHORIZED");
    assert_eq!(
        unauth["id"], "",
        "oversized unauth id must not be reflected"
    );

    let authed = frame(
        &registry,
        &format!(r#"{{"id":"{huge_id}","module":"echo","action":"echo","auth_token":"s3cret"}}"#),
    )
    .await;
    assert_eq!(authed["ok"], false);
    assert_eq!(authed["error"]["code"], "INVALID_REQUEST_ID");
    assert_eq!(authed["id"], "");
}

#[tokio::test]
async fn a_frame_that_is_not_an_envelope_is_an_error() {
    let registry = registry(AuthGuard::disabled());

    for line in [
        "not json",
        r#"{"module":"echo","action":"echo"}"#,
        r#"{"id":"x","module":"echo","action":"echo","payload":[1,}"#,
        r#"[1,2]"#,
    ] {
        assert!(registry.dispatch_frame(line).await.is_err(), "{line}");
    }
}
