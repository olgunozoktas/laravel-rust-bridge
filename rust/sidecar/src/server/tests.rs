//! Unit tests of the sidecar server: bind policy, connection handling and Unix socket files.

use tokio::io::{AsyncReadExt, AsyncWriteExt};

use super::*;

#[test]
fn enforces_fail_closed_tcp_bind_policy() {
    assert!(validate_tcp_bind_policy("127.0.0.1:7878", false, false).is_ok());
    assert!(validate_tcp_bind_policy("[::1]:7878", false, false).is_ok());
    assert!(validate_tcp_bind_policy("localhost:7878", false, false).is_ok());
    assert!(validate_tcp_bind_policy("0.0.0.0:7878", false, false).is_err());
    assert!(validate_tcp_bind_policy("10.0.0.5:7878", false, false).is_err());
    assert!(validate_tcp_bind_policy("0.0.0.0:7878", true, false).is_ok());
    assert!(validate_tcp_bind_policy("0.0.0.0:7878", false, true).is_ok());
}

use crate::auth::AuthGuard;

/// Writes `input` to a fresh connection, closes the write side, and returns every response line.
async fn exchange(auth: AuthGuard, input: &str) -> Vec<String> {
    let registry = Arc::new(ModuleRegistry::new(auth, serde_json::json!({})));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(2),
        shutdown_rx,
    ));
    client.write_all(input.as_bytes()).await.unwrap();
    client.shutdown().await.unwrap();
    let mut text = String::new();
    client.read_to_string(&mut text).await.unwrap();
    task.await.unwrap().unwrap();
    text.lines().map(str::to_owned).collect()
}

const HEALTH: &str = "{\"id\":\"x\",\"module\":\"system\",\"action\":\"health\"}\n";

#[tokio::test]
async fn hardening_http_request_gets_one_error_and_its_body_never_runs() {
    let request = format!(
        "POST / HTTP/1.1\r\nHost: 127.0.0.1:7878\r\nContent-Type: text/plain\r\nContent-Length: {}\r\n\r\n{HEALTH}",
        HEALTH.len()
    );
    let lines = exchange(AuthGuard::disabled(), &request).await;
    assert_eq!(lines.len(), 1, "expected one reply, got {lines:?}");
    assert!(lines[0].contains("MALFORMED_JSON"));
    assert!(!lines.iter().any(|line| line.contains("\"ok\":true")));
}

#[tokio::test]
async fn hardening_valid_frames_still_run_on_one_connection() {
    let lines = exchange(AuthGuard::disabled(), &format!("{HEALTH}\n{HEALTH}")).await;
    assert_eq!(lines.len(), 2, "got {lines:?}");
    assert!(
        lines
            .iter()
            .all(|line| line.contains("\"id\":\"x\"") && line.contains("\"ok\":true"))
    );
}

#[tokio::test]
async fn pipelined_frames_get_their_replies_in_order_on_one_stream() {
    // The reader and the writer share one `BufReader`: frames sent in one write must each get one reply, in order.
    let input: String = (1..=5)
        .map(|n| format!("{{\"id\":\"p{n}\",\"module\":\"system\",\"action\":\"health\"}}\n"))
        .collect();
    let lines = exchange(AuthGuard::disabled(), &input).await;
    let ids: Vec<String> = lines
        .iter()
        .map(|line| {
            let value: serde_json::Value = serde_json::from_str(line).unwrap();
            assert_eq!(value["ok"], serde_json::json!(true), "{line}");
            value["id"].as_str().unwrap().to_owned()
        })
        .collect();
    assert_eq!(ids, ["p1", "p2", "p3", "p4", "p5"]);
}

#[tokio::test]
async fn hardening_blank_lines_close_the_connection() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(30),
        shutdown_rx,
    ));
    // The write side stays open: only the blank-line limit can end the connection before the 30 s idle timeout.
    client
        .write_all(
            "\n".repeat(usize::from(MAX_CONSECUTIVE_BLANK_LINES))
                .as_bytes(),
        )
        .await
        .unwrap();
    let ended = tokio::time::timeout(Duration::from_secs(2), task).await;
    assert!(
        ended.is_ok(),
        "the connection stayed open after {MAX_CONSECUTIVE_BLANK_LINES} blank lines"
    );
    let mut text = String::new();
    client.read_to_string(&mut text).await.unwrap();
    assert!(text.is_empty());
}

#[cfg(unix)]
fn socket_dir(name: &str) -> PathBuf {
    // A short, relative path (cargo runs tests in the package folder): a Unix socket path must be shorter
    // than SUN_LEN (104 bytes on macOS), also inside a deep copy of the repository.
    let dir = PathBuf::from("../../target/sts").join(name);
    std::fs::create_dir_all(&dir).unwrap();
    let _ = std::fs::remove_file(dir.join("s.sock"));
    dir
}

#[cfg(unix)]
#[tokio::test]
async fn hardening_stale_socket_file_is_removed() {
    let path = socket_dir("stale").join("s.sock");
    drop(std::os::unix::net::UnixListener::bind(&path).unwrap());
    assert!(
        path.exists(),
        "a dropped std listener leaves its socket file"
    );
    clear_stale_socket(&path).await.unwrap();
    assert!(!path.exists());
}

#[cfg(unix)]
#[tokio::test]
async fn hardening_live_socket_is_refused() {
    let path = socket_dir("live").join("s.sock");
    let listener = std::os::unix::net::UnixListener::bind(&path).unwrap();
    let error = clear_stale_socket(&path).await.unwrap_err();
    assert_eq!(error.kind(), io::ErrorKind::AddrInUse);
    assert!(path.exists());
    drop(listener);
    let _ = std::fs::remove_file(&path);
}

#[cfg(unix)]
#[tokio::test]
async fn hardening_regular_file_is_refused() {
    let path = socket_dir("file").join("s.sock");
    std::fs::write(&path, b"not a socket").unwrap();
    let error = clear_stale_socket(&path).await.unwrap_err();
    assert_eq!(error.kind(), io::ErrorKind::AlreadyExists);
    assert!(path.exists());
    let _ = std::fs::remove_file(&path);
}

#[cfg(unix)]
#[test]
fn hardening_socket_file_guard_removes_own_inode_only() {
    let path = socket_dir("guard").join("s.sock");
    let listener = std::os::unix::net::UnixListener::bind(&path).unwrap();
    let guard = SocketFileGuard::new(path.clone()).unwrap();
    drop(guard);
    assert!(!path.exists());
    drop(listener);

    // If another process replaces the path with a new inode, the old guard must NOT unlink it.
    let listener1 = std::os::unix::net::UnixListener::bind(&path).unwrap();
    let guard1 = SocketFileGuard::new(path.clone()).unwrap();
    let replacement = socket_dir("guard").join("s2.sock");
    let _ = std::fs::remove_file(&replacement);
    let listener2 = std::os::unix::net::UnixListener::bind(&replacement).unwrap();
    std::fs::rename(&replacement, &path).unwrap();
    drop(guard1);
    assert!(
        path.exists(),
        "guard must not unlink a replacement socket with a different inode"
    );
    drop(listener1);
    drop(listener2);
    let _ = std::fs::remove_file(&path);
}

