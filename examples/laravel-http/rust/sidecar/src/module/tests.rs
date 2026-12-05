//! Unit tests of the `laravel-http` sidecar adapter: its name, its actions and the error code of each refusal.

use serde_json::{Value, json};

use super::*;

fn module() -> LaravelHttpModule {
    LaravelHttpModule::new(LaravelHttpBridge::new(1_000, 500, "AdapterTest/1"))
}

async fn error_of(action: &str, payload: Value) -> RpcError {
    module()
        .handle(action, payload)
        .await
        .expect_err("the call must be refused")
}

#[test]
fn advertises_its_name_and_one_action() {
    let module = module();
    assert_eq!(module.name(), "laravel-http");
    assert_eq!(module.actions(), &["send_batch"]);
}

#[tokio::test]
async fn refuses_an_unknown_action_with_its_full_name() {
    let error = error_of("delete_everything", json!({})).await;
    assert_eq!(error.code, "UNKNOWN_ACTION");
    assert_eq!(
        error.message,
        "unsupported action `laravel-http.delete_everything`"
    );
}

#[tokio::test]
async fn refuses_a_payload_that_does_not_parse() {
    for payload in [
        json!({}),
        json!({"requests": "nope"}),
        json!({"requests": [{"key": "a"}]}),
        json!({"requests": [], "max_concurrency": -1}),
        Value::Null,
    ] {
        let error = error_of("send_batch", payload.clone()).await;
        assert_eq!(error.code, "INVALID_PAYLOAD", "{payload}");
        assert!(
            error
                .message
                .starts_with("failed to parse send_batch payload:"),
            "{}",
            error.message
        );
    }
}

#[tokio::test]
async fn maps_each_batch_validation_error_to_invalid_input() {
    let item = |key: &str| json!({"key": key, "url": "https://example.com"});

    let cases = [
        json!({"requests": []}),
        json!({"requests": [item("a"), item("a")]}),
        json!({"requests": [item("")]}),
        json!({"requests": [{"key": "a", "url": ""}]}),
        json!({"requests": [{"key": "a", "url": "https://example.com", "method": "BAD METHOD"}]}),
        json!({"requests": [{"key": "a", "url": "https://example.com", "headers": {"x": "a\r\nb: c"}}]}),
        json!({"requests": [item("a")], "max_concurrency": 0}),
        json!({"requests": [item("a")], "max_concurrency": 1025}),
    ];
    for payload in cases {
        let error = error_of("send_batch", payload.clone()).await;
        assert_eq!(
            error.code, "INVALID_INPUT",
            "{payload} -> {}",
            error.message
        );
    }
}

#[test]
fn every_bridge_error_kind_maps_to_invalid_input() {
    let errors = [
        HttpBridgeError::EmptyBatch,
        HttpBridgeError::BatchTooLarge { count: 2, max: 1 },
        HttpBridgeError::EmptyKey,
        HttpBridgeError::DuplicateKey("a".to_owned()),
        HttpBridgeError::InvalidMethod {
            key: "a".to_owned(),
            method: "X".to_owned(),
        },
        HttpBridgeError::EmptyUrl {
            key: "a".to_owned(),
        },
        HttpBridgeError::InvalidHeaders {
            key: "a".to_owned(),
            reason: "r".to_owned(),
        },
        HttpBridgeError::InvalidConcurrency(0),
    ];
    for error in &errors {
        assert_eq!(http_error_code(error), "INVALID_INPUT", "{error}");
    }
}
