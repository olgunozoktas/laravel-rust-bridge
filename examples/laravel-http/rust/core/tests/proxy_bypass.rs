//! A policy-checked client must connect to the target itself, never through a system proxy: through a proxy the
//! policy's DNS resolver would check only the proxy's address. This file is its own test process, so the proxy
//! variables set here reach no other test.

use std::collections::BTreeMap;
use std::time::Duration;

use bridge_laravel_http::{HttpBatchItem, LaravelHttpBridge, OutboundHttpPolicy};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;

#[test]
fn hardening_policy_client_ignores_the_system_proxy() {
    // SAFETY: the only test in this process, and no other thread runs yet.
    unsafe {
        for name in ["HTTP_PROXY", "http_proxy", "ALL_PROXY", "all_proxy"] {
            std::env::set_var(name, "http://127.0.0.1:9");
        }
        std::env::remove_var("NO_PROXY");
        std::env::remove_var("no_proxy");
    }

    let runtime = tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
        .unwrap();
    runtime.block_on(async {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        tokio::spawn(async move {
            while let Ok((mut socket, _)) = listener.accept().await {
                let mut buf = vec![0u8; 4096];
                let _ = socket.read(&mut buf).await;
                let _ = socket
                    .write_all(
                        b"HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: close\r\n\r\ndirect",
                    )
                    .await;
            }
        });

        // An allowlist makes the policy active without blocking the loopback test server.
        let policy = OutboundHttpPolicy {
            allowed_hosts: vec!["127.0.0.1".to_owned()],
            ..OutboundHttpPolicy::default()
        };
        let bridge = LaravelHttpBridge::with_policy(3_000, 1_000, "test", policy);
        let items = vec![HttpBatchItem {
            key: "a".to_owned(),
            method: "GET".to_owned(),
            url: format!("http://{addr}/"),
            headers: BTreeMap::new(),
            body: None,
            content_type: None,
            timeout_ms: Some(2_000),
        }];
        let out = tokio::time::timeout(Duration::from_secs(5), bridge.send_batch(items, None))
            .await
            .unwrap()
            .unwrap();
        let item = &out.responses[0];
        assert!(
            item.ok,
            "the request went to the proxy: {:?} {:?}",
            item.error_kind, item.error_message
        );
        assert_eq!(item.body.as_deref(), Some("direct"));
    });
}
