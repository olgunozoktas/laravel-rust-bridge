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
    let task = tokio::spawn(handle_connection(server, registry, Duration::from_secs(2)));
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
    let task = tokio::spawn(handle_connection(server, registry, Duration::from_secs(30)));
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
#[test]
fn hardening_stale_socket_file_is_removed() {
    let path = socket_dir("stale").join("s.sock");
    drop(std::os::unix::net::UnixListener::bind(&path).unwrap());
    assert!(
        path.exists(),
        "a dropped std listener leaves its socket file"
    );
    clear_stale_socket(&path).unwrap();
    assert!(!path.exists());
}

#[cfg(unix)]
#[test]
fn hardening_live_socket_is_refused() {
    let path = socket_dir("live").join("s.sock");
    let listener = std::os::unix::net::UnixListener::bind(&path).unwrap();
    let error = clear_stale_socket(&path).unwrap_err();
    assert_eq!(error.kind(), io::ErrorKind::AddrInUse);
    assert!(path.exists());
    drop(listener);
    let _ = std::fs::remove_file(&path);
}

#[cfg(unix)]
#[test]
fn hardening_regular_file_is_refused() {
    let path = socket_dir("file").join("s.sock");
    std::fs::write(&path, b"not a socket").unwrap();
    let error = clear_stale_socket(&path).unwrap_err();
    assert_eq!(error.kind(), io::ErrorKind::AlreadyExists);
    assert!(path.exists());
    let _ = std::fs::remove_file(&path);
}

#[cfg(unix)]
#[test]
fn hardening_socket_file_guard_removes_the_file() {
    let path = socket_dir("guard").join("s.sock");
    let listener = std::os::unix::net::UnixListener::bind(&path).unwrap();
    drop(SocketFileGuard(path.clone()));
    assert!(!path.exists());
    drop(listener);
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
