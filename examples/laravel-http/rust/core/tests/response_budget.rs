//! The process-wide response byte budget of `LaravelHttpBridge`: bodies that do not fit fail with
//! `response_budget_exceeded`, every clone shares one budget, and a held batch keeps its bytes until the hold drops.

use std::collections::BTreeMap;

use bridge_laravel_http::{HttpBatchItem, LaravelHttpBridge, OutboundHttpPolicy};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;

const BODY: usize = 64 * 1024;
const BIG_BODY: usize = 128 * 1024;
/// Budget bytes of `content-length: 65536` (14+5+16+7=42) and `connection: close` (10+5+12+7=34).
const HEADERS_BUDGET: usize = 76;
/// The budget bytes of one kept `BODY` of `x`: headers + body + JSON value copy + JSON text (the body and 2 quotes).
const KEPT: usize = HEADERS_BUDGET + 2 * BODY + 2;

/// Answers a request for a path that starts with `/big` with `BIG_BODY` bytes of `x`, and every other request with
/// `BODY` bytes.
async fn body_server() -> String {
    let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
    let addr = listener.local_addr().expect("addr");
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = listener.accept().await {
            tokio::spawn(async move {
                let mut buf = vec![0u8; 8192];
                let read = socket.read(&mut buf).await.unwrap_or(0);
                let len = if buf[..read].starts_with(b"GET /big") {
                    BIG_BODY
                } else {
                    BODY
                };
                let head = format!(
                    "HTTP/1.1 200 OK\r\nContent-Length: {len}\r\nConnection: close\r\n\r\n"
                );
                let _ = socket.write_all(head.as_bytes()).await;
                let _ = socket.write_all(&vec![b'x'; len]).await;
            });
        }
    });
    format!("http://{addr}/")
}

fn gets(url: &str, count: usize) -> Vec<HttpBatchItem> {
    (0..count)
        .map(|n| HttpBatchItem {
            key: format!("k{n}"),
            method: "GET".to_owned(),
            url: format!("{url}{n}"),
            headers: BTreeMap::new(),
            body: None,
            content_type: None,
            timeout_ms: None,
        })
        .collect()
}

fn bridge(total: usize) -> LaravelHttpBridge {
    let policy = OutboundHttpPolicy {
        max_total_response_bytes: total,
        ..OutboundHttpPolicy::default()
    };
    LaravelHttpBridge::with_policy(5_000, 1_000, "test", policy)
}

#[tokio::test]
async fn bodies_that_do_not_fit_fail_and_the_bytes_come_back_after_the_batch() {
    let url = body_server().await;
    // One kept body (KEPT) fits; a second body's read passes the limit.
    let bridge = bridge(160 * 1024);

    let out = bridge
        .send_batch(gets(&url, 3), Some(1))
        .await
        .expect("batch");
    let kinds: Vec<Option<&str>> = out
        .responses
        .iter()
        .map(|r| r.error_kind.as_deref())
        .collect();
    assert_eq!(
        kinds,
        [
            None,
            Some("response_budget_exceeded"),
            Some("response_budget_exceeded")
        ]
    );
    assert_eq!(out.responses[0].body.as_ref().map(String::len), Some(BODY));
    let message = out.responses[1].error_message.as_deref().unwrap_or("");
    assert_eq!(
        message,
        "running batches already hold the sidecar's limit of 163840 response bytes; the read stopped"
    );
    assert!(out.responses[1].body.is_none());
    assert_eq!(bridge.response_bytes_in_use(), 0);

    // The bytes came back: the next batch fits again.
    let again = bridge.send_batch(gets(&url, 1), None).await.expect("batch");
    assert!(again.responses[0].ok);
}

#[tokio::test]
async fn a_held_batch_keeps_its_bytes_and_clones_share_the_budget() {
    let url = body_server().await;
    let bridge = bridge(160 * 1024);
    let clone = bridge.clone();

    let (out, hold) = bridge
        .send_batch_held(gets(&url, 1), None)
        .await
        .expect("batch");
    assert!(out.responses[0].ok);
    assert_eq!(bridge.response_bytes_in_use(), KEPT);
    assert_eq!(clone.response_bytes_in_use(), KEPT);

    let refused = clone.send_batch(gets(&url, 1), None).await.expect("batch");
    assert_eq!(
        refused.responses[0].error_kind.as_deref(),
        Some("response_budget_exceeded")
    );
    assert_eq!(
        bridge.response_bytes_in_use(),
        KEPT,
        "a failed item gives its bytes back at once"
    );

    drop(hold);
    assert_eq!(bridge.response_bytes_in_use(), 0);
    let fits = clone.send_batch(gets(&url, 1), None).await.expect("batch");
    assert!(fits.responses[0].ok);
}

