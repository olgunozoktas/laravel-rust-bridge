//! Unit tests of the process-wide job budget: clones share it, a call that does not fit fails at once, and the
//! permits come back when a call ends or is cancelled.

use std::time::Duration;

use serde_json::json;

use super::*;

async fn run(module: &AsyncFanoutModule, count: usize, delay_ms: u64) -> Result<Value, RpcError> {
    module
        .handle(
            "run_simulated_jobs",
            json!({"count": count, "delay_ms": delay_ms}),
        )
        .await
}

/// Waits until `free` job slots are left.
async fn wait_for_free(module: &AsyncFanoutModule, free: usize) {
    for _ in 0..200 {
        if module.free_jobs() == free {
            return;
        }
        tokio::time::sleep(Duration::from_millis(5)).await;
    }
    panic!("expected {free} free jobs, have {}", module.free_jobs());
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_call_that_does_not_fit_beside_a_running_call_is_busy() {
    let module = AsyncFanoutModule::new(10);
    let other_connection = module.clone();
    let running = tokio::spawn(async move { run(&other_connection, 8, 300).await });
    wait_for_free(&module, 2).await;

    let error = run(&module, 5, 1).await.expect_err("busy");
    assert_eq!(error.code, "BUSY");
    assert_eq!(
        error.message,
        "the sidecar has 2 of 10 job slots free; 5 jobs do not fit now, try again later"
    );

    // A call that fits still runs beside it.
    let small = run(&module, 2, 1).await.expect("fits");
    assert_eq!(small["completed_jobs"], 2);

    let report = running.await.expect("join").expect("run");
    assert_eq!(report["completed_jobs"], 8);
    assert_eq!(module.free_jobs(), 10);
}

#[tokio::test]
async fn a_call_larger_than_the_whole_budget_is_invalid_input() {
    let module = AsyncFanoutModule::new(10);
    let error = run(&module, 11, 1).await.expect_err("refused");
    assert_eq!(error.code, "INVALID_INPUT");
    assert_eq!(
        error.message,
        "job count 11 exceeds the sidecar limit of 10 jobs in flight (--max-inflight-jobs)"
    );
    assert_eq!(module.free_jobs(), 10);
}

#[tokio::test]
async fn counts_out_of_the_core_range_keep_the_core_message() {
    let module = AsyncFanoutModule::new(10);
    for count in [0, 250_001] {
        let error = run(&module, count, 1).await.expect_err("refused");
        assert_eq!(error.code, "INVALID_INPUT");
        assert_eq!(
            error.message,
            format!("job count {count} must be between 1 and 250000")
        );
    }
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn a_cancelled_call_gives_its_jobs_back() {
    let module = AsyncFanoutModule::new(10);
    let other_connection = module.clone();
    let running = tokio::spawn(async move { run(&other_connection, 8, 10_000).await });
    wait_for_free(&module, 2).await;

    running.abort();
    let _ = running.await;
    wait_for_free(&module, 10).await;
}

#[test]
fn the_budget_is_at_least_one_job_and_defaults_to_500000() {
    assert_eq!(AsyncFanoutModule::new(0).free_jobs(), 1);
    assert_eq!(AsyncFanoutModule::default().free_jobs(), 500_000);
    assert_eq!(DEFAULT_MAX_INFLIGHT_JOBS, 500_000);
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn v060_validates_delay_ms_before_acquiring_permits() {
    let module = AsyncFanoutModule::new(10);
    let holder = module.clone();
    // Occupy all 10 permits so reserve() would return BUSY if reached.
    let running = tokio::spawn(async move { run(&holder, 10, 300).await });
    wait_for_free(&module, 0).await;

    // Invalid delay_ms (0 or > MAX_DELAY_MS) must return INVALID_INPUT, NOT BUSY.
    let err_zero = run(&module, 5, 0).await.expect_err("delay 0 rejected");
    assert_eq!(err_zero.code, "INVALID_INPUT");

    let err_large = run(&module, 5, MAX_DELAY_MS + 1)
        .await
        .expect_err("delay > MAX_DELAY_MS rejected");
    assert_eq!(err_large.code, "INVALID_INPUT");

    let _ = running.await;
    assert_eq!(module.free_jobs(), 10);
}
