//! Unit tests of the `async-fanout` sidecar adapter: its name, its actions, refusals and one real run.

use serde_json::{Value, json};

use super::*;

async fn call(action: &str, payload: Value) -> Result<Value, RpcError> {
    AsyncFanoutModule::default().handle(action, payload).await
}

#[test]
fn advertises_its_name_and_one_action() {
    let module = AsyncFanoutModule::default();
    assert_eq!(module.name(), "async-fanout");
    assert_eq!(module.actions(), &["run_simulated_jobs"]);
}

#[tokio::test]
async fn refuses_an_unknown_action_with_its_full_name() {
    let error = call("spawn_forever", json!({})).await.expect_err("refused");
    assert_eq!(error.code, "UNKNOWN_ACTION");
    assert_eq!(
        error.message,
        "unsupported action `async-fanout.spawn_forever`"
    );
}

#[tokio::test]
async fn refuses_a_payload_that_does_not_parse() {
    for payload in [
        json!({}),
        json!({"count": -1}),
        json!({"count": "10"}),
        json!({"count": 1, "delay_ms": -5}),
        Value::Null,
    ] {
        let error = call("run_simulated_jobs", payload.clone())
            .await
            .expect_err("refused");
        assert_eq!(error.code, "INVALID_PAYLOAD", "{payload}");
        assert!(
            error
                .message
                .starts_with("failed to parse run_simulated_jobs payload:")
        );
    }
}

#[tokio::test]
async fn maps_out_of_range_counts_and_delays_to_invalid_input() {
    for payload in [
        json!({"count": 0, "delay_ms": 1}),
        json!({"count": 250_001, "delay_ms": 1}),
        json!({"count": 1, "delay_ms": 0}),
        json!({"count": 1, "delay_ms": 60_001}),
    ] {
        let error = call("run_simulated_jobs", payload.clone())
            .await
            .expect_err("refused");
        assert_eq!(error.code, "INVALID_INPUT", "{payload}");
    }
}

#[tokio::test]
async fn runs_jobs_and_uses_a_one_second_delay_by_default() {
    let report = call("run_simulated_jobs", json!({"count": 3, "delay_ms": 2}))
        .await
        .expect("run");
    assert_eq!(report["completed_jobs"], 3);
    assert_eq!(report["delay_ms"], 2);

    let default_delay = call("run_simulated_jobs", json!({"count": 1}))
        .await
        .expect("run");
    assert_eq!(default_delay["delay_ms"], 1_000);
}

#[test]
fn maps_fanout_errors_to_stable_codes() {
    assert_eq!(
        fanout_error_code(&FanoutError::InvalidCount(0)),
        "INVALID_INPUT"
    );
    assert_eq!(
        fanout_error_code(&FanoutError::InvalidDelay(0)),
        "INVALID_INPUT"
    );
}

#[test]
fn v0100_clamp_max_inflight_jobs_bounds() {
    assert_eq!(clamp_max_inflight_jobs(0), 1);
    assert_eq!(clamp_max_inflight_jobs(500_000), 500_000);
    assert_eq!(clamp_max_inflight_jobs(usize::MAX), MAX_INFLIGHT_JOBS_LIMIT);
    assert_eq!(
        AsyncFanoutModule::new(usize::MAX).free_jobs(),
        MAX_INFLIGHT_JOBS_LIMIT
    );
}

#[tokio::test]
async fn v0100_handle_raw_held_avoids_value_roundtrip_and_returns_valid_json() {
    let module = AsyncFanoutModule::new(100);
    let raw_in = RawValue::from_string(r#"{"count":4,"delay_ms":2}"#.to_owned()).unwrap();
    let fut = module
        .handle_raw_held("run_simulated_jobs", &raw_in)
        .expect("async-fanout must opt in to handle_raw_held");
    let (res, hold) = fut.await;
    assert!(hold.is_none());
    let raw_out = res.expect("raw fanout run succeeds");
    assert!(!raw_out.get().contains('\n'));
    let decoded: Value = serde_json::from_str(raw_out.get()).expect("valid raw JSON");
    assert_eq!(decoded["completed_jobs"], 4);
    assert_eq!(decoded["delay_ms"], 2);
}