#[tokio::test]
async fn hardening_a_wrong_token_is_refused_on_the_envelope_before_the_payload_is_parsed() {
    // 200 levels of nesting exceed serde_json's recursion limit for a `Value`: a server that parsed the payload
    // before the token check would answer MALFORMED_JSON and close the connection.
    let deep = format!("{}{}", "[".repeat(200), "]".repeat(200));
    let frame = format!(
        "{{\"id\":\"d\",\"module\":\"system\",\"action\":\"health\",\"auth_token\":\"wrong\",\"payload\":{deep}}}\n"
    );
    let health =
        "{\"id\":\"h\",\"module\":\"system\",\"action\":\"health\",\"auth_token\":\"s3cret\"}\n";

    let lines = exchange(
        AuthGuard::with_token("s3cret".to_owned()),
        &format!("{frame}{health}"),
    )
    .await;

    assert_eq!(lines.len(), 2, "got {lines:?}");
    assert!(
        lines[0].contains("\"id\":\"d\"") && lines[0].contains("UNAUTHORIZED"),
        "{}",
        lines[0]
    );
    assert!(
        lines[1].contains("\"id\":\"h\"") && lines[1].contains("\"ok\":true"),
        "{}",
        lines[1]
    );
}

#[test]
fn validate_bound_tcp_addr_rejects_non_loopback_without_auth() {
    use std::net::{IpAddr, Ipv4Addr, Ipv6Addr, SocketAddr};

    let v4_loopback = SocketAddr::new(IpAddr::V4(Ipv4Addr::LOCALHOST), 7878);
    let v6_loopback = SocketAddr::new(IpAddr::V6(Ipv6Addr::LOCALHOST), 7878);
    let public_ip = SocketAddr::new(IpAddr::V4(Ipv4Addr::new(10, 0, 0, 5)), 7878);
    let unspecified = SocketAddr::new(IpAddr::V4(Ipv4Addr::UNSPECIFIED), 7878);

    assert!(validate_bound_tcp_addr(v4_loopback, false, false).is_ok());
    assert!(validate_bound_tcp_addr(v6_loopback, false, false).is_ok());
    assert!(validate_bound_tcp_addr(public_ip, false, false).is_err());
    assert!(validate_bound_tcp_addr(unspecified, false, false).is_err());
    assert!(validate_bound_tcp_addr(public_ip, true, false).is_ok());
    assert!(validate_bound_tcp_addr(public_ip, false, true).is_ok());
}

#[tokio::test]
async fn watch_shutdown_wakes_idle_persistent_connection_immediately() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(60),
        shutdown_rx,
    ));

    // Complete one RPC so the socket sits idle waiting for the next request.
    client.write_all(HEALTH.as_bytes()).await.unwrap();
    let mut buf = vec![0u8; 4096];
    let n = client.read(&mut buf).await.unwrap();
    assert!(
        std::str::from_utf8(&buf[..n])
            .unwrap()
            .contains("\"ok\":true")
    );

    // Broadcast shutdown: idle socket must exit promptly (< 500 ms), not stall for 60s / 5s.
    let started = std::time::Instant::now();
    shutdown_tx
        .send(Some(tokio::time::Instant::now() + GRACEFUL_DRAIN_TIMEOUT))
        .unwrap();
    let ended = tokio::time::timeout(Duration::from_millis(500), task).await;
    assert!(
        ended.is_ok(),
        "idle connection stalled on shutdown for {:?}",
        started.elapsed()
    );
}

#[tokio::test]
async fn unauthorized_frame_does_not_reset_consecutive_blank_lines() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::with_token("s3cret".to_owned()),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(30),
        shutdown_rx,
    ));

    // Send 15 blank lines, then 1 UNAUTHORIZED frame, then 1 more blank line (= 16 total blank lines).
    // Because UNAUTHORIZED must NOT reset `consecutive_blank_lines`, the 16th blank line closes the socket.
    let mut payload = "\n".repeat(usize::from(MAX_CONSECUTIVE_BLANK_LINES - 1));
    payload.push_str(
        "{\"id\":\"u1\",\"module\":\"system\",\"action\":\"health\",\"auth_token\":\"wrong\"}\n\n",
    );
    client.write_all(payload.as_bytes()).await.unwrap();

    let ended = tokio::time::timeout(Duration::from_secs(2), task).await;
    assert!(
        ended.is_ok(),
        "UNAUTHORIZED must not reset consecutive_blank_lines"
    );
}

#[tokio::test]
async fn v060_aborts_incomplete_partial_line_immediately_on_watch_shutdown() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(60),
        shutdown_rx,
    ));

    // Write an incomplete partial line without a trailing '\n' and keep socket open.
    client
        .write_all(b"{\"id\":\"partial\",\"mod")
        .await
        .unwrap();
    tokio::time::sleep(Duration::from_millis(20)).await;

    let started = std::time::Instant::now();
    shutdown_tx
        .send(Some(tokio::time::Instant::now() + GRACEFUL_DRAIN_TIMEOUT))
        .unwrap();
    let ended = tokio::time::timeout(Duration::from_millis(500), task).await;
    assert!(
        ended.is_ok(),
        "partial line stalled shutdown for {:?}",
        started.elapsed()
    );
}

#[tokio::test]
async fn v060_enforces_server_max_response_bytes_and_prebind_loopback_check() {
    struct BigModule;
    impl crate::module::SidecarModule for BigModule {
        fn name(&self) -> &'static str {
            "big"
        }
        fn actions(&self) -> &'static [&'static str] {
            &["blob"]
        }
        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async { Ok(serde_json::json!({"data": "x".repeat(4096)})) })
        }
    }

    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({})).register(BigModule),
    );
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection_with_limit(
        server,
        registry,
        Duration::from_secs(5),
        shutdown_rx,
        512,
    ));

    client
        .write_all(b"{\"id\":\"b1\",\"module\":\"big\",\"action\":\"blob\"}\n")
        .await
        .unwrap();
    client.shutdown().await.unwrap();

    let mut reply = String::new();
    client.read_to_string(&mut reply).await.unwrap();
    task.await.unwrap().unwrap();

    let decoded: serde_json::Value = serde_json::from_str(reply.trim()).expect("valid JSON");
    assert_eq!(decoded["id"], "b1");
    assert_eq!(decoded["ok"], false);
    assert_eq!(decoded["error"]["code"], "RESPONSE_TOO_LARGE");

    // Pre-bind resolution & loopback enforcement before TcpListener::bind().
    assert!(
        resolve_and_validate_tcp_addrs("127.0.0.1:0", false, false)
            .await
            .is_ok()
    );
    let denied = resolve_and_validate_tcp_addrs("0.0.0.0:0", false, false)
        .await
        .expect_err("0.0.0.0 without auth must fail before bind");
    assert_eq!(denied.kind(), io::ErrorKind::PermissionDenied);

    // effective_write_timeout_ms clamping
    assert_eq!(effective_write_timeout_ms(60_000, 5_000), 5_000);
    assert_eq!(effective_write_timeout_ms(2_000, 5_000), 2_000);
}

#[tokio::test]
async fn v070_dropped_shutdown_sender_exits_cleanly_without_busy_spin() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(60),
        shutdown_rx,
    ));

    // Complete one RPC so the connection is idle waiting inside select! on shutdown.changed().
    client.write_all(HEALTH.as_bytes()).await.unwrap();
    let mut buf = vec![0u8; 4096];
    let n = client.read(&mut buf).await.unwrap();
    assert!(
        std::str::from_utf8(&buf[..n])
            .unwrap()
            .contains("\"ok\":true")
    );

    // Drop shutdown_tx WITHOUT sending Some(deadline): connection must treat Err(_) as shutdown and exit immediately.
    drop(shutdown_tx);
    let ended = tokio::time::timeout(Duration::from_millis(500), task).await;
    assert!(
        ended.is_ok(),
        "dropped watch::Sender must exit immediately without busy-spinning"
    );
    ended.unwrap().unwrap().unwrap();
}

