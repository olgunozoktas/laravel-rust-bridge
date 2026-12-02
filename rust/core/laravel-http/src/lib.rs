//! Concurrent HTTP batch adapter powered by the official first-party `laravel-rust` crate.
//!
//! `laravel-rust` (`=0.1.4`, `default-features = false`) re-exports `laravel-rust-client` (`=0.1.4`)
//! as `laravel::http::client` and provides `laravel::Application::scope`, which installs the
//! `rustls` ring provider and binds the task-local application context required by the client.

mod policy;

use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;
use std::time::{Duration, Instant};

use laravel::Application;
use laravel::config::Env;
use laravel::http::Method;
use laravel::http::client::{self, Client};
use laravel::stream::{self, StreamExt};
use serde::{Deserialize, Serialize};
use thiserror::Error;

pub use crate::policy::{
    DEFAULT_MAX_BATCH_SIZE, DEFAULT_MAX_RESPONSE_BODY_BYTES, OutboundHttpPolicy, is_blocked_ip,
};

/// Default maximum concurrency when callers omit `max_concurrency`.
pub const DEFAULT_MAX_CONCURRENCY: usize = 16;

/// Upper bound on batch concurrency to prevent accidental socket exhaustion.
pub const MAX_ALLOWED_CONCURRENCY: usize = 1024;

/// Validation errors returned before requests are dispatched.
#[derive(Debug, Error)]
pub enum HttpBridgeError {
    #[error("batch must contain at least one HTTP request")]
    EmptyBatch,

    #[error("batch size {count} exceeds configured maximum {max}")]
    BatchTooLarge { count: usize, max: usize },

    #[error("request key cannot be empty")]
    EmptyKey,

    #[error("duplicate request key `{0}` in batch")]
    DuplicateKey(String),

    #[error("invalid HTTP method `{method}` for request `{key}`")]
    InvalidMethod { key: String, method: String },

    #[error("empty URL for request `{key}`")]
    EmptyUrl { key: String },

    #[error("invalid headers for request `{key}`: {reason}")]
    InvalidHeaders { key: String, reason: String },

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

/// Long-lived bridge instance holding a configured `laravel::Application`, pooled HTTP `Client`,
/// and an immutable [`OutboundHttpPolicy`].
#[derive(Clone, Debug)]
pub struct LaravelHttpBridge {
    app: Application,
    policy: Arc<OutboundHttpPolicy>,
}

impl LaravelHttpBridge {
    /// Creates an isolated `laravel::Application` with default security policy and shared HTTP client.
    #[must_use]
    pub fn new(default_timeout_ms: u64, connect_timeout_ms: u64, user_agent: &str) -> Self {
        Self::with_policy(
            default_timeout_ms,
            connect_timeout_ms,
            user_agent,
            OutboundHttpPolicy::default(),
        )
    }

    /// Creates an isolated `laravel::Application` enforcing an explicit [`OutboundHttpPolicy`].
    ///
    /// When `policy.block_private_networks` is enabled, HTTP redirects are disabled at the transport
    /// layer so an allowed external host cannot redirect onto an internal or metadata IP address.
    #[must_use]
    pub fn with_policy(
        default_timeout_ms: u64,
        connect_timeout_ms: u64,
        user_agent: &str,
        policy: OutboundHttpPolicy,
    ) -> Self {
        let timeout = Duration::from_millis(default_timeout_ms.max(1));
        let connect_timeout = Duration::from_millis(connect_timeout_ms.max(1));
        let user_agent = user_agent.to_owned();
        let disable_redirects = policy.block_private_networks || !policy.allowed_hosts.is_empty();

        let app = Application::configure()
            .replace_env(Env::default())
            .with_services(move |services| {
                let mut client = Client::new()
                    .timeout(timeout)
                    .connect_timeout(connect_timeout)
                    .user_agent(&user_agent);

                if disable_redirects {
                    client = client.configure_transport(|transport| {
                        transport.redirect(laravel::http::client::reqwest::redirect::Policy::none())
                    });
                }

                services.instance(client);
            })
            .create();

        Self {
            app,
            policy: Arc::new(policy),
        }
    }

    /// Returns the active outbound security policy.
    #[must_use]
    pub fn policy(&self) -> &OutboundHttpPolicy {
        &self.policy
    }

    /// Executes all requests concurrently up to `max_concurrency`, preserving input order.
    ///
    /// # Errors
    ///
    /// Returns [`HttpBridgeError`] when the batch structure itself is invalid (empty batch,
    /// oversized batch, duplicate keys, invalid HTTP verb, header injection, empty URL, or
    /// out-of-range concurrency). Per-request policy blocks, network errors, and timeouts are
    /// captured inside each [`HttpBatchItemResponse`].
    pub async fn send_batch(
        &self,
        items: Vec<HttpBatchItem>,
        max_concurrency: Option<usize>,
    ) -> Result<HttpBatchOutput, HttpBridgeError> {
        if items.is_empty() {
            return Err(HttpBridgeError::EmptyBatch);
        }

        if items.len() > self.policy.max_batch_size {
            return Err(HttpBridgeError::BatchTooLarge {
                count: items.len(),
                max: self.policy.max_batch_size,
            });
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
            if let Err(reason) = OutboundHttpPolicy::validate_headers(&item.headers) {
                return Err(HttpBridgeError::InvalidHeaders {
                    key: item.key,
                    reason,
                });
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

        let policy = Arc::clone(&self.policy);
        let batch_started = Instant::now();
        let responses = self
            .app
            .scope(async move || {
                stream::iter(parsed_items)
                    .map(|(item, method)| execute_single(item, method, Arc::clone(&policy)))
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

async fn execute_single(
    item: HttpBatchItem,
    method: Method,
    policy: Arc<OutboundHttpPolicy>,
) -> HttpBatchItemResponse {
    let started = Instant::now();
    let requested_url = item.url.clone();

    if let Err(reason) = policy.validate_url(&item.url).await {
        return HttpBatchItemResponse {
            key: item.key,
            ok: false,
            status: None,
            url: requested_url,
            headers: BTreeMap::new(),
            body: None,
            error_kind: Some("policy_blocked".to_owned()),
            error_message: Some(reason),
            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
        };
    }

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
            if response.bytes().len() > policy.max_response_body_bytes {
                return HttpBatchItemResponse {
                    key: item.key,
                    ok: false,
                    status: Some(response.status().as_u16()),
                    url: response.url().to_owned(),
                    headers: BTreeMap::new(),
                    body: None,
                    error_kind: Some("response_too_large".to_owned()),
                    error_message: Some(format!(
                        "response body ({} bytes) exceeds configured limit ({} bytes)",
                        response.bytes().len(),
                        policy.max_response_body_bytes
                    )),
                    duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                };
            }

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
