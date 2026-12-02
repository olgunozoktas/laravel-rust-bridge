//! Concurrent HTTP batch adapter powered by the official first-party `laravel-rust` crate.
//!
//! `laravel-rust` (`=0.1.4`, `default-features = false`) re-exports `laravel-rust-client` (`=0.1.4`)
//! as `laravel::http::client` and provides `laravel::Application::scope`, which installs the
//! `rustls` ring provider and binds the task-local application context required by the client.

use std::collections::{BTreeMap, HashSet};
use std::time::{Duration, Instant};

use laravel::Application;
use laravel::config::Env;
use laravel::http::Method;
use laravel::http::client::{self, Client};
use laravel::stream::{self, StreamExt};
use serde::{Deserialize, Serialize};
use thiserror::Error;

/// Default maximum concurrency when callers omit `max_concurrency`.
pub const DEFAULT_MAX_CONCURRENCY: usize = 16;

/// Upper bound on batch concurrency to prevent accidental socket exhaustion.
pub const MAX_ALLOWED_CONCURRENCY: usize = 1024;

/// Validation errors returned before requests are dispatched.
#[derive(Debug, Error)]
pub enum HttpBridgeError {
    #[error("batch must contain at least one HTTP request")]
    EmptyBatch,

    #[error("request key cannot be empty")]
    EmptyKey,

    #[error("duplicate request key `{0}` in batch")]
    DuplicateKey(String),

    #[error("invalid HTTP method `{method}` for request `{key}`")]
    InvalidMethod { key: String, method: String },

    #[error("empty URL for request `{key}`")]
    EmptyUrl { key: String },

    #[error(
        "invalid max_concurrency {0}: expected a value between 1 and {MAX_ALLOWED_CONCURRENCY}"
    )]
    InvalidConcurrency(usize),
}

/// A single outgoing HTTP request in a batch.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct HttpBatchItem {
    pub key: String,
    #[serde(default = "default_method")]
    pub method: String,
    pub url: String,
    #[serde(default)]
    pub headers: BTreeMap<String, String>,
    #[serde(default)]
    pub body: Option<String>,
    #[serde(default)]
    pub content_type: Option<String>,
    #[serde(default)]
    pub timeout_ms: Option<u64>,
}

fn default_method() -> String {
    "GET".to_owned()
}

/// Typed outcome for one request in the batch.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct HttpBatchItemResponse {
    pub key: String,
    pub ok: bool,
    pub status: Option<u16>,
    pub url: String,
    pub headers: BTreeMap<String, String>,
    pub body: Option<String>,
    pub error_kind: Option<String>,
    pub error_message: Option<String>,
    pub duration_ms: f64,
}

/// Aggregated result returned to PHP after all concurrent requests finish.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct HttpBatchOutput {
    pub responses: Vec<HttpBatchItemResponse>,
    pub total_duration_ms: f64,
    pub crate_name: String,
    pub crate_version: String,
}

/// Long-lived bridge instance holding a configured `laravel::Application` and its pooled HTTP `Client`.
#[derive(Clone, Debug)]
pub struct LaravelHttpBridge {
    app: Application,
}

impl LaravelHttpBridge {
    /// Creates an isolated `laravel::Application` with a configured shared HTTP client.
    ///
    /// Using `Env::default()` prevents the sidecar from reading host `.env` files while still
    /// initializing the `rustls` ring crypto provider, connection pool, and `laravel::http::client`
    /// task-local context.
    #[must_use]
    pub fn new(default_timeout_ms: u64, connect_timeout_ms: u64, user_agent: &str) -> Self {
        let timeout = Duration::from_millis(default_timeout_ms.max(1));
        let connect_timeout = Duration::from_millis(connect_timeout_ms.max(1));
        let user_agent = user_agent.to_owned();

        let app = Application::configure()
            .replace_env(Env::default())
            .with_services(move |services| {
                services.instance(
                    Client::new()
                        .timeout(timeout)
                        .connect_timeout(connect_timeout)
                        .user_agent(&user_agent),
                );
            })
            .create();

        Self { app }
    }