#[tokio::test]
async fn v070_global_drain_deadline_caps_post_rpc_flush_on_stalled_peer() {
    struct SlowBigModule;
    impl crate::module::SidecarModule for SlowBigModule {
        fn name(&self) -> &'static str {
            "slow"
        }
        fn actions(&self) -> &'static [&'static str] {
            &["run"]
        }
        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async {
                tokio::time::sleep(Duration::from_millis(120)).await;
                Ok(serde_json::json!({"blob": "x".repeat(32 * 1024)}))
            })
        }
    }

    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({})).register(SlowBigModule),
    );
    // Tiny 256-byte duplex buffer so flushing the 32 KiB reply blocks when client stops reading.
    let (mut client, server) = tokio::io::duplex(256);
    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(30),
        shutdown_rx,
    ));

    client
        .write_all(b"{\"id\":\"s1\",\"module\":\"slow\",\"action\":\"run\"}\n")
        .await
        .unwrap();
    tokio::time::sleep(Duration::from_millis(20)).await;

    // Broadcast a short global drain deadline (220 ms from now) while the RPC is in flight.
    // The RPC finishes ~100 ms later and must flush under only the remaining ~120 ms (NOT a fresh 5s window).
    let global_deadline = tokio::time::Instant::now() + Duration::from_millis(220);
    shutdown_tx.send(Some(global_deadline)).unwrap();

    let started = std::time::Instant::now();
    let ended = tokio::time::timeout(Duration::from_millis(700), task).await;
    assert!(
        ended.is_ok(),
        "post-RPC flush ignored global drain deadline and stalled for {:?}",
        started.elapsed()
    );
    // Keep client alive until after assertion so write stalled due to deadline rather than broken pipe.
    drop(client);
}

#[tokio::test]
async fn v070_fallback_response_frame_never_exceeds_max_response_bytes() {
    struct OversizedModule;
    impl crate::module::SidecarModule for OversizedModule {
        fn name(&self) -> &'static str {
            "over"
        }
        fn actions(&self) -> &'static [&'static str] {
            &["blob"]
        }
        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async { Ok(serde_json::json!({"data": "z".repeat(2048)})) })
        }
    }

    // Even when a caller passes a tiny limit (< 512) and a pathological 128-byte control-char ID
    // (which escapes to 768 JSON bytes, exceeding 512), BoundedFrameWriter bounds the fallback frame <= 512.
    assert_eq!(effective_max_response_bytes(0), MIN_MAX_RESPONSE_BYTES);
    assert_eq!(effective_max_response_bytes(128), MIN_MAX_RESPONSE_BYTES);
    assert_eq!(effective_max_response_bytes(512), 512);
    assert_eq!(effective_max_response_bytes(4096), 4096);

    assert_eq!(effective_max_connections(0), 1);
    assert_eq!(effective_max_connections(256), 256);
    assert_eq!(effective_max_connections(usize::MAX), MAX_CONNECTIONS);

    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({})).register(OversizedModule),
    );
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection_with_limit(
        server,
        registry,
        Duration::from_secs(5),
        shutdown_rx,
        128, // floored to MIN_MAX_RESPONSE_BYTES (512)
    ));

    // 128 bytes of '\u{0001}' escapes to 768 bytes in JSON, which exceeds 512 bytes if echoed raw.
    let escaped_id = "\\u0001".repeat(128);
    let frame = format!("{{\"id\":\"{escaped_id}\",\"module\":\"over\",\"action\":\"blob\"}}\n");
    client.write_all(frame.as_bytes()).await.unwrap();
    client.shutdown().await.unwrap();

    let mut reply = String::new();
    client.read_to_string(&mut reply).await.unwrap();
    task.await.unwrap().unwrap();

    assert!(
        reply.len() <= MIN_MAX_RESPONSE_BYTES,
        "fallback frame ({} bytes) exceeded limit {}",
        reply.len(),
        MIN_MAX_RESPONSE_BYTES
    );
    let decoded: serde_json::Value = serde_json::from_str(reply.trim()).expect("valid JSON");
    assert_eq!(decoded["ok"], false);
    assert_eq!(decoded["error"]["code"], "RESPONSE_TOO_LARGE");
}

#[cfg(unix)]
#[test]
fn v070_unix_socket_bind_lock_serializes_concurrent_acquirers() {
    let path = socket_dir("flock").join("s.sock");
    let lock1 = UnixSocketBindLock::acquire(&path).expect("first lock succeeds");
    let err = UnixSocketBindLock::acquire(&path)
        .err()
        .expect("second lock must fail while first holds flock");
    assert_eq!(err.kind(), io::ErrorKind::AddrInUse);
    drop(lock1);

    let lock2 = UnixSocketBindLock::acquire(&path).expect("lock succeeds after release");
    drop(lock2);
    let _ = std::fs::remove_file(socket_lock_path(&path));
}

#[tokio::test]
async fn v080_oversized_multibyte_utf8_emits_frame_too_large_and_invalid_utf8_emits_malformed_json()
{
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));

    // 1. Frame whose (MAX_LINE_BYTES - 1) ASCII bytes + 3-byte UTF-8 '€' crosses MAX_LINE_BYTES mid-codepoint.
    {
        let (mut client, server) = tokio::io::duplex(256 * 1024);
        let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
        let task = tokio::spawn(handle_connection(
            server,
            Arc::clone(&registry),
            Duration::from_secs(5),
            shutdown_rx,
        ));

        let writer = tokio::spawn(async move {
            let chunk = vec![b'a'; 64 * 1024];
            let mut remaining = MAX_LINE_BYTES - 1;
            while remaining > 0 {
                let n = remaining.min(chunk.len());
                if client.write_all(&chunk[..n]).await.is_err() {
                    break;
                }
                remaining -= n;
            }
            let _ = client.write_all("€\n".as_bytes()).await;
            let _ = client.shutdown().await;
            let mut reply = String::new();
            let _ = client.read_to_string(&mut reply).await;
            reply
        });

        let reply = writer.await.unwrap();
        task.await.unwrap().unwrap();
        let decoded: serde_json::Value = serde_json::from_str(reply.trim()).expect("valid JSON");
        assert_eq!(decoded["ok"], false);
        assert_eq!(decoded["error"]["code"], "FRAME_TOO_LARGE");
    }

    // 2. Invalid UTF-8 within MAX_LINE_BYTES emits MALFORMED_JSON cleanly.
    {
        let (mut client, server) = tokio::io::duplex(4096);
        let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
        let task = tokio::spawn(handle_connection(
            server,
            Arc::clone(&registry),
            Duration::from_secs(5),
            shutdown_rx,
        ));

        client.write_all(b"\xff\xfe\xfd\n").await.unwrap();
        client.shutdown().await.unwrap();

        let mut reply = String::new();
        client.read_to_string(&mut reply).await.unwrap();
        task.await.unwrap().unwrap();
        let decoded: serde_json::Value = serde_json::from_str(reply.trim()).expect("valid JSON");
        assert_eq!(decoded["ok"], false);
        assert_eq!(decoded["error"]["code"], "MALFORMED_JSON");
    }
}

