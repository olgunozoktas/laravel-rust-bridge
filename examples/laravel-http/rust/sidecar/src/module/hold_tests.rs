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
