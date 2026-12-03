use bridge_async_fanout::{current_rss_bytes, run_simulated_io_jobs};

#[test]
fn current_rss_bytes_returns_positive_live_rss() {
    let rss_bytes = current_rss_bytes();
    assert!(
        rss_bytes > 0,
        "expected current_rss_bytes() to report positive live RSS bytes on this OS, got {rss_bytes}"
    );
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn fanout_report_records_positive_rss_telemetry() {
    let report = run_simulated_io_jobs(200, 10)
        .await
        .expect("200 concurrent 10ms jobs should complete cleanly");

    assert_eq!(report.completed_jobs, 200);
    assert!(
        report.rss_peak_mb > 0.0,
        "expected positive rss_peak_mb, got {}",
        report.rss_peak_mb
    );
    assert!(
        report.rss_after_mb > 0.0,
        "expected positive rss_after_mb, got {}",
        report.rss_after_mb
    );
}