#[tokio::test]
async fn v080_dispatch_is_bounded_by_drain_deadline_during_shutdown() {
    struct SlowModule;

    impl crate::module::SidecarModule for SlowModule {
        fn name(&self) -> &'static str {
            "slow"
        }
        fn actions(&self) -> &'static [&'static str] {
            &["sleep"]
        }
        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async {
                tokio::time::sleep(Duration::from_secs(30)).await;
                Ok(serde_json::json!({"ok": true}))
            })
        }
    }

    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({})).register(SlowModule),
    );
    let (mut client, server) = tokio::io::duplex(4096);
    let (shutdown_tx, shutdown_rx) =
        tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(30),
        shutdown_rx,
    ));

    client
        .write_all(b"{\"id\":\"s1\",\"module\":\"slow\",\"action\":\"sleep\"}\n")
        .await
        .unwrap();

    // Allow slow RPC to enter dispatch, then trigger shutdown with a 150 ms drain deadline.
    tokio::time::sleep(Duration::from_millis(50)).await;
    let started = tokio::time::Instant::now();
    let _ = shutdown_tx.send(Some(started + Duration::from_millis(150)));

    tokio::time::timeout(Duration::from_secs(2), task)
        .await
        .expect("connection must exit promptly at drain_deadline")
        .unwrap()
        .unwrap();
    assert!(started.elapsed() < Duration::from_secs(1));
}

#[cfg(unix)]
#[test]
fn v080_unix_socket_bind_lock_rejects_symlink_and_enforces_0600_via_fchmod() {
    use std::os::unix::fs::{MetadataExt, PermissionsExt};

    // 1. Pre-existing symlink at `<socket>.lock` MUST be rejected (O_NOFOLLOW).
    let dir = socket_dir("symlink-lock");
    let sock_path = dir.join("s.sock");
    let lock_path = socket_lock_path(&sock_path);
    let target = dir.join("victim.txt");
    std::fs::write(&target, b"victim").unwrap();
    std::os::unix::fs::symlink(&target, &lock_path).unwrap();

    let err = UnixSocketBindLock::acquire(&sock_path)
        .err()
        .expect("symlink lock path must fail closed");
    assert_eq!(err.raw_os_error(), Some(libc::ELOOP));
    let _ = std::fs::remove_file(&lock_path);
    let _ = std::fs::remove_file(&target);

    // 2. Pre-existing regular lock file with permissive 0644 mode is tightened to 0600 via fchmod.
    std::fs::write(&lock_path, b"").unwrap();
    std::fs::set_permissions(&lock_path, std::fs::Permissions::from_mode(0o644)).unwrap();
    let lock = UnixSocketBindLock::acquire(&sock_path).expect("owned regular lock succeeds");
    let mode = std::fs::symlink_metadata(&lock_path).unwrap().mode() & 0o777;
    assert_eq!(mode, 0o600);
    drop(lock);
    let _ = std::fs::remove_file(&lock_path);

    // 3. bounded_frame_remaining_capacity contract sanity.
    assert_eq!(bounded_frame_remaining_capacity(512, 0), 511);
    assert_eq!(bounded_frame_remaining_capacity(512, 256), 255);
    assert_eq!(bounded_frame_remaining_capacity(512, 511), 0);
}

#[tokio::test]
async fn v090_raw_value_with_newlines_cannot_inject_ndjson_frames_and_bounded_writer_rejects_crlf()
{
    use serde_json::value::RawValue;

    struct PrettyRawModule;

    impl crate::module::SidecarModule for PrettyRawModule {
        fn name(&self) -> &'static str {
            "pretty"
        }
        fn actions(&self) -> &'static [&'static str] {
            &["inject"]
        }
        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async { unreachable!("handle_raw_held should be invoked") })
        }
        fn handle_raw<'a>(
            &'a self,
            _action: &'a str,
            _payload: &'a RawValue,
        ) -> crate::module::RawModuleFuture<'a> {
            // Pretty-printed JSON with raw \r\n and a nested object that resembles an injected frame.
            let pretty =
                "{\r\n  \"id\": \"forged\",\r\n  \"ok\": true,\n  \"result\": {\"spoofed\": 1}\n}";
            Box::pin(async move {
                RawValue::from_string(pretty.to_owned()).map_err(|e| crate::protocol::RpcError {
                    code: "SERIALIZATION_ERROR".to_owned(),
                    message: e.to_string(),
                })
            })
        }
        fn handle_raw_held<'a>(
            &'a self,
            action: &'a str,
            payload: &'a RawValue,
        ) -> Option<crate::module::HeldRawModuleFuture<'a>> {
            Some(Box::pin(async move {
                (self.handle_raw(action, payload).await, None)
            }))
        }
    }

    // 1. Direct BoundedFrameWriter check rejects any raw '\n' or '\r' inside WireResponse::Raw
    //    and leaves write_buf cleanly truncated to its prior length.
    for raw_with_nl in ["{\n\"a\":1}", "{\r\"a\":1}", "{\"a\":\r\n1}"] {
        let raw = RawValue::from_string(raw_with_nl.to_owned()).expect("valid JSON with CR/LF");
        let wire = crate::protocol::WireResponse::Raw(crate::protocol::RawRpcResponse {
            id: "r1".to_owned(),
            ok: true,
            result: raw,
        });
        let mut buf = b"prefix".to_vec();
        let err = super::connection::append_wire_response(&mut buf, &wire, 4096)
            .expect_err("BoundedFrameWriter must reject raw CR/LF bytes");
        assert_eq!(err.kind(), std::io::ErrorKind::InvalidData);
        assert_eq!(buf, b"prefix", "write_buf must be truncated on rejection");
    }

    // 2. End-to-end connection dispatch compacts pretty-printed RawValue into strictly ONE NDJSON line.
    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({})).register(PrettyRawModule),
    );
    let (mut client, server) = tokio::io::duplex(8192);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(5),
        shutdown_rx,
    ));

    client
        .write_all(b"{\"id\":\"real-1\",\"module\":\"pretty\",\"action\":\"inject\"}\n")
        .await
        .unwrap();
    client.shutdown().await.unwrap();

    let mut wire_bytes = Vec::new();
    client.read_to_end(&mut wire_bytes).await.unwrap();
    task.await.unwrap().unwrap();

    assert!(wire_bytes.ends_with(b"\n"), "NDJSON reply must end with LF");
    let lines: Vec<&[u8]> = wire_bytes
        .split(|&b| b == b'\n')
        .filter(|slice| !slice.is_empty())
        .collect();
    assert_eq!(
        lines.len(),
        1,
        "pretty-printed RawValue must NEVER emit >1 NDJSON line: {:?}",
        String::from_utf8_lossy(&wire_bytes)
    );
    assert!(
        !lines[0].contains(&b'\r'),
        "emitted NDJSON frame must not contain raw CR"
    );
    let decoded: serde_json::Value = serde_json::from_slice(lines[0]).expect("valid single JSON");
    assert_eq!(decoded["id"], "real-1");
    assert_eq!(decoded["ok"], true);
    assert_eq!(decoded["result"]["result"]["spoofed"], 1);
}

