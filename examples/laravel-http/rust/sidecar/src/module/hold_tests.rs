//! Unit tests of the adapter's reply hold: a batch's bodies stay in the shared response budget until the server
//! drops the hold (after it has written the reply).

use serde_json::json;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;

use super::*;

const BODY: usize = 32 * 1024;

/// Answers every request with a `BODY`-byte body of `x`.
async fn body_server() -> String {
    let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
    let addr = listener.local_addr().expect("addr");
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = listener.accept().await {
            tokio::spawn(async move {
                let mut buf = vec![0u8; 8192];
                let _ = socket.read(&mut buf).await;
                let head = format!(
                    "HTTP/1.1 200 OK\r\nContent-Length: {BODY}\r\nConnection: close\r\n\r\n"
                );
                let _ = socket.write_all(head.as_bytes()).await;
                let _ = socket.write_all(&vec![b'x'; BODY]).await;
            });
        }
    });
    format!("http://{addr}/")
}

#[tokio::test]
async fn send_batch_returns_a_hold_that_keeps_the_bodies_in_the_budget() {
    let url = body_server().await;
    let bridge = LaravelHttpBridge::new(5_000, 1_000, "HoldTest/1");
    let module = LaravelHttpModule::new(bridge.clone());

    let payload = json!({"requests": [{"key": "a", "url": format!("{url}a")}, {"key": "b", "url": format!("{url}b")}]});
    let (result, hold) = module.handle_held("send_batch", payload).await;
    let value = result.expect("batch");
    assert_eq!(value["responses"][0]["ok"], true);
    assert_eq!(value["responses"][1]["ok"], true);
    assert!(hold.is_some());
    // Each response counts its headers (76 B for content-length + connection) + body + JSON value & text copies.
    assert_eq!(bridge.response_bytes_in_use(), 2 * (76 + 2 * BODY + 2));

    drop(hold);
    assert_eq!(bridge.response_bytes_in_use(), 0);
}

#[tokio::test]
async fn handle_gives_the_bytes_back_when_it_returns() {
    let url = body_server().await;
    let bridge = LaravelHttpBridge::new(5_000, 1_000, "HoldTest/1");
    let module = LaravelHttpModule::new(bridge.clone());

    let value = module
        .handle(
            "send_batch",
            json!({"requests": [{"key": "a", "url": format!("{url}a")}]}),
        )
        .await
        .expect("batch");
    assert_eq!(value["responses"][0]["ok"], true);
    assert_eq!(bridge.response_bytes_in_use(), 0);
}

#[tokio::test]
async fn refusals_return_no_hold() {
    let module = LaravelHttpModule::new(LaravelHttpBridge::new(1_000, 500, "HoldTest/1"));
    for (action, payload) in [
        ("delete_everything", json!({})),
        ("send_batch", json!({"requests": "no"})),
        ("send_batch", json!({"requests": []})),
    ] {
        let (result, hold) = module.handle_held(action, payload).await;
        assert!(result.is_err(), "{action}");
        assert!(hold.is_none(), "{action}");
    }
}

#[tokio::test]
async fn v080_handle_raw_held_eliminates_value_dom_and_preserves_budget_hold() {
    let url = body_server().await;
    let bridge = LaravelHttpBridge::new(5_000, 1_000, "RawHoldTest/1");
    let module = LaravelHttpModule::new(bridge.clone());

    let raw_str =
        format!(r#"{{"requests":[{{"key":"a","url":"{url}a"}},{{"key":"b","url":"{url}b"}}]}}"#);
    let raw_payload: &serde_json::value::RawValue =
        serde_json::from_str(&raw_str).expect("valid raw json");

    let (result, hold) = module
        .handle_raw_held("send_batch", raw_payload)
        .expect("LaravelHttpModule opts into handle_raw_held")
        .await;
    let raw_out = result.expect("raw batch ok");
    let decoded: serde_json::Value = serde_json::from_str(raw_out.get()).expect("valid json");
    assert_eq!(decoded["responses"][0]["ok"], true);
    assert_eq!(decoded["responses"][1]["ok"], true);
    assert!(hold.is_some());
    assert_eq!(bridge.response_bytes_in_use(), 2 * (76 + 2 * BODY + 2));

    drop(hold);
    assert_eq!(bridge.response_bytes_in_use(), 0);

    // handle_raw releases budget immediately on return
    let raw_single = module
        .handle_raw("send_batch", raw_payload)
        .await
        .expect("handle_raw ok");
    let decoded_single: serde_json::Value =
        serde_json::from_str(raw_single.get()).expect("valid json");
    assert_eq!(decoded_single["responses"][0]["ok"], true);
    assert_eq!(bridge.response_bytes_in_use(), 0);
}

/// Answers every request with the supplied fixed byte slice.
async fn fixed_body_server(body: Vec<u8>) -> String {
    let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
    let addr = listener.local_addr().expect("addr");
    let body = std::sync::Arc::new(body);
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = listener.accept().await {
            let body = std::sync::Arc::clone(&body);
            tokio::spawn(async move {
                let mut buf = vec![0u8; 8192];
                let _ = socket.read(&mut buf).await;
                let head = format!(
                    "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                    body.len()
                );
                let _ = socket.write_all(head.as_bytes()).await;
                let _ = socket.write_all(&body).await;
            });
        }
    });
    format!("http://{addr}/")
}