    /// Executes all requests concurrently up to `max_concurrency`, preserving input order.
    ///
    /// # Errors
    ///
    /// Returns [`HttpBridgeError`] when the batch structure itself is invalid (empty batch,
    /// duplicate keys, invalid HTTP verb, empty URL, or out-of-range concurrency). Per-request
    /// network or timeout failures are captured inside each [`HttpBatchItemResponse`].
    pub async fn send_batch(
        &self,
        items: Vec<HttpBatchItem>,
        max_concurrency: Option<usize>,
    ) -> Result<HttpBatchOutput, HttpBridgeError> {
        if items.is_empty() {
            return Err(HttpBridgeError::EmptyBatch);
        }

        let concurrency = max_concurrency.unwrap_or(DEFAULT_MAX_CONCURRENCY);
        if concurrency == 0 || concurrency > MAX_ALLOWED_CONCURRENCY {
            return Err(HttpBridgeError::InvalidConcurrency(concurrency));
        }

        let mut seen_keys = HashSet::with_capacity(items.len());
        let mut parsed_items = Vec::with_capacity(items.len());

        for item in items {
            if item.key.trim().is_empty() {
                return Err(HttpBridgeError::EmptyKey);
            }
            if !seen_keys.insert(item.key.clone()) {
                return Err(HttpBridgeError::DuplicateKey(item.key));
            }
            if item.url.trim().is_empty() {
                return Err(HttpBridgeError::EmptyUrl { key: item.key });
            }

            let method_upper = item.method.trim().to_ascii_uppercase();
            let method = Method::from_bytes(method_upper.as_bytes()).map_err(|_| {
                HttpBridgeError::InvalidMethod {
                    key: item.key.clone(),
                    method: item.method.clone(),
                }
            })?;

            parsed_items.push((item, method));
        }

        let batch_started = Instant::now();
        let responses = self
            .app
            .scope(async move || {
                stream::iter(parsed_items)
                    .map(|(item, method)| execute_single(item, method))
                    .buffered(concurrency)
                    .collect::<Vec<_>>()
                    .await
            })
            .await;

        Ok(HttpBatchOutput {
            responses,
            total_duration_ms: batch_started.elapsed().as_secs_f64() * 1000.0,
            crate_name: "laravel-rust (re-exporting laravel-rust-client)".to_owned(),
            crate_version: laravel::VERSION.to_owned(),
        })
    }
}