#[tokio::test]
async fn v090_zeroizing_buf_reader_and_line_buf_scrub_secrets_on_consume_and_clear() {
    use std::pin::Pin;
    use tokio::io::{AsyncBufRead, AsyncBufReadExt};

    let secret = b"TOP_SECRET_AUTH_TOKEN_9876543210\n";
    let mut reader = super::connection::ZeroizingBufReader::with_capacity(128, &secret[..], true);

    let filled = reader.fill_buf().await.unwrap();
    assert_eq!(filled, &secret[..]);
    assert!(
        reader
            .raw_backing_slice()
            .windows(b"TOP_SECRET".len())
            .any(|w| w == b"TOP_SECRET"),
        "secret present before consume"
    );

    Pin::new(&mut reader).consume(secret.len());
    assert!(
        reader.raw_backing_slice().iter().all(|&b| b == 0),
        "consumed bytes in ZeroizingBufReader backing slice must be volatile-zeroized"
    );

    // LineBuf growth and clear scrub bytes cleanly.
    let mut line_buf = super::connection::LineBuf::with_capacity(16, true);
    line_buf.extend_from_slice(b"SECRET_PART_1_");
    line_buf.extend_from_slice(b"SECRET_PART_2_FORCES_GROWTH");
    assert_eq!(
        &line_buf.inner,
        b"SECRET_PART_1_SECRET_PART_2_FORCES_GROWTH"
    );
    let old_len = line_buf.inner.len();
    line_buf.clear();
    assert!(line_buf.inner.is_empty());
    // Inspect still-allocated spare capacity (safe, defined Rust) to confirm volatile zeroization.
    let spare = &line_buf.inner.spare_capacity_mut()[..old_len];
    for byte in spare {
        assert_eq!(unsafe { byte.assume_init() }, 0);
    }
}

#[cfg(unix)]
#[test]
fn v090_socket_file_guard_drop_acquires_bind_lock_and_fails_closed_when_locked() {
    let dir = socket_dir("guard-lock");
    let sock_path = dir.join("s.sock");
    let lock_path = socket_lock_path(&sock_path);

    let _listener = std::os::unix::net::UnixListener::bind(&sock_path).unwrap();
    let guard = SocketFileGuard::new(sock_path.clone()).unwrap();

    // Hold the sibling `<socket>.lock` (simulating a restarting server inside bind critical section).
    let held_lock = UnixSocketBindLock::acquire(&sock_path).unwrap();
    drop(guard);
    assert!(
        sock_path.exists(),
        "SocketFileGuard::drop must NOT unlink when another holder owns UnixSocketBindLock"
    );
    drop(held_lock);

    // When unlocked, dropping SocketFileGuard acquires the lock, verifies (dev, ino), and unlinks.
    let guard2 = SocketFileGuard::new(sock_path.clone()).unwrap();
    drop(guard2);
    assert!(
        !sock_path.exists(),
        "SocketFileGuard::drop must unlink its own socket when lock is free"
    );
    let _ = std::fs::remove_file(&lock_path);
}

#[tokio::test]
async fn v090_invalid_request_id_closes_connection_immediately() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(4096);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(5),
        shutdown_rx,
    ));

    let oversized_id = "x".repeat(crate::protocol::MAX_REQUEST_ID_BYTES + 1);
    let bad_frame = format!(
        "{{\"id\":\"{oversized_id}\",\"module\":\"system\",\"action\":\"health\"}}\n\
         {{\"id\":\"r2\",\"module\":\"system\",\"action\":\"health\"}}\n"
    );
    client.write_all(bad_frame.as_bytes()).await.unwrap();

    let mut reply = String::new();
    client.read_to_string(&mut reply).await.unwrap();
    task.await.unwrap().unwrap();

    let lines: Vec<&str> = reply.lines().collect();
    assert_eq!(
        lines.len(),
        1,
        "connection must close after INVALID_REQUEST_ID without processing subsequent frames: {reply}"
    );
    let decoded: serde_json::Value = serde_json::from_str(lines[0]).expect("valid JSON");
    assert_eq!(decoded["id"], "");
    assert_eq!(decoded["ok"], false);
    assert_eq!(decoded["error"]["code"], "INVALID_REQUEST_ID");
}

struct SlowAuthModule {
    delay: Duration,
}

impl crate::SidecarModule for SlowAuthModule {
    fn name(&self) -> &'static str {
        "slow"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["work"]
    }

    fn handle<'a>(
        &'a self,
        _action: &'a str,
        _payload: serde_json::Value,
    ) -> crate::ModuleFuture<'a> {
        let delay = self.delay;
        Box::pin(async move {
            tokio::time::sleep(delay).await;
            Ok(serde_json::json!({"completed": true}))
        })
    }
}

struct Tier3OversizedModule;

impl crate::SidecarModule for Tier3OversizedModule {
    fn name(&self) -> &'static str {
        "over"
    }

    fn actions(&self) -> &'static [&'static str] {
        &["blob"]
    }

    fn handle<'a>(
        &'a self,
        _action: &'a str,
        _payload: serde_json::Value,
    ) -> crate::ModuleFuture<'a> {
        Box::pin(async { Ok(serde_json::json!({"blob": "x".repeat(4096)})) })
    }
}

#[tokio::test]
async fn v0100_slow_authenticated_first_rpc_exceeding_pre_auth_timeout_delivers_ok_response() {
    use tokio::io::AsyncBufReadExt;

    let registry = Arc::new(
        ModuleRegistry::new(
            AuthGuard::with_token("wave42-secret".to_owned()),
            serde_json::json!({}),
        )
        .register(SlowAuthModule {
            delay: Duration::from_millis(160),
        }),
    );

    let (mut client, server) = tokio::io::duplex(4096);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    // Simulate a first authenticated RPC that executes longer than pre_auth_timeout (60ms < 160ms)
    // while well within idle_timeout (5s).
    let task = tokio::spawn(super::connection::handle_connection_with_timeouts(
        server,
        registry,
        Duration::from_secs(5),
        Duration::from_millis(60),
        shutdown_rx,
        DEFAULT_MAX_RESPONSE_BYTES,
    ));

    let req1 = "{\"id\":\"first-slow\",\"module\":\"slow\",\"action\":\"work\",\"auth_token\":\"wave42-secret\"}\n";
    client.write_all(req1.as_bytes()).await.unwrap();

    // Read the first response line before closing — must succeed cleanly with ok: true!
    let mut reader = tokio::io::BufReader::new(client);
    let mut line1 = String::new();
    let n1 = tokio::time::timeout(Duration::from_secs(2), reader.read_line(&mut line1))
        .await
        .expect("timed out waiting for slow first RPC reply")
        .unwrap();
    assert!(n1 > 0, "slow first authenticated RPC response was dropped!");
    let decoded1: serde_json::Value = serde_json::from_str(line1.trim()).expect("valid JSON");
    assert_eq!(decoded1["id"], "first-slow");
    assert_eq!(decoded1["ok"], true);
    assert_eq!(decoded1["result"]["completed"], true);

    // Verify the connection stayed authenticated and serves a follow-up RPC seamlessly.
    let req2 = "{\"id\":\"second-fast\",\"module\":\"system\",\"action\":\"health\",\"auth_token\":\"wave42-secret\"}\n";
    reader.get_mut().write_all(req2.as_bytes()).await.unwrap();
    let mut line2 = String::new();
    let n2 = tokio::time::timeout(Duration::from_secs(2), reader.read_line(&mut line2))
        .await
        .expect("timed out waiting for second RPC reply")
        .unwrap();
    assert!(n2 > 0);
    let decoded2: serde_json::Value = serde_json::from_str(line2.trim()).expect("valid JSON");
    assert_eq!(decoded2["id"], "second-fast");
    assert_eq!(decoded2["ok"], true);

    reader.get_mut().shutdown().await.unwrap();
    task.await.unwrap().unwrap();
}