#[tokio::test]
async fn v0170_wave49_bounded_serialization_fails_fast_and_releases_budget() {
    // 1. Raw body > max_response_bytes fails fast with RESPONSE_TOO_LARGE and releases budget.
    let url = body_server().await;
    let bridge = LaravelHttpBridge::new(5_000, 1_000, "BoundedTest/1");
    let module = LaravelHttpModule::with_max_response_bytes(bridge.clone(), 4096);
    assert_eq!(module.max_response_bytes(), 4096);

    let raw_str = format!(r#"{{"requests":[{{"key":"a","url":"{url}a"}}]}}"#);
    let raw_payload: &serde_json::value::RawValue =
        serde_json::from_str(&raw_str).expect("valid raw json");

    let (raw_res, raw_hold) = module
        .handle_raw_held("send_batch", raw_payload)
        .expect("opts into handle_raw_held")
        .await;
    let err = raw_res.expect_err("oversized batch must fail fast");
    assert_eq!(err.code, "RESPONSE_TOO_LARGE");
    assert!(raw_hold.is_none());
    assert_eq!(bridge.response_bytes_in_use(), 0);

    // Non-raw handle_held also fails fast and drops hold.
    let (val_res, val_hold) = module
        .handle_held(
            "send_batch",
            json!({"requests": [{"key": "a", "url": format!("{url}a")}]}),
        )
        .await;
    let val_err = val_res.expect_err("oversized batch must fail fast in handle_held");
    assert_eq!(val_err.code, "RESPONSE_TOO_LARGE");
    assert!(val_hold.is_none());
    assert_eq!(bridge.response_bytes_in_use(), 0);

    // 2. Body whose raw length (1024 B) is below max_response_bytes (4096 B) but whose
    //    JSON-escaped length (6144 B of `\u0001`) exceeds max_response_bytes fails fast cleanly.
    let esc_url = fixed_body_server(vec![0x01; 1024]).await;
    let esc_raw_str = format!(r#"{{"requests":[{{"key":"esc","url":"{esc_url}esc"}}]}}"#);
    let esc_payload: &serde_json::value::RawValue =
        serde_json::from_str(&esc_raw_str).expect("valid raw json");
    let (esc_res, esc_hold) = module
        .handle_raw_held("send_batch", esc_payload)
        .expect("opts into handle_raw_held")
        .await;
    let esc_err = esc_res.expect_err("6x JSON-escaped body must fail fast");
    assert_eq!(esc_err.code, "RESPONSE_TOO_LARGE");
    assert!(esc_hold.is_none());
    assert_eq!(bridge.response_bytes_in_use(), 0);

    // 3. Body that fits inside max_response_bytes succeeds cleanly.
    let small_url = fixed_body_server(b"hello \"world\"".to_vec()).await;
    let small_raw_str = format!(r#"{{"requests":[{{"key":"ok","url":"{small_url}ok"}}]}}"#);
    let small_payload: &serde_json::value::RawValue =
        serde_json::from_str(&small_raw_str).expect("valid raw json");
    let (ok_res, ok_hold) = module
        .handle_raw_held("send_batch", small_payload)
        .expect("opts into handle_raw_held")
        .await;
    let ok_raw = ok_res.expect("small batch fits");
    assert!(ok_raw.get().len() <= 4096);
    assert!(ok_hold.is_some());
    drop(ok_hold);
    assert_eq!(bridge.response_bytes_in_use(), 0);

    // 4. Direct BoundedJsonWriter boundary & capacity cap check (no 2x doubling past limit).
    let mut buf = Vec::with_capacity(64);
    let mut writer = BoundedJsonWriter::new(&mut buf, 512);
    writer.write_all(&[b'a'; 512]).expect("exact limit fits");
    assert!(!writer.exceeded);
    assert!(writer.buf.capacity() <= 512);
    assert!(writer.write_all(b"b").is_err());
    assert!(writer.exceeded);
}