async fn execute_single(item: HttpBatchItem, method: Method) -> HttpBatchItemResponse {
    let started = Instant::now();
    let requested_url = item.url.clone();

    let mut pending = client::request(method, item.url);

    for (name, value) in &item.headers {
        pending = pending.header(name, value);
    }

    if let Some(body) = item.body {
        let content_type = item
            .content_type
            .as_deref()
            .or_else(|| {
                item.headers
                    .iter()
                    .find(|(k, _)| k.eq_ignore_ascii_case("content-type"))
                    .map(|(_, v)| v.as_str())
            })
            .unwrap_or("application/octet-stream");
        pending = pending.body(body.into_bytes(), content_type);
    }

    if let Some(timeout_ms) = item.timeout_ms {
        pending = pending.timeout(Duration::from_millis(timeout_ms.max(1)));
    }

    match pending.send().await {
        Ok(response) => {
            let mut headers = BTreeMap::new();
            for (name, value) in response.headers() {
                if let Ok(text) = value.to_str() {
                    headers.insert(name.as_str().to_owned(), text.to_owned());
                }
            }

            HttpBatchItemResponse {
                key: item.key,
                ok: true,
                status: Some(response.status().as_u16()),
                url: response.url().to_owned(),
                headers,
                body: Some(response.text().into_owned()),
                error_kind: None,
                error_message: None,
                duration_ms: started.elapsed().as_secs_f64() * 1000.0,
            }
        }
        Err(error) => {
            let error_kind = match &error {
                client::Error::Connection(conn) if conn.is_timeout() => "timeout",
                client::Error::Connection(_) => "connection",
                client::Error::Status(_) => "status",
                client::Error::Decode(_) => "decode",
                client::Error::Invalid(_) => "invalid",
                _ => "unknown",
            };

            HttpBatchItemResponse {
                key: item.key,
                ok: false,
                status: error.response().map(|r| r.status().as_u16()),
                url: requested_url,
                headers: BTreeMap::new(),
                body: None,
                error_kind: Some(error_kind.to_owned()),
                error_message: Some(error.to_string()),
                duration_ms: started.elapsed().as_secs_f64() * 1000.0,
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    use tokio::net::TcpListener;

    use super::*;

    async fn spawn_test_server() -> (String, tokio::task::JoinHandle<()>) {
        let listener = TcpListener::bind("127.0.0.1:0")
            .await
            .expect("bind local test server");
        let addr = listener.local_addr().expect("local addr");

        let handle = tokio::spawn(async move {
            loop {
                let Ok((mut socket, _)) = listener.accept().await else {
                    break;
                };

                tokio::spawn(async move {
                    let mut buf = vec![0u8; 8192];
                    let Ok(n) = socket.read(&mut buf).await else {
                        return;
                    };
                    let req = String::from_utf8_lossy(&buf[..n]);
                    let first_line = req.lines().next().unwrap_or("");
                    let mut parts = first_line.split_whitespace();
                    let method = parts.next().unwrap_or("GET");
                    let path = parts.next().unwrap_or("/");

                    if path.starts_with("/slow/") {
                        tokio::time::sleep(Duration::from_millis(80)).await;
                        let body = format!(r#"{{"path":"{path}","method":"{method}"}}"#);
                        let resp = format!(
                            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Test-Path: {path}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
                            body.len(),
                            body
                        );
                        let _ = socket.write_all(resp.as_bytes()).await;
                    } else if path == "/timeout" {
                        tokio::time::sleep(Duration::from_millis(300)).await;
                        let _ = socket
                            .write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok")
                            .await;
                    } else if path == "/echo" {
                        let req_body = req.split("\r\n\r\n").nth(1).unwrap_or("");
                        let body = format!(
                            r#"{{"method":"{method}","echo":{}}}"#,
                            serde_json::to_string(req_body).unwrap_or_else(|_| "\"\"".to_owned())
                        );
                        let resp = format!(
                            "HTTP/1.1 201 Created\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
                            body.len(),
                            body
                        );
                        let _ = socket.write_all(resp.as_bytes()).await;
                    } else {
                        let body = r#"{"error":"not found"}"#;
                        let resp = format!(
                            "HTTP/1.1 404 Not Found\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}",
                            body.len(),
                            body
                        );
                        let _ = socket.write_all(resp.as_bytes()).await;
                    }
                });
            }
        });

        (format!("http://{addr}"), handle)
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn sends_concurrent_requests_via_laravel_rust_client() {
        let (base_url, server_handle) = spawn_test_server().await;
        let bridge = LaravelHttpBridge::new(5_000, 2_000, "LaravelRustBridgeTest/0.1");

        let mut items = Vec::new();
        for idx in 1..=5 {
            items.push(HttpBatchItem {
                key: format!("slow-{idx}"),
                method: "GET".to_owned(),
                url: format!("{base_url}/slow/{idx}"),
                headers: BTreeMap::from([("x-batch-index".to_owned(), idx.to_string())]),
                body: None,
                content_type: None,
                timeout_ms: Some(2_000),
            });
        }
        items.push(HttpBatchItem {
            key: "post-echo".to_owned(),
            method: "POST".to_owned(),
            url: format!("{base_url}/echo"),
            headers: BTreeMap::new(),
            body: Some(r#"{"hello":"laravel"}"#.to_owned()),
            content_type: Some("application/json".to_owned()),
            timeout_ms: Some(2_000),
        });
        items.push(HttpBatchItem {
            key: "not-found".to_owned(),
            method: "GET".to_owned(),
            url: format!("{base_url}/missing"),
            headers: BTreeMap::new(),
            body: None,
            content_type: None,
            timeout_ms: Some(2_000),
        });
        items.push(HttpBatchItem {
            key: "timed-out".to_owned(),
            method: "GET".to_owned(),
            url: format!("{base_url}/timeout"),
            headers: BTreeMap::new(),
            body: None,
            content_type: None,
            timeout_ms: Some(60),
        });

        let output = bridge
            .send_batch(items, Some(8))
            .await
            .expect("batch execution should succeed");

        server_handle.abort();

        assert_eq!(output.crate_version, "0.1.4");
        assert_eq!(output.responses.len(), 8);
        // Five 80ms requests run concurrently; sequential execution would take >= 400ms.
        assert!(
            output.total_duration_ms < 350.0,
            "expected concurrent batch to complete under 350ms, took {:.1}ms",
            output.total_duration_ms
        );

        for idx in 0..5 {
            let res = &output.responses[idx];
            assert_eq!(res.key, format!("slow-{}", idx + 1));
            assert!(res.ok);
            assert_eq!(res.status, Some(200));
            assert_eq!(
                res.headers.get("x-test-path").map(String::as_str),
                Some(format!("/slow/{}", idx + 1).as_str())
            );
        }

        let echo = &output.responses[5];
        assert!(echo.ok);
        assert_eq!(echo.status, Some(201));
        assert!(echo.body.as_deref().unwrap_or("").contains("hello"));

        let missing = &output.responses[6];
        assert!(missing.ok);
        assert_eq!(missing.status, Some(404));

        let timed_out = &output.responses[7];
        assert!(!timed_out.ok);
        assert_eq!(timed_out.error_kind.as_deref(), Some("timeout"));
    }

    #[tokio::test]
    async fn validates_batch_errors() {
        let bridge = LaravelHttpBridge::new(5_000, 2_000, "LaravelRustBridgeTest/0.1");

        assert!(matches!(
            bridge.send_batch(vec![], None).await,
            Err(HttpBridgeError::EmptyBatch)
        ));

        let dup = vec![
            HttpBatchItem {
                key: "a".to_owned(),
                method: "GET".to_owned(),
                url: "http://127.0.0.1:1".to_owned(),
                headers: BTreeMap::new(),
                body: None,
                content_type: None,
                timeout_ms: None,
            },
            HttpBatchItem {
                key: "a".to_owned(),
                method: "GET".to_owned(),
                url: "http://127.0.0.1:1".to_owned(),
                headers: BTreeMap::new(),
                body: None,
                content_type: None,
                timeout_ms: None,
            },
        ];
        assert!(matches!(
            bridge.send_batch(dup, None).await,
            Err(HttpBridgeError::DuplicateKey(_))
        ));
    }
}