#[tokio::test]
async fn v0100_tier3_empty_id_response_too_large_flushes_and_closes_connection() {
    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({}))
            .register(Tier3OversizedModule),
    );
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection_with_limit(
        server,
        registry,
        Duration::from_secs(5),
        shutdown_rx,
        128, // floored to MIN_MAX_RESPONSE_BYTES (512)
    ));

    // Send a request whose 128-char escaped id triggers Tier-3 empty-id minimal RESPONSE_TOO_LARGE,
    // followed immediately by a second valid request WITHOUT closing the client side.
    let escaped_id = "\\u0001".repeat(128);
    let frames = format!(
        "{{\"id\":\"{escaped_id}\",\"module\":\"over\",\"action\":\"blob\"}}\n\
         {{\"id\":\"after-tier3\",\"module\":\"system\",\"action\":\"health\"}}\n"
    );
    client.write_all(frames.as_bytes()).await.unwrap();

    // Server must flush the Tier-3 empty-id RESPONSE_TOO_LARGE frame and close immediately (EOF).
    let mut reply = String::new();
    tokio::time::timeout(Duration::from_secs(2), client.read_to_string(&mut reply))
        .await
        .expect("server must close connection immediately after Tier-3 empty-id fallback")
        .unwrap();
    task.await.unwrap().unwrap();

    let lines: Vec<&str> = reply.lines().collect();
    assert_eq!(
        lines.len(),
        1,
        "connection must close after Tier-3 empty-id RESPONSE_TOO_LARGE: {reply}"
    );
    assert!(lines[0].len() < MIN_MAX_RESPONSE_BYTES);
    let decoded: serde_json::Value = serde_json::from_str(lines[0]).expect("valid JSON");
    assert_eq!(decoded["id"], "");
    assert_eq!(decoded["ok"], false);
    assert_eq!(decoded["error"]["code"], "RESPONSE_TOO_LARGE");
}

#[cfg(unix)]
#[tokio::test]
async fn v0120_clear_stale_socket_rejects_mismatched_uid_without_unlinking() {
    let dir = socket_dir("uid-check");
    let sock_path = dir.join("foreign.sock");

    // Bind and immediately drop a Unix listener to leave a genuine stale socket file on disk.
    let listener = std::os::unix::net::UnixListener::bind(&sock_path).unwrap();
    drop(listener);
    assert!(sock_path.exists());

    let euid = unsafe { libc::geteuid() };
    let wrong_uid = euid.wrapping_add(1);

    let err = clear_stale_socket_for_uid(&sock_path, wrong_uid)
        .await
        .expect_err("stale socket owned by a different UID must fail with PermissionDenied");
    assert_eq!(err.kind(), std::io::ErrorKind::PermissionDenied);
    assert!(
        sock_path.exists(),
        "clear_stale_socket_for_uid must NEVER unlink a socket owned by a different UID"
    );

    // Matching effective UID clears the stale socket cleanly.
    clear_stale_socket(&sock_path)
        .await
        .expect("stale socket owned by current effective UID should be cleared");
    assert!(!sock_path.exists());
    let _ = std::fs::remove_dir_all(&dir);
}

#[cfg(unix)]
#[tokio::test]
async fn v0120_empty_unix_listen_path_rejected_before_bind_lock() {
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::disabled(),
        serde_json::json!({}),
    ));

    for listen in ["unix://", "unix://   ", "unix://\t\n"] {
        let err = serve_with_config(
            &ServerConfig {
                listen: listen.to_owned(),
                max_connections: 4,
                idle_timeout: Duration::from_secs(1),
                allow_unauthenticated_network: false,
                max_response_bytes: DEFAULT_MAX_RESPONSE_BYTES,
            },
            Arc::clone(&registry),
        )
        .await
        .expect_err("empty unix:// path must be rejected");
        assert_eq!(err.kind(), std::io::ErrorKind::InvalidInput);
    }

    // Direct serve_unix() calls with empty/whitespace paths must also fail before acquiring bind lock.
    let permits = Arc::new(Semaphore::new(4));
    for empty_path in ["", "   "] {
        let err = serve_unix(
            PathBuf::from(empty_path),
            Arc::clone(&registry),
            Arc::clone(&permits),
            Duration::from_secs(1),
        )
        .await
        .expect_err("serve_unix must reject empty path");
        assert_eq!(err.kind(), std::io::ErrorKind::InvalidInput);
    }
}

#[tokio::test]
async fn v0130_unterminated_ndjson_frame_on_eof_is_dropped_without_dispatching() {
    use std::sync::atomic::{AtomicUsize, Ordering};

    struct CountingModule(Arc<AtomicUsize>);

    impl crate::SidecarModule for CountingModule {
        fn name(&self) -> &'static str {
            "counter"
        }

        fn actions(&self) -> &'static [&'static str] {
            &["bump"]
        }

        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::ModuleFuture<'a> {
            let calls = Arc::clone(&self.0);
            Box::pin(async move {
                let n = calls.fetch_add(1, Ordering::SeqCst) + 1;
                Ok(serde_json::json!({ "count": n }))
            })
        }
    }

    let calls = Arc::new(AtomicUsize::new(0));
    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({}))
            .register(CountingModule(Arc::clone(&calls))),
    );

    // 1. Standalone unterminated valid JSON frame (missing trailing `\n`) followed by client EOF
    // must NOT be dispatched and must produce zero replies.
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        Arc::clone(&registry),
        Duration::from_secs(2),
        shutdown_rx,
    ));
    client
        .write_all(br#"{"id":"u1","module":"counter","action":"bump","payload":{}}"#)
        .await
        .unwrap();
    client.shutdown().await.unwrap();
    let mut reply = String::new();
    client.read_to_string(&mut reply).await.unwrap();
    task.await.unwrap().unwrap();

    assert_eq!(
        calls.load(Ordering::SeqCst),
        0,
        "unterminated frame must not execute"
    );
    assert!(
        reply.is_empty(),
        "expected no reply for unterminated frame, got {reply:?}"
    );

    // 2. Complete frame followed by a pipelined unterminated frame on EOF:
    // the complete frame executes and its buffered reply is flushed, while the unterminated tail is dropped.
    let (mut client2, server2) = tokio::io::duplex(64 * 1024);
    let (_tx2, shutdown_rx2) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task2 = tokio::spawn(handle_connection(
        server2,
        Arc::clone(&registry),
        Duration::from_secs(2),
        shutdown_rx2,
    ));
    client2
        .write_all(
            concat!(
                "{\"id\":\"c1\",\"module\":\"counter\",\"action\":\"bump\",\"payload\":{}}\n",
                "{\"id\":\"c2\",\"module\":\"counter\",\"action\":\"bump\",\"payload\":{}}"
            )
            .as_bytes(),
        )
        .await
        .unwrap();
    client2.shutdown().await.unwrap();
    let mut reply2 = String::new();
    client2.read_to_string(&mut reply2).await.unwrap();
    task2.await.unwrap().unwrap();

    let lines2: Vec<&str> = reply2.lines().collect();
    assert_eq!(
        calls.load(Ordering::SeqCst),
        1,
        "only the newline-terminated frame must execute"
    );
    assert_eq!(
        lines2.len(),
        1,
        "expected exactly one reply flushed, got {lines2:?}"
    );
    let decoded: serde_json::Value = serde_json::from_str(lines2[0]).unwrap();
    assert_eq!(decoded["id"], "c1");
    assert_eq!(decoded["ok"], true);
    assert_eq!(decoded["result"]["count"], 1);
}