#[tokio::test]
async fn a_failed_item_gives_its_partial_bytes_back_within_the_same_batch() {
    let url = body_server().await;
    let bridge = bridge(160 * 1024);
    let mut items = gets(&url, 2);
    items[0].url = format!("{url}big");

    // One request at a time: the big body fails at the budget, then the small body must fit.
    let out = bridge.send_batch(items, Some(1)).await.expect("batch");
    assert_eq!(
        out.responses[0].error_kind.as_deref(),
        Some("response_budget_exceeded")
    );
    assert!(out.responses[1].ok, "{:?}", out.responses[1].error_message);
    assert_eq!(bridge.response_bytes_in_use(), 0);
}

#[tokio::test]
async fn a_body_whose_reply_copies_do_not_fit_is_dropped() {
    let url = body_server().await;
    // The read (BODY) fits, but the body and its reply copies (KEPT) do not.
    let small = bridge(100 * 1024);

    let out = small.send_batch(gets(&url, 1), None).await.expect("batch");
    assert_eq!(
        out.responses[0].error_kind.as_deref(),
        Some("response_budget_exceeded")
    );
    assert_eq!(
        out.responses[0].error_message.as_deref(),
        Some(
            "the reply copies of this body do not fit in the sidecar's limit of 102400 response bytes; the body was dropped"
        )
    );
    assert!(out.responses[0].body.is_none());
    assert_eq!(small.response_bytes_in_use(), 0);

    let fits = bridge(KEPT)
        .send_batch(gets(&url, 1), None)
        .await
        .expect("batch");
    assert!(fits.responses[0].ok, "exactly KEPT bytes are enough");
}

#[test]
fn the_default_budget_is_256_mib() {
    assert_eq!(
        OutboundHttpPolicy::default().max_total_response_bytes,
        256 * 1024 * 1024
    );
    assert_eq!(
        bridge_laravel_http::DEFAULT_MAX_TOTAL_RESPONSE_BYTES,
        256 * 1024 * 1024
    );
}

#[tokio::test]
async fn non_utf8_lossy_expansion_is_rejected_against_max_response_body_bytes() {
    let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
    let addr = listener.local_addr().expect("addr");
    tokio::spawn(async move {
        if let Ok((mut socket, _)) = listener.accept().await {
            let mut buf = vec![0u8; 4096];
            let _ = socket.read(&mut buf).await;
            // 4000 bytes of 0xFF expand 3x to 12000 bytes under UTF-8 lossy conversion.
            let raw = vec![0xffu8; 4000];
            let head = format!(
                "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                raw.len()
            );
            let _ = socket.write_all(head.as_bytes()).await;
            let _ = socket.write_all(&raw).await;
        }
    });

    let policy = OutboundHttpPolicy {
        max_response_body_bytes: 8000,
        ..OutboundHttpPolicy::default()
    };
    let bridge = LaravelHttpBridge::with_policy(5_000, 1_000, "test", policy);
    let out = bridge
        .send_batch(gets(&format!("http://{addr}/"), 1), None)
        .await
        .expect("batch");
    assert!(!out.responses[0].ok);
    assert_eq!(
        out.responses[0].error_kind.as_deref(),
        Some("response_too_large")
    );
    assert_eq!(bridge.response_bytes_in_use(), 0);
}

#[tokio::test]
async fn oversized_response_headers_are_budgeted_and_rejected() {
    let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
    let addr = listener.local_addr().expect("addr");
    tokio::spawn(async move {
        if let Ok((mut socket, _)) = listener.accept().await {
            let mut buf = vec![0u8; 4096];
            let _ = socket.read(&mut buf).await;
            let big_val = "h".repeat(4096);
            let head = format!(
                "HTTP/1.1 200 OK\r\nX-Big: {big_val}\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok"
            );
            let _ = socket.write_all(head.as_bytes()).await;
        }
    });

    // Budget smaller than the 4 KiB header's budgeted footprint (~8.2 KiB).
    let bridge = bridge(2048);
    let out = bridge
        .send_batch(gets(&format!("http://{addr}/"), 1), None)
        .await
        .expect("batch");
    assert!(!out.responses[0].ok);
    assert_eq!(
        out.responses[0].error_kind.as_deref(),
        Some("response_budget_exceeded")
    );
    assert_eq!(bridge.response_bytes_in_use(), 0);
}