#[tokio::test]
async fn v0130_line_buf_caps_growth_at_max_line_bytes_and_rejects_oversized_without_doubling() {
    use super::connection::{LineBuf, next_line_buf_capacity};

    // Formally verified capacity cap helper never exceeds MAX_LINE_BYTES.
    assert_eq!(next_line_buf_capacity(4096, 4097, MAX_LINE_BYTES), 8192);
    assert_eq!(
        next_line_buf_capacity(3 * 1024 * 1024, 3 * 1024 * 1024 + 1, MAX_LINE_BYTES),
        MAX_LINE_BYTES
    );
    assert_eq!(
        next_line_buf_capacity(MAX_LINE_BYTES / 2, MAX_LINE_BYTES / 2 + 1, MAX_LINE_BYTES),
        MAX_LINE_BYTES
    );

    // Growing LineBuf in chunks up to MAX_LINE_BYTES never exceeds MAX_LINE_BYTES capacity
    // under both zeroizing (auth enabled) and non-zeroizing modes.
    for zeroize in [true, false] {
        let mut buf = LineBuf::with_capacity(4096, zeroize);
        let chunk = vec![b'a'; 64 * 1024];
        while buf.inner.len() < MAX_LINE_BYTES {
            let take = chunk.len().min(MAX_LINE_BYTES - buf.inner.len());
            buf.extend_from_slice(&chunk[..take]);
            assert!(
                buf.inner.capacity() <= MAX_LINE_BYTES,
                "zeroize={zeroize}: capacity {} exceeded MAX_LINE_BYTES ({MAX_LINE_BYTES})",
                buf.inner.capacity()
            );
        }
        assert_eq!(buf.inner.len(), MAX_LINE_BYTES);
        assert_eq!(buf.inner.capacity(), MAX_LINE_BYTES);
    }

    // End-to-end oversized frame (MAX_LINE_BYTES + 1 bytes, both with and without auth) produces FRAME_TOO_LARGE.
    let registry = Arc::new(ModuleRegistry::new(
        AuthGuard::with_token("s3cret".to_owned()),
        serde_json::json!({}),
    ));
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        registry,
        Duration::from_secs(5),
        shutdown_rx,
    ));

    let writer = tokio::spawn(async move {
        let chunk = vec![b'x'; 64 * 1024];
        let mut sent = 0usize;
        while sent < MAX_LINE_BYTES {
            let take = chunk.len().min(MAX_LINE_BYTES - sent);
            if client.write_all(&chunk[..take]).await.is_err() {
                break;
            }
            sent += take;
        }
        // One extra byte (even a newline at MAX_LINE_BYTES + 1) triggers FRAME_TOO_LARGE.
        let _ = client.write_all(b"\n").await;
        let _ = client.shutdown().await;
        let mut reply = String::new();
        let _ = client.read_to_string(&mut reply).await;
        reply
    });

    let reply = writer.await.unwrap();
    task.await.unwrap().unwrap();
    let decoded: serde_json::Value = serde_json::from_str(reply.trim()).expect("valid error JSON");
    assert_eq!(decoded["id"], "");
    assert_eq!(decoded["ok"], false);
    assert_eq!(decoded["error"]["code"], "FRAME_TOO_LARGE");
}

#[tokio::test]
async fn v0140_scrubs_raw_frame_auth_token_before_async_module_await() {
    struct LocalEchoModule;

    impl crate::module::SidecarModule for LocalEchoModule {
        fn name(&self) -> &'static str {
            "echo"
        }
        fn actions(&self) -> &'static [&'static str] {
            &["echo"]
        }
        fn handle<'a>(
            &'a self,
            _action: &'a str,
            payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async move { Ok(payload) })
        }
    }

    let secret = "W46_SUPER_SECRET_TOKEN_XYZ";
    let registry = ModuleRegistry::new(
        AuthGuard::with_token(secret.to_owned()),
        serde_json::json!({}),
    )
    .register(LocalEchoModule);

    // 1. Both unescaped (borrowed) and JSON-escaped (owned) auth_token frames, with auth_token
    //    both BEFORE and AFTER payload, have all non-payload envelope bytes zeroized in line_buf
    //    before execute_prepared_wire_dispatch() runs.
    let cases = [
        format!(
            r#"{{"id":"r1","module":"echo","action":"echo","auth_token":"{secret}","payload":{{"k":"v1"}}}}"#
        ),
        r#"{"id":"r2","module":"echo","action":"echo","payload":{"k":"v2"},"auth_token":"\u005746_SUPER_SECRET_TOKEN_XYZ"}"#.to_owned(),
    ];

    for raw in cases {
        let mut line_buf = super::connection::LineBuf::with_capacity(256, true);
        line_buf.extend_from_slice(raw.as_bytes());
        let trimmed = std::str::from_utf8(&line_buf.inner).unwrap().trim();
        let prepared = registry
            .prepare_wire_dispatch(trimmed)
            .expect("prepare succeeds");
        let crate::protocol::PreparedWireDispatch::Async { payload, .. } = &prepared else {
            panic!("expected Async dispatch");
        };
        assert!(payload.is_some(), "expected preserved RawValue payload");
        line_buf.clear();

        // Secret bytes must be completely absent from line_buf BEFORE executing the module future.
        assert!(
            !line_buf.inner.windows(16).any(|w| w == b"SUPER_SECRET_TOK"),
            "auth token bytes lingered in line_buf before async dispatch"
        );

        let (wire, _hold) = registry
            .execute_prepared_wire_dispatch(prepared)
            .await
            .expect("dispatch succeeds");
        let serialized = serde_json::to_string(&wire).expect("serialize");
        let decoded: serde_json::Value = serde_json::from_str(&serialized).expect("valid json");
        assert_eq!(decoded["ok"], true);
        assert!(decoded["result"]["k"].as_str().unwrap().starts_with('v'));
    }
}

#[tokio::test]
async fn v0150_single_pass_raw_dispatch_and_invalid_data_flushes_structured_error_frame() {
    use serde_json::value::RawValue;

    struct DeepPrettyRawModule;

    impl crate::module::SidecarModule for DeepPrettyRawModule {
        fn name(&self) -> &'static str {
            "raw_crlf"
        }

        fn actions(&self) -> &'static [&'static str] {
            &["ok", "deep_crlf"]
        }

        fn handle<'a>(
            &'a self,
            _action: &'a str,
            _payload: serde_json::Value,
        ) -> crate::module::ModuleFuture<'a> {
            Box::pin(async { unreachable!("handle_raw_held must run") })
        }

        fn handle_raw_held<'a>(
            &'a self,
            action: &'a str,
            payload: &'a RawValue,
        ) -> Option<crate::module::HeldRawModuleFuture<'a>> {
            let action = action.to_owned();
            let raw_in = payload.get().to_owned();
            Some(Box::pin(async move {
                if action == "ok" {
                    let out = RawValue::from_string(format!(r#"{{"echo":{raw_in}}}"#))
                        .expect("valid raw json");
                    (Ok(out), None)
                } else {
                    // Valid JSON syntax containing raw `\n` AND >128 nested arrays so
                    // BoundedFrameWriter hits InvalidData and serde_json::from_str::<Value>
                    // compaction fails, triggering a structured SERIALIZATION_ERROR frame.
                    let deep = format!("{}\n{}", "[".repeat(160), "]".repeat(160));
                    let out = RawValue::from_string(deep).expect("valid raw json syntax");
                    (Ok(out), None)
                }
            }))
        }
    }

    let registry = Arc::new(
        ModuleRegistry::new(AuthGuard::disabled(), serde_json::json!({}))
            .register(DeepPrettyRawModule),
    );

    // 1. Duplicate top-level envelope keys are rejected during the single envelope lexing pass.
    let dup_err = registry
        .prepare_wire_dispatch(r#"{"id":"1","id":"2","module":"raw_crlf","action":"ok"}"#)
        .err()
        .expect("duplicate envelope key must be rejected");
    assert!(
        dup_err.to_string().contains("duplicate field"),
        "expected duplicate field error, got {dup_err}"
    );

    // 2. Pipelined batch where frame 1 succeeds (buffered in write_buf) and frame 2 triggers
    //    InvalidData -> SERIALIZATION_ERROR: BOTH frames MUST be flushed cleanly to the peer.
    let (mut client, server) = tokio::io::duplex(64 * 1024);
    let (_tx, shutdown_rx) = tokio::sync::watch::channel::<Option<tokio::time::Instant>>(None);
    let task = tokio::spawn(handle_connection(
        server,
        Arc::clone(&registry),
        Duration::from_secs(2),
        shutdown_rx,
    ));

    let batch = concat!(
        "{\"id\":\"p1\",\"module\":\"raw_crlf\",\"action\":\"ok\",\"payload\":{\"n\":42}}\n",
        "{\"id\":\"p2\",\"module\":\"raw_crlf\",\"action\":\"deep_crlf\",\"payload\":{}}\n",
        "{\"id\":\"p3\",\"module\":\"raw_crlf\",\"action\":\"ok\",\"payload\":{\"n\":99}}\n"
    );
    client.write_all(batch.as_bytes()).await.unwrap();
    client.shutdown().await.unwrap();

    let mut reply = String::new();
    client.read_to_string(&mut reply).await.unwrap();
    task.await.unwrap().unwrap();

    let lines: Vec<&str> = reply.lines().collect();
    assert_eq!(
        lines.len(),
        3,
        "expected all 3 pipelined frames flushed (including InvalidData error frame), got {lines:?}"
    );
    let r1: serde_json::Value = serde_json::from_str(lines[0]).unwrap();
    let r2: serde_json::Value = serde_json::from_str(lines[1]).unwrap();
    let r3: serde_json::Value = serde_json::from_str(lines[2]).unwrap();
    assert_eq!(r1["id"], "p1");
    assert_eq!(r1["ok"], true);
    assert_eq!(r1["result"]["echo"]["n"], 42);
    assert_eq!(r2["id"], "p2");
    assert_eq!(r2["ok"], false);
    assert_eq!(r2["error"]["code"], "SERIALIZATION_ERROR");
    assert_eq!(r3["id"], "p3");
    assert_eq!(r3["ok"], true);
    assert_eq!(r3["result"]["echo"]["n"], 99);
}

#[test]
fn v0160_wave48_write_buf_no_doubling_and_max_response_ceiling() {
    use super::connection::append_wire_response;
    use crate::protocol::{RawRpcResponse, RpcResponse, WireResponse};
    use serde_json::value::RawValue;

    // 1. effective_max_response_bytes enforces BOTH lower (512) and upper (256 MiB) ceilings.
    assert_eq!(effective_max_response_bytes(0), MIN_MAX_RESPONSE_BYTES);
    assert_eq!(
        effective_max_response_bytes(MAX_ALLOWED_RESPONSE_BYTES),
        MAX_ALLOWED_RESPONSE_BYTES
    );
    assert_eq!(
        effective_max_response_bytes(MAX_ALLOWED_RESPONSE_BYTES + 1),
        MAX_ALLOWED_RESPONSE_BYTES
    );
    assert_eq!(
        effective_max_response_bytes(usize::MAX),
        MAX_ALLOWED_RESPONSE_BYTES
    );

    // 2. next_write_buf_capacity never exceeds max_cap even when current_cap * 2 would double past it.
    assert_eq!(next_write_buf_capacity(4096, 4097, 1_048_576), 8192);
    assert_eq!(
        next_write_buf_capacity(12 * 1024 * 1024, 16 * 1024 * 1024, 16 * 1024 * 1024),
        16 * 1024 * 1024
    );
    assert_eq!(
        next_write_buf_capacity(16 * 1024 * 1024 - 1, 16 * 1024 * 1024, 16 * 1024 * 1024),
        16 * 1024 * 1024
    );

    // 3. WireResponse::Raw near max_frame_bytes pre-reserves exact upper bound without 2x doubling.
    let limit = 1_048_576usize; // 1 MiB
    let id = "r42".to_owned();
    // Overhead `{"id":"r42","ok":true,"result":}\n` = 30 + 3 = 33 bytes.
    // Raw JSON string `"aaaa..."` has 2 quotes + payload chars -> exact fit = limit bytes.
    let payload_chars = limit - 33 - 2;
    let raw_json = format!("\"{}\"", "a".repeat(payload_chars));
    let raw_val = RawValue::from_string(raw_json).expect("valid raw json");
    let wire = WireResponse::Raw(RawRpcResponse {
        id,
        ok: true,
        result: raw_val,
    });

    let mut write_buf = Vec::with_capacity(4096);
    let fallback = append_wire_response(&mut write_buf, &wire, limit).expect("exact-fit raw frame");
    assert!(!fallback);
    assert_eq!(write_buf.len(), limit);
    assert_eq!(
        write_buf.capacity(),
        limit,
        "write_buf must fit in exact capacity without 2x doubling (cap={})",
        write_buf.capacity()
    );

    // 4. WireResponse::Value near max_frame_bytes also stays strictly <= start_len + max_frame_bytes.
    let value_resp = WireResponse::Value(RpcResponse::ok(
        "r43".to_owned(),
        serde_json::json!({ "blob": "b".repeat(limit - 128) }),
    ));
    let mut val_buf = Vec::with_capacity(4096);
    let start_len = 64usize;
    val_buf.resize(start_len, b' ');
    let fallback_val =
        append_wire_response(&mut val_buf, &value_resp, limit).expect("value frame fits");
    assert!(!fallback_val);
    assert!(
        val_buf.capacity() <= start_len + limit,
        "value write_buf doubled past start_len + limit: cap={}, max={}",
        val_buf.capacity(),
        start_len + limit
    );

    // 5. Oversized WireResponse::Raw skips pre-reservation and emits RESPONSE_TOO_LARGE without growing to 2 MiB.
    let oversized_raw = RawValue::from_string(format!("\"{}\"", "z".repeat(limit + 1024))).unwrap();
    let oversized_wire = WireResponse::Raw(RawRpcResponse {
        id: "r44".to_owned(),
        ok: true,
        result: oversized_raw,
    });
    let mut small_buf = Vec::with_capacity(4096);
    let _ = append_wire_response(&mut small_buf, &oversized_wire, limit).expect("fallback ok");
    assert_eq!(
        small_buf.capacity(),
        4096,
        "oversized Raw response must not pre-allocate 1 MiB throwaway buffer"
    );
    let decoded: serde_json::Value = serde_json::from_slice(&small_buf).expect("valid error json");
    assert_eq!(decoded["error"]["code"], "RESPONSE_TOO_LARGE");
}
