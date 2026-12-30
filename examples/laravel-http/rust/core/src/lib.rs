//! Concurrent HTTP batch adapter powered by the official first-party `laravel-rust` crate.
//!
//! `laravel-rust` (`=0.1.4`, `default-features = false`) re-exports `laravel-rust-client` (`=0.1.4`)
//! as `laravel::http::client` and provides `laravel::Application::scope`, which installs the
//! `rustls` ring provider and binds the task-local application context required by the client.

mod budget;
mod dns;
mod policy;

use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::sync::Arc;
use std::time::{Duration, Instant};

use laravel::Application;
use laravel::config::Env;
use laravel::http::Method;
use laravel::http::client::{self, Client};
use laravel::stream::{self, StreamExt};
use serde::{Deserialize, Serialize};
use thiserror::Error;

use crate::budget::{ByteBudget, Reservation};
pub use crate::budget::{ResponseHold, json_text_len};
pub use crate::dns::{SafeDnsResolver, SsrfBlockedDnsError};
pub use crate::policy::{
    DEFAULT_MAX_BATCH_SIZE, DEFAULT_MAX_BATCH_TIMEOUT_MS, DEFAULT_MAX_REQUEST_BODY_BYTES,
    DEFAULT_MAX_RESPONSE_BODY_BYTES, DEFAULT_MAX_RESPONSE_HEADERS_BYTES,
    DEFAULT_MAX_TOTAL_RESPONSE_BYTES, MAX_BATCH_TIMEOUT_MS, MAX_ITEM_TIMEOUT_MS,
    OutboundHttpPolicy, clamp_batch_deadline_ms, clamp_max_batch_timeout_ms, is_blocked_ip,
    is_valid_host_pattern,
};

/// Default maximum concurrency when callers omit `max_concurrency`.
pub const DEFAULT_MAX_CONCURRENCY: usize = 16;

/// Upper bound on batch concurrency to prevent accidental socket exhaustion.
pub const MAX_ALLOWED_CONCURRENCY: usize = 1024;

/// Clamps requested batch concurrency to `[1, 1024]` (formally verified by AnTT).
///
/// @antt ensures: result >= 1 && result <= 1024
#[must_use]
pub const fn clamp_concurrency(requested: usize) -> usize {
    if requested < 1 {
        1
    } else if requested > 1024 {
        1024
    } else {
        requested
    }
}

const _: () = assert!(MAX_ALLOWED_CONCURRENCY == 1024);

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
///
/// Implements a manual [`fmt::Debug`] that redacts URL userinfo credentials, sensitive header
/// values (`authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `x-api-key`, `*token*`,
/// `*secret*`, `*key*`), and non-`None` request `body` payloads as `"[REDACTED]"`.
#[derive(Clone, Deserialize, Serialize)]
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

fn is_sensitive_header_name(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    matches!(
        lower.as_str(),
        "authorization" | "proxy-authorization" | "cookie" | "set-cookie" | "x-api-key"
    ) || lower.contains("token")
        || lower.contains("secret")
        || lower.contains("key")
}

fn redact_headers_for_debug(headers: &BTreeMap<String, String>) -> BTreeMap<&str, &str> {
    headers
        .iter()
        .map(|(name, value)| {
            let display_value = if is_sensitive_header_name(name) {
                "[REDACTED]"
            } else {
                value.as_str()
            };
            (name.as_str(), display_value)
        })
        .collect()
}

impl fmt::Debug for HttpBatchItem {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let safe_url = policy::redact_url_credentials(&self.url);
        let redacted_headers = redact_headers_for_debug(&self.headers);
        let redacted_body = self.body.as_ref().map(|_| "[REDACTED]");

        f.debug_struct("HttpBatchItem")
            .field("key", &self.key)
            .field("method", &self.method)
            .field("url", &safe_url)
            .field("headers", &redacted_headers)
            .field("body", &redacted_body)
            .field("content_type", &self.content_type)
            .field("timeout_ms", &self.timeout_ms)
            .finish()
    }
}

fn default_method() -> String {
    "GET".to_owned()
}

fn redact_header_values_for_debug(
    headers: &BTreeMap<String, Vec<String>>,
) -> BTreeMap<&str, Vec<&str>> {
    headers
        .iter()
        .map(|(name, values)| {
            let display_values = if is_sensitive_header_name(name) {
                vec!["[REDACTED]"; values.len()]
            } else {
                values.iter().map(String::as_str).collect()
            };
            (name.as_str(), display_values)
        })
        .collect()
}

/// Typed outcome for one request in the batch.
///
/// Implements a manual [`fmt::Debug`] that redacts URL userinfo credentials in `url` and
/// `error_message`, sensitive response header values (`authorization`, `proxy-authorization`,
/// `cookie`, `set-cookie`, `x-api-key`, `*token*`, `*secret*`, `*key*`), and non-`None` response
/// `body` payloads as `"[REDACTED]"`.
#[derive(Clone, Deserialize, Serialize)]
pub struct HttpBatchItemResponse {
    pub key: String,
    pub ok: bool,
    pub status: Option<u16>,
    pub url: String,
    pub headers: BTreeMap<String, String>,
    /// Lossless list of values for any response header that appeared more than once (e.g., `set-cookie`, `link`, `vary`).
    #[serde(default, skip_serializing_if = "BTreeMap::is_empty")]
    pub header_values: BTreeMap<String, Vec<String>>,
    pub body: Option<String>,
    pub error_kind: Option<String>,
    pub error_message: Option<String>,
    pub duration_ms: f64,
    /// Cached JSON-escaped byte length of `body` (including surrounding quotes) computed once during
    /// budget accounting so downstream serializers can pre-size and enforce frame limits in O(1).
    #[serde(skip)]
    pub body_json_len: usize,
}

impl HttpBatchItemResponse {
    /// Returns the exact JSON-escaped byte length of `body` (including quotes, or `4` for `null`),
    /// reusing the cached [`Self::body_json_len`] computed during HTTP body budgeting when present.
    #[must_use]
    pub fn effective_body_json_len(&self) -> usize {
        if self.body_json_len > 0 {
            self.body_json_len
        } else {
            self.body.as_deref().map_or(4, budget::json_text_len)
        }
    }

    /// Returns all response header values for `name` (case-insensitive), preserving repeated headers.
    #[must_use]
    pub fn all_header_values(&self, name: &str) -> Vec<&str> {
        for (key, values) in &self.header_values {
            if key.eq_ignore_ascii_case(name) {
                return values.iter().map(String::as_str).collect();
            }
        }
        for (key, value) in &self.headers {
            if key.eq_ignore_ascii_case(name) {
                return vec![value.as_str()];
            }
        }
        Vec::new()
    }
}

impl fmt::Debug for HttpBatchItemResponse {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        let safe_url = policy::redact_url_credentials(&self.url);
        let redacted_headers = redact_headers_for_debug(&self.headers);
        let redacted_header_values = redact_header_values_for_debug(&self.header_values);
        let redacted_body = self.body.as_ref().map(|_| "[REDACTED]");
        let safe_error_message = self
            .error_message
            .as_deref()
            .map(|m| policy::scrub_error_credentials(m, "", ""));

        f.debug_struct("HttpBatchItemResponse")
            .field("key", &self.key)
            .field("ok", &self.ok)
            .field("status", &self.status)
            .field("url", &safe_url)
            .field("headers", &redacted_headers)
            .field("header_values", &redacted_header_values)
            .field("body", &redacted_body)
            .field("error_kind", &self.error_kind)
            .field("error_message", &safe_error_message)
            .field("duration_ms", &self.duration_ms)
            .finish()
    }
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
/// and an immutable [`OutboundHttpPolicy`]. Clones share one response byte budget.
#[derive(Clone, Debug)]
pub struct LaravelHttpBridge {
    app: Application,
    policy: Arc<OutboundHttpPolicy>,
    default_timeout: Duration,
    response_budget: Arc<ByteBudget>,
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
        let block_private = policy.block_private_networks;

        let app = Application::configure()
            .replace_env(Env::default())
            .with_services(move |services| {
                let mut client = Client::new()
                    .timeout(timeout)
                    .connect_timeout(connect_timeout)
                    .user_agent(&user_agent);

                if disable_redirects || block_private {
                    client = client.configure_transport(move |mut transport| {
                        // A system proxy (HTTP(S)_PROXY) would resolve and connect for us, so the policy's
                        // resolver would check only the proxy's address, not the real target.
                        transport = transport.no_proxy();
                        if disable_redirects {
                            transport = transport
                                .redirect(laravel::http::client::reqwest::redirect::Policy::none());
                        }
                        if block_private {
                            // Eliminates DNS rebinding TOCTOU and double DNS lookups.
                            transport = transport.dns_resolver(Arc::new(SafeDnsResolver));
                        }
                        transport
                    });
                }

                services.instance(client);
            })
            .create();

        Self {
            app,
            response_budget: ByteBudget::new(policy.max_total_response_bytes),
            policy: Arc::new(policy),
            default_timeout: timeout,
        }
    }

    /// Returns the active outbound security policy.
    #[must_use]
    pub fn policy(&self) -> &OutboundHttpPolicy {
        &self.policy
    }

    /// Response body bytes that running batches hold now, out of `policy().max_total_response_bytes`.
    #[must_use]
    pub fn response_bytes_in_use(&self) -> usize {
        self.response_budget.used()
    }

    /// Executes all requests concurrently up to `max_concurrency`, preserving input order.
    ///
    /// The bodies of one call stay in the shared response budget until the call returns. Use
    /// [`Self::send_batch_held`] to keep them counted for longer.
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
        let (output, _hold) = self.send_batch_held(items, max_concurrency).await?;
        Ok(output)
    }

    /// Like [`Self::send_batch`], and also returns the [`ResponseHold`] of the kept bodies: they stay in the shared
    /// response budget until the hold is dropped.
    ///
    /// # Errors
    ///
    /// The same as [`Self::send_batch`].
    pub async fn send_batch_held(
        &self,
        items: Vec<HttpBatchItem>,
        max_concurrency: Option<usize>,
    ) -> Result<(HttpBatchOutput, ResponseHold), HttpBridgeError> {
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
        if concurrency != clamp_concurrency(concurrency) {
            return Err(HttpBridgeError::InvalidConcurrency(concurrency));
        }
        let concurrency = clamp_concurrency(concurrency);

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
            if let Err(reason) = self.policy.validate_headers_for_policy(&item.headers) {
                return Err(HttpBridgeError::InvalidHeaders {
                    key: item.key,
                    reason,
                });
            }
            if let Some(content_type) = item.content_type.as_deref() {
                if let Err(reason) =
                    OutboundHttpPolicy::validate_header_value("content-type", content_type)
                {
                    return Err(HttpBridgeError::InvalidHeaders {
                        key: item.key,
                        reason,
                    });
                }
                if let Some((_, header_ct)) = item
                    .headers
                    .iter()
                    .find(|(k, _)| k.eq_ignore_ascii_case("content-type"))
                    && !header_ct.trim().eq_ignore_ascii_case(content_type.trim())
                {
                    return Err(HttpBridgeError::InvalidHeaders {
                        key: item.key,
                        reason: "conflicting Content-Type between `content_type` field and request headers".to_owned(),
                    });
                }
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
        let budget = Arc::clone(&self.response_budget);
        let default_timeout = self.default_timeout;
        let batch_started = Instant::now();
        let batch_timeout_ms = policy::clamp_max_batch_timeout_ms(policy.max_batch_timeout_ms);
        let batch_deadline_at = batch_started
            .checked_add(Duration::from_millis(batch_timeout_ms))
            .unwrap_or(batch_started);
        let (responses, reservations): (Vec<_>, Vec<Option<Reservation>>) = self
            .app
            .scope(async move || {
                stream::iter(parsed_items)
                    .map(|(item, method)| {
                        execute_single(
                            item,
                            method,
                            Arc::clone(&policy),
                            default_timeout,
                            batch_deadline_at,
                            budget.reservation(),
                        )
                    })
                    .buffered(concurrency)
                    .collect::<Vec<_>>()
                    .await
            })
            .await
            .into_iter()
            .unzip();

        let output = HttpBatchOutput {
            responses,
            total_duration_ms: batch_started.elapsed().as_secs_f64() * 1000.0,
            crate_name: "laravel-rust (re-exporting laravel-rust-client)".to_owned(),
            crate_version: laravel::VERSION.to_owned(),
        };
        Ok((
            output,
            ResponseHold(reservations.into_iter().flatten().collect()),
        ))
    }
}

/// Sends one request. The returned reservation holds the kept body's bytes; it is empty when the item failed.
async fn execute_single(
    item: HttpBatchItem,
    method: Method,
    policy: Arc<OutboundHttpPolicy>,
    default_timeout: Duration,
    batch_deadline_at: Instant,
    mut reservation: Reservation,
) -> (HttpBatchItemResponse, Option<Reservation>) {
    let response = read_single(
        item,
        method,
        &policy,
        default_timeout,
        batch_deadline_at,
        &mut reservation,
    )
    .await;
    let keep = response.ok.then_some(reservation);
    (response, keep)
}

async fn read_single(
    item: HttpBatchItem,
    method: Method,
    policy: &OutboundHttpPolicy,
    default_timeout: Duration,
    batch_deadline_at: Instant,
    reservation: &mut Reservation,
) -> HttpBatchItemResponse {
    let started = Instant::now();
    let raw_url = item.url;
    let safe_requested_url = policy::redact_url_credentials(&raw_url);

    // Clamp the per-item deadline against remaining overall batch deadline budget so queued items
    // cannot extend a batch past `policy.max_batch_timeout_ms`.
    let batch_remaining = batch_deadline_at.saturating_duration_since(started);
    if batch_remaining.is_zero() {
        return HttpBatchItemResponse {
            key: item.key,
            ok: false,
            status: None,
            url: safe_requested_url,
            headers: BTreeMap::new(),
            header_values: BTreeMap::new(),
            body: None,
            error_kind: Some("timeout".to_owned()),
            error_message: Some(format!(
                "batch deadline of {} ms exceeded before request started",
                policy.max_batch_timeout_ms
            )),
            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
            body_json_len: 0,
        };
    }

    // In a streamed send the client's timeout limits each wait for a chunk; this deadline limits the whole request,
    // so a server that sends one byte at a time cannot hold the request open.
    let default_ms = u64::try_from(default_timeout.as_millis())
        .unwrap_or(policy::MAX_ITEM_TIMEOUT_MS)
        .max(1);
    let item_ms = item.timeout_ms.map_or(default_ms, |ms| {
        policy::clamp_timeout_ms(ms.max(1), policy::MAX_ITEM_TIMEOUT_MS)
    });
    let batch_rem_ms = u64::try_from(batch_remaining.as_millis())
        .unwrap_or(u64::MAX)
        .max(1);
    let clamped_ms = policy::clamp_batch_deadline_ms(item_ms, batch_rem_ms);
    let deadline = Duration::from_millis(clamped_ms).min(batch_remaining);

    let parsed_url = match policy.validate_url_preflight(&raw_url) {
        Ok(parsed) => parsed,
        Err(reason) => {
            let scrubbed_reason =
                policy::scrub_error_credentials(&reason, &raw_url, &safe_requested_url);
            return HttpBatchItemResponse {
                key: item.key,
                ok: false,
                status: None,
                url: safe_requested_url,
                headers: BTreeMap::new(),
                header_values: BTreeMap::new(),
                body: None,
                error_kind: Some("policy_blocked".to_owned()),
                error_message: Some(scrubbed_reason),
                duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                body_json_len: 0,
            };
        }
    };

    if let Some(body) = item.body.as_ref()
        && body.len() > policy.max_request_body_bytes
    {
        return HttpBatchItemResponse {
            key: item.key,
            ok: false,
            status: None,
            url: safe_requested_url,
            headers: BTreeMap::new(),
            header_values: BTreeMap::new(),
            body: None,
            error_kind: Some("request_too_large".to_owned()),
            error_message: Some(format!(
                "request body ({} bytes) exceeds configured limit ({} bytes)",
                body.len(),
                policy.max_request_body_bytes
            )),
            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
            body_json_len: 0,
        };
    }

    // Pass the canonicalized `url::Url` serialization that passed preflight validation so downstream
    // HTTP transport parsers see the exact same scheme, authority, and host.
    let is_head = method == Method::HEAD;
    let mut pending = client::request(method, parsed_url.as_str().to_owned());

    let has_body = item.body.is_some();
    for (name, value) in &item.headers {
        // When a body is present, `pending.body(..., content_type)` sets the single `Content-Type` header;
        // skipping it here prevents duplicate `Content-Type` headers on the wire.
        if has_body && name.eq_ignore_ascii_case("content-type") {
            continue;
        }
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

    // Always pass the clamped deadline to the HTTP client AND wrap stream establishment in tokio::time::timeout.
    pending = pending.timeout(deadline);

    // A streamed send: the body is read chunk by chunk and the read stops at the limit, so a large (or endless)
    // response never sits whole in memory.
    let stream_outcome = match tokio::time::timeout(deadline, pending.stream()).await {
        Ok(result) => result,
        Err(_) => {
            return HttpBatchItemResponse {
                key: item.key,
                ok: false,
                status: None,
                url: safe_requested_url,
                headers: BTreeMap::new(),
                header_values: BTreeMap::new(),
                body: None,
                error_kind: Some("timeout".to_owned()),
                error_message: Some(format!(
                    "response headers not received within {} ms",
                    deadline.as_millis()
                )),
                duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                body_json_len: 0,
            };
        }
    };

    match stream_outcome {
        Ok(response) => {
            let status = response.status().as_u16();
            let safe_response_url = policy::redact_url_credentials(response.url());

            // Enforce per-response header byte limit BEFORE cloning/streaming body.
            let raw_header_bytes = budget::headers_raw_bytes(response.headers());
            if raw_header_bytes > policy.max_response_headers_bytes {
                return HttpBatchItemResponse {
                    key: item.key,
                    ok: false,
                    status: Some(status),
                    url: safe_response_url,
                    headers: BTreeMap::new(),
                    header_values: BTreeMap::new(),
                    body: None,
                    error_kind: Some("response_headers_too_large".to_owned()),
                    error_message: Some(format!(
                        "response headers ({raw_header_bytes} bytes) exceed configured limit ({} bytes)",
                        policy.max_response_headers_bytes
                    )),
                    duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                    body_json_len: 0,
                };
            }

            // Reject responses with duplicate conflicting `Content-Type` headers (HTTP smuggling defense).
            if has_conflicting_content_type(response.headers()) {
                return HttpBatchItemResponse {
                    key: item.key,
                    ok: false,
                    status: Some(status),
                    url: safe_response_url,
                    headers: BTreeMap::new(),
                    header_values: BTreeMap::new(),
                    body: None,
                    error_kind: Some("invalid_response_headers".to_owned()),
                    error_message: Some(
                        "response contains duplicate conflicting Content-Type headers".to_owned(),
                    ),
                    duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                    body_json_len: 0,
                };
            }

            // Budget response header bytes BEFORE cloning/streaming body; extract BTreeMap only after body validation.
            let header_budget = budget::headers_budget_bytes(response.headers());
            if !reservation.grow(header_budget) {
                return HttpBatchItemResponse {
                    key: item.key,
                    ok: false,
                    status: Some(status),
                    url: safe_response_url,
                    headers: BTreeMap::new(),
                    header_values: BTreeMap::new(),
                    body: None,
                    error_kind: Some("response_budget_exceeded".to_owned()),
                    error_message: Some(format!(
                        "running batches already hold the sidecar's limit of {} response bytes; response headers rejected",
                        policy.max_total_response_bytes
                    )),
                    duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                    body_json_len: 0,
                };
            }
            let raw_headers = response.headers().clone();

            let limit = policy.max_response_body_bytes;
            let has_no_body = is_head || matches!(status, 100..=199 | 204 | 304);
            let mut body = Vec::new();
            if let Some(content_length) = raw_headers
                .get("content-length")
                .and_then(|value| value.to_str().ok())
                .and_then(|text| text.trim().parse::<u64>().ok())
            {
                if !has_no_body && content_length > limit as u64 {
                    return HttpBatchItemResponse {
                        key: item.key,
                        ok: false,
                        status: Some(status),
                        url: safe_response_url,
                        headers: BTreeMap::new(),
                        header_values: BTreeMap::new(),
                        body: None,
                        error_kind: Some("response_too_large".to_owned()),
                        error_message: Some(format!(
                            "response Content-Length ({content_length} bytes) exceeds configured limit ({limit} bytes)"
                        )),
                        duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                        body_json_len: 0,
                    };
                }
                if !has_no_body && content_length > policy.max_total_response_bytes as u64 {
                    return HttpBatchItemResponse {
                        key: item.key,
                        ok: false,
                        status: Some(status),
                        url: safe_response_url,
                        headers: BTreeMap::new(),
                        header_values: BTreeMap::new(),
                        body: None,
                        error_kind: Some("response_budget_exceeded".to_owned()),
                        error_message: Some(format!(
                            "response Content-Length ({content_length} bytes) exceeds sidecar total response budget ({} bytes)",
                            policy.max_total_response_bytes
                        )),
                        duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                        body_json_len: 0,
                    };
                }
                if !has_no_body && content_length > 0 {
                    let prealloc = (content_length as usize)
                        .min(limit)
                        .min(policy.max_total_response_bytes)
                        .min(256 * 1024);
                    let _ = body.try_reserve_exact(prealloc);
                }
            }
            let mut chunks = response.chunks();
            loop {
                let remaining = deadline.saturating_sub(started.elapsed());
                if remaining.is_zero() {
                    return HttpBatchItemResponse {
                        key: item.key,
                        ok: false,
                        status: Some(status),
                        url: safe_response_url,
                        headers: BTreeMap::new(),
                        header_values: BTreeMap::new(),
                        body: None,
                        error_kind: Some("timeout".to_owned()),
                        error_message: Some(format!(
                            "response body not complete within {} ms",
                            deadline.as_millis()
                        )),
                        duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                        body_json_len: 0,
                    };
                }
                let chunk = match tokio::time::timeout(remaining, chunks.next()).await {
                    Ok(Some(chunk)) => chunk,
                    Ok(None) => break,
                    Err(_) => {
                        return HttpBatchItemResponse {
                            key: item.key,
                            ok: false,
                            status: Some(status),
                            url: safe_response_url,
                            headers: BTreeMap::new(),
                            header_values: BTreeMap::new(),
                            body: None,
                            error_kind: Some("timeout".to_owned()),
                            error_message: Some(format!(
                                "response body not complete within {} ms",
                                deadline.as_millis()
                            )),
                            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                            body_json_len: 0,
                        };
                    }
                };
                let chunk = match chunk {
                    Ok(chunk) => chunk,
                    Err(error) => {
                        let scrubbed = policy::scrub_error_credentials(
                            &error.to_string(),
                            &raw_url,
                            &safe_response_url,
                        );
                        return HttpBatchItemResponse {
                            key: item.key,
                            ok: false,
                            status: Some(status),
                            url: safe_response_url,
                            headers: BTreeMap::new(),
                            header_values: BTreeMap::new(),
                            body: None,
                            error_kind: Some(classify_error(&error).to_owned()),
                            error_message: Some(scrubbed),
                            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                            body_json_len: 0,
                        };
                    }
                };
                let needed = body.len().saturating_add(chunk.len());
                if needed > limit {
                    return HttpBatchItemResponse {
                        key: item.key,
                        ok: false,
                        status: Some(status),
                        url: safe_response_url,
                        headers: BTreeMap::new(),
                        header_values: BTreeMap::new(),
                        body: None,
                        error_kind: Some("response_too_large".to_owned()),
                        error_message: Some(format!(
                            "response body exceeds configured limit ({limit} bytes); the read stopped at the limit"
                        )),
                        duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                        body_json_len: 0,
                    };
                }
                if !reservation.grow(chunk.len()) {
                    return HttpBatchItemResponse {
                        key: item.key,
                        ok: false,
                        status: Some(status),
                        url: safe_response_url,
                        headers: BTreeMap::new(),
                        header_values: BTreeMap::new(),
                        body: None,
                        error_kind: Some("response_budget_exceeded".to_owned()),
                        error_message: Some(format!(
                            "running batches already hold the sidecar's limit of {} response bytes; the read stopped",
                            policy.max_total_response_bytes
                        )),
                        duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                        body_json_len: 0,
                    };
                }
                if body.capacity() < needed {
                    let target = needed.max(body.capacity().saturating_mul(2)).min(limit);
                    let reserve_res = body
                        .try_reserve_exact(target.saturating_sub(body.len()))
                        .or_else(|_| body.try_reserve_exact(chunk.len()));
                    if reserve_res.is_err() {
                        return HttpBatchItemResponse {
                            key: item.key,
                            ok: false,
                            status: Some(status),
                            url: safe_response_url,
                            headers: BTreeMap::new(),
                            header_values: BTreeMap::new(),
                            body: None,
                            error_kind: Some("response_budget_exceeded".to_owned()),
                            error_message: Some(
                                "failed to allocate bounded response body buffer".to_owned(),
                            ),
                            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                            body_json_len: 0,
                        };
                    }
                }
                body.extend_from_slice(&chunk);
            }

            if body.is_empty() && body.capacity() > 0 {
                body = Vec::new();
            } else if body.capacity() > body.len().saturating_mul(2) && body.capacity() > 4096 {
                body.shrink_to_fit();
            }

            // Fast path: 99%+ of HTTP responses are valid UTF-8. `String::from_utf8` runs one SIMD
            // UTF-8 validation pass and reuses `body`'s allocation with zero copy (`body.len() <= limit`
            // is already enforced by the streaming chunk loop). Only non-UTF-8 binary responses fall
            // back to single-pass `utf8_lossy_metrics` before allocating a lossy `String`.
            let (body, body_json_len) = match String::from_utf8(body) {
                Ok(valid_utf8) => {
                    let valid_len = valid_utf8.len();
                    let body_json_len = budget::json_text_len(&valid_utf8);
                    let reply_copies = valid_len.saturating_add(body_json_len);
                    if !reservation.grow(reply_copies.saturating_sub(valid_len)) {
                        return HttpBatchItemResponse {
                            key: item.key,
                            ok: false,
                            status: Some(status),
                            url: safe_response_url,
                            headers: BTreeMap::new(),
                            header_values: BTreeMap::new(),
                            body: None,
                            error_kind: Some("response_budget_exceeded".to_owned()),
                            error_message: Some(format!(
                                "the reply copies of this body do not fit in the sidecar's limit of {} response bytes; the body was dropped",
                                policy.max_total_response_bytes
                            )),
                            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                            body_json_len: 0,
                        };
                    }
                    (valid_utf8, body_json_len)
                }
                Err(utf8_err) => {
                    let raw_bytes = utf8_err.into_bytes();
                    let raw_len = raw_bytes.len();
                    let metrics = budget::utf8_lossy_metrics(&raw_bytes);
                    if metrics.lossy_len > limit {
                        return HttpBatchItemResponse {
                            key: item.key,
                            ok: false,
                            status: Some(status),
                            url: safe_response_url,
                            headers: BTreeMap::new(),
                            header_values: BTreeMap::new(),
                            body: None,
                            error_kind: Some("response_too_large".to_owned()),
                            error_message: Some(format!(
                                "UTF-8 decoded response body ({} bytes) exceeds configured limit ({limit} bytes)",
                                metrics.lossy_len
                            )),
                            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                            body_json_len: 0,
                        };
                    }

                    let reply_copies = metrics.lossy_len.saturating_add(metrics.json_text_len);
                    if !reservation.grow(reply_copies.saturating_sub(raw_len)) {
                        return HttpBatchItemResponse {
                            key: item.key,
                            ok: false,
                            status: Some(status),
                            url: safe_response_url,
                            headers: BTreeMap::new(),
                            header_values: BTreeMap::new(),
                            body: None,
                            error_kind: Some("response_budget_exceeded".to_owned()),
                            error_message: Some(format!(
                                "the reply copies of this body do not fit in the sidecar's limit of {} response bytes; the body was dropped",
                                policy.max_total_response_bytes
                            )),
                            duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                            body_json_len: 0,
                        };
                    }
                    (
                        String::from_utf8_lossy(&raw_bytes).into_owned(),
                        metrics.json_text_len,
                    )
                }
            };

            // Extract response headers into owned strings only after body validation and budgeting succeed,
            // preserving multi-value headers (e.g., `set-cookie`, `link`, `vary`) without dropping duplicates.
            let mut headers = BTreeMap::new();
            let mut header_values = BTreeMap::new();
            for name in raw_headers.keys() {
                let key = name.as_str();
                let values: Vec<String> = raw_headers
                    .get_all(name)
                    .iter()
                    .filter_map(|value| value.to_str().ok().map(str::to_owned))
                    .collect();
                if values.is_empty() {
                    continue;
                }
                if values.len() == 1 {
                    if let Some(single) = values.into_iter().next() {
                        headers.insert(key.to_owned(), single);
                    }
                } else {
                    // RFC 9110 §5.3: `Set-Cookie` cannot be folded with `, ` because `Expires=` dates contain commas.
                    let separator = if key.eq_ignore_ascii_case("set-cookie") {
                        "\n"
                    } else {
                        ", "
                    };
                    headers.insert(key.to_owned(), values.join(separator));
                    header_values.insert(key.to_owned(), values);
                }
            }

            HttpBatchItemResponse {
                key: item.key,
                ok: true,
                status: Some(status),
                url: safe_response_url,
                headers,
                header_values,
                body: Some(body),
                error_kind: None,
                error_message: None,
                duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                body_json_len,
            }
        }
        Err(error) => {
            let error_kind = classify_error(&error);
            let scrubbed =
                policy::scrub_error_credentials(&error.to_string(), &raw_url, &safe_requested_url);

            HttpBatchItemResponse {
                key: item.key,
                ok: false,
                status: error.response().map(|r| r.status().as_u16()),
                url: safe_requested_url,
                headers: BTreeMap::new(),
                header_values: BTreeMap::new(),
                body: None,
                error_kind: Some(error_kind.to_owned()),
                error_message: Some(scrubbed),
                duration_ms: started.elapsed().as_secs_f64() * 1000.0,
                body_json_len: 0,
            }
        }
    }
}

/// Returns `true` when an HTTP response carries multiple `Content-Type` headers with conflicting
/// (or non-ASCII/unparseable) values.
fn has_conflicting_content_type(headers: &laravel::http::HeaderMap) -> bool {
    let mut first: Option<&str> = None;
    let mut saw_non_ascii = false;
    for value in headers.get_all("content-type") {
        let Ok(text) = value.to_str() else {
            if first.is_some() || saw_non_ascii {
                return true;
            }
            saw_non_ascii = true;
            continue;
        };
        if saw_non_ascii {
            return true;
        }
        let trimmed = text.trim();
        match first {
            None => first = Some(trimmed),
            Some(prev) if !prev.eq_ignore_ascii_case(trimmed) => return true,
            Some(_) => {}
        }
    }
    false
}

/// Maps a client error to the batch item's `error_kind`.
fn classify_error(error: &client::Error) -> &'static str {
    if dns::is_ssrf_dns_error(error) {
        return "policy_blocked";
    }
    match error {
        client::Error::Connection(conn) if conn.is_timeout() => "timeout",
        client::Error::Connection(_) => "connection",
        client::Error::Status(_) => "status",
        client::Error::Decode(_) => "decode",
        client::Error::Invalid(_) => "invalid",
        _ => "unknown",
    }
}

#[cfg(test)]
mod tests {
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    use tokio::net::TcpListener;

    use super::*;

    /// Serves one fixed answer to every connection: `head` then `body_len` bytes of `x`, one chunk per `gap`.
    async fn spawn_body_server(body_len: usize, chunk: usize, gap: Duration) -> String {
        let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
        let addr = listener.local_addr().expect("addr");
        tokio::spawn(async move {
            while let Ok((mut socket, _)) = listener.accept().await {
                tokio::spawn(async move {
                    let mut buf = vec![0u8; 8192];
                    let _ = socket.read(&mut buf).await;
                    let head = format!(
                        "HTTP/1.1 200 OK\r\nContent-Length: {body_len}\r\nConnection: close\r\n\r\n"
                    );
                    if socket.write_all(head.as_bytes()).await.is_err() {
                        return;
                    }
                    let mut sent = 0;
                    while sent < body_len {
                        let n = chunk.min(body_len - sent);
                        if socket.write_all(&vec![b'x'; n]).await.is_err() {
                            return;
                        }
                        sent += n;
                        tokio::time::sleep(gap).await;
                    }
                });
            }
        });
        format!("http://{addr}/")
    }

    fn one_get(url: &str, timeout_ms: Option<u64>) -> Vec<HttpBatchItem> {
        vec![HttpBatchItem {
            key: "a".to_owned(),
            method: "GET".to_owned(),
            url: url.to_owned(),
            headers: BTreeMap::new(),
            body: None,
            content_type: None,
            timeout_ms,
        }]
    }

    #[tokio::test]
    async fn hardening_response_over_the_limit_stops_the_read() {
        let url = spawn_body_server(64 * 1024, 4096, Duration::ZERO).await;
        let policy = OutboundHttpPolicy {
            max_response_body_bytes: 10 * 1024,
            ..OutboundHttpPolicy::default()
        };
        let bridge = LaravelHttpBridge::with_policy(5_000, 1_000, "test", policy);
        let out = bridge
            .send_batch(one_get(&url, None), None)
            .await
            .expect("batch");
        let item = &out.responses[0];
        assert!(!item.ok);
        assert_eq!(item.error_kind.as_deref(), Some("response_too_large"));
        assert!(item.body.is_none());
    }

    #[tokio::test]
    async fn hardening_response_under_the_limit_is_returned_whole() {
        let url = spawn_body_server(8 * 1024, 1024, Duration::ZERO).await;
        let policy = OutboundHttpPolicy {
            max_response_body_bytes: 10 * 1024,
            ..OutboundHttpPolicy::default()
        };
        let bridge = LaravelHttpBridge::with_policy(5_000, 1_000, "test", policy);
        let out = bridge
            .send_batch(one_get(&url, None), None)
            .await
            .expect("batch");
        let item = &out.responses[0];
        assert!(item.ok, "{:?}", item.error_message);
        assert_eq!(item.body.as_deref().map(str::len), Some(8 * 1024));
    }

    #[tokio::test]
    async fn hardening_slow_body_is_stopped_by_the_total_deadline() {
        // 100 chunks of 1 byte, 50 ms apart: each wait is short, the whole body takes about 5 s.
        let url = spawn_body_server(100, 1, Duration::from_millis(50)).await;
        let bridge =
            LaravelHttpBridge::with_policy(5_000, 1_000, "test", OutboundHttpPolicy::default());
        let started = Instant::now();
        let out = bridge
            .send_batch(one_get(&url, Some(400)), None)
            .await
            .expect("batch");
        let item = &out.responses[0];
        assert!(!item.ok);
        assert_eq!(item.error_kind.as_deref(), Some("timeout"));
        assert!(
            started.elapsed() < Duration::from_secs(2),
            "took {:?}",
            started.elapsed()
        );
    }

    #[tokio::test]
    async fn v060_enforces_response_header_cap_batch_deadline_and_host_guard() {
        // 1. Oversized response headers rejected before streaming body.
        let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
        let addr = listener.local_addr().expect("addr");
        tokio::spawn(async move {
            while let Ok((mut socket, _)) = listener.accept().await {
                tokio::spawn(async move {
                    let mut buf = vec![0u8; 4096];
                    let _ = socket.read(&mut buf).await;
                    let big_header = "a".repeat(2048);
                    let resp = format!(
                        "HTTP/1.1 200 OK\r\nX-Big: {big_header}\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok"
                    );
                    let _ = socket.write_all(resp.as_bytes()).await;
                });
            }
        });
        let big_hdr_url = format!("http://{addr}/");
        let policy = OutboundHttpPolicy {
            max_response_headers_bytes: 512,
            ..OutboundHttpPolicy::default()
        };
        let bridge = LaravelHttpBridge::with_policy(5_000, 1_000, "test", policy);
        let out = bridge
            .send_batch(one_get(&big_hdr_url, None), None)
            .await
            .expect("batch");
        assert!(!out.responses[0].ok);
        assert_eq!(
            out.responses[0].error_kind.as_deref(),
            Some("response_headers_too_large")
        );

        // 2. Overall batch deadline caps sequential queued items.
        let slow_url = spawn_body_server(10, 1, Duration::from_millis(40)).await;
        let deadline_policy = OutboundHttpPolicy {
            max_batch_timeout_ms: 250,
            ..OutboundHttpPolicy::default()
        };
        let bridge_dl = LaravelHttpBridge::with_policy(5_000, 1_000, "test", deadline_policy);
        let items: Vec<HttpBatchItem> = (0..3)
            .map(|i| HttpBatchItem {
                key: format!("k{i}"),
                method: "GET".to_owned(),
                url: slow_url.clone(),
                headers: BTreeMap::new(),
                body: None,
                content_type: None,
                timeout_ms: Some(2_000),
            })
            .collect();
        let started = Instant::now();
        let out_dl = bridge_dl
            .send_batch(items, Some(1))
            .await
            .expect("batch deadline");
        assert!(
            started.elapsed() < Duration::from_secs(2),
            "batch exceeded deadline: {:?}",
            started.elapsed()
        );
        assert_eq!(out_dl.responses[2].error_kind.as_deref(), Some("timeout"));

        // 3. Host header override rejected when allowed_hosts is set.
        let allow_policy = OutboundHttpPolicy {
            allowed_hosts: vec!["127.0.0.1".to_owned()],
            ..OutboundHttpPolicy::default()
        };
        let bridge_allow = LaravelHttpBridge::with_policy(5_000, 1_000, "test", allow_policy);
        let mut bad_item = one_get(&big_hdr_url, None).pop().expect("item");
        bad_item
            .headers
            .insert("Host".to_owned(), "internal.evil".to_owned());
        let err = bridge_allow
            .send_batch(vec![bad_item], None)
            .await
            .expect_err("Host override must be rejected");
        assert!(matches!(err, HttpBridgeError::InvalidHeaders { .. }));
    }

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
                            .write_all(
                                b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok",
                            )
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
        assert!(
            output.total_duration_ms < 350.0,
            "expected concurrent batch to complete under 350ms, took {:.1}ms",
            output.total_duration_ms
        );

        for (idx, res) in output.responses.iter().enumerate().take(5) {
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
    async fn validates_batch_errors_and_ssrf_policy() {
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

        let bad_header = vec![HttpBatchItem {
            key: "crlf".to_owned(),
            method: "GET".to_owned(),
            url: "https://example.com".to_owned(),
            headers: BTreeMap::from([("X-Test".to_owned(), "ok\r\nX-Injected: 1".to_owned())]),
            body: None,
            content_type: None,
            timeout_ms: None,
        }];
        assert!(matches!(
            bridge.send_batch(bad_header, None).await,
            Err(HttpBridgeError::InvalidHeaders { .. })
        ));

        let ssrf_bridge = LaravelHttpBridge::with_policy(
            5_000,
            2_000,
            "LaravelRustBridgeTest/0.1",
            OutboundHttpPolicy {
                block_private_networks: true,
                ..OutboundHttpPolicy::default()
            },
        );
        let blocked = ssrf_bridge
            .send_batch(
                vec![HttpBatchItem {
                    key: "metadata".to_owned(),
                    method: "GET".to_owned(),
                    url: "http://169.254.169.254/latest/meta-data/".to_owned(),
                    headers: BTreeMap::new(),
                    body: None,
                    content_type: None,
                    timeout_ms: Some(500),
                }],
                Some(1),
            )
            .await
            .expect("policy block should return a typed item response");
        assert!(!blocked.responses[0].ok);
        assert_eq!(
            blocked.responses[0].error_kind.as_deref(),
            Some("policy_blocked")
        );
    }

    #[test]
    fn v0100_http_batch_item_debug_redacts_url_credentials_and_sensitive_headers() {
        let item = HttpBatchItem {
            key: "billing".to_owned(),
            method: "POST".to_owned(),
            url: "https://alice:SUPER_SECRET_PW@api.example.com/v1/charges".to_owned(),
            headers: BTreeMap::from([
                ("Accept".to_owned(), "application/json".to_owned()),
                (
                    "Authorization".to_owned(),
                    "Bearer tok_live_999999".to_owned(),
                ),
                (
                    "Proxy-Authorization".to_owned(),
                    "Basic cHJveHk6c2VjcmV0".to_owned(),
                ),
                ("Cookie".to_owned(), "session=super_cookie_val".to_owned()),
                ("X-Api-Key".to_owned(), "api_key_secret_123".to_owned()),
                ("X-Csrf-Token".to_owned(), "csrf_tok_abc".to_owned()),
                ("X-Webhook-Secret".to_owned(), "whsec_xyz".to_owned()),
                ("X-Signing-Key".to_owned(), "sign_key_789".to_owned()),
                ("X-Request-Id".to_owned(), "req-visible-42".to_owned()),
            ]),
            body: Some("{\"amount\":100}".to_owned()),
            content_type: Some("application/json".to_owned()),
            timeout_ms: Some(5_000),
        };

        let rendered = format!("{item:?}");
        for secret in [
            "SUPER_SECRET_PW",
            "tok_live_999999",
            "cHJveHk6c2VjcmV0",
            "super_cookie_val",
            "api_key_secret_123",
            "csrf_tok_abc",
            "whsec_xyz",
            "sign_key_789",
        ] {
            assert!(
                !rendered.contains(secret),
                "Debug output leaked secret `{secret}`: {rendered}"
            );
        }

        assert!(rendered.contains("https://api.example.com/v1/charges"));
        assert!(rendered.contains("application/json"));
        assert!(rendered.contains("req-visible-42"));
        assert!(rendered.contains("[REDACTED]"));
    }

    #[test]
    fn v0100_clamp_concurrency_bounds() {
        assert_eq!(clamp_concurrency(0), 1);
        assert_eq!(clamp_concurrency(1), 1);
        assert_eq!(clamp_concurrency(16), 16);
        assert_eq!(
            clamp_concurrency(MAX_ALLOWED_CONCURRENCY),
            MAX_ALLOWED_CONCURRENCY
        );
        assert_eq!(clamp_concurrency(usize::MAX), MAX_ALLOWED_CONCURRENCY);
    }

    #[test]
    fn v0110_http_batch_item_response_debug_redacts_url_credentials_and_sensitive_headers() {
        let response = HttpBatchItemResponse {
            key: "session".to_owned(),
            ok: true,
            status: Some(200),
            url: "https://alice:RESP_URL_SECRET_PW@api.example.com/v1/session".to_owned(),
            headers: BTreeMap::from([
                ("content-type".to_owned(), "application/json".to_owned()),
                (
                    "set-cookie".to_owned(),
                    "sid=super_secret_cookie_999; HttpOnly".to_owned(),
                ),
                (
                    "authorization".to_owned(),
                    "Bearer resp_bearer_123".to_owned(),
                ),
                (
                    "proxy-authorization".to_owned(),
                    "Basic resp_proxy_456".to_owned(),
                ),
                ("cookie".to_owned(), "echoed_cookie=secret_789".to_owned()),
                ("x-api-key".to_owned(), "resp_api_key_abc".to_owned()),
                ("x-refresh-token".to_owned(), "refresh_tok_def".to_owned()),
                ("x-webhook-secret".to_owned(), "whsec_resp_ghi".to_owned()),
                ("x-idempotency-key".to_owned(), "idem_key_jkl".to_owned()),
                ("x-request-id".to_owned(), "resp-visible-77".to_owned()),
            ]),
            header_values: BTreeMap::from([(
                "set-cookie".to_owned(),
                vec![
                    "sid=super_secret_cookie_999; HttpOnly".to_owned(),
                    "csrf=second_secret_cookie_888; Path=/".to_owned(),
                ],
            )]),
            body: Some("{\"ok\":true}".to_owned()),
            error_kind: None,
            error_message: None,
            duration_ms: 12.5,
            body_json_len: 0,
        };

        let rendered = format!("{response:?}");
        for secret in [
            "RESP_URL_SECRET_PW",
            "super_secret_cookie_999",
            "second_secret_cookie_888",
            "resp_bearer_123",
            "resp_proxy_456",
            "secret_789",
            "resp_api_key_abc",
            "refresh_tok_def",
            "whsec_resp_ghi",
            "idem_key_jkl",
        ] {
            assert!(
                !rendered.contains(secret),
                "HttpBatchItemResponse Debug leaked secret `{secret}`: {rendered}"
            );
        }

        assert!(rendered.contains("https://api.example.com/v1/session"));
        assert!(rendered.contains("application/json"));
        assert!(rendered.contains("resp-visible-77"));
        assert!(rendered.contains("[REDACTED]"));
    }

    #[test]
    fn v0140_http_batch_item_response_debug_redacts_error_message_credentials() {
        let response = HttpBatchItemResponse {
            key: "err-item".to_owned(),
            ok: false,
            status: None,
            url: "https://api.example.com/v1".to_owned(),
            headers: BTreeMap::new(),
            header_values: BTreeMap::new(),
            body: None,
            error_kind: Some("connect".to_owned()),
            error_message: Some(
                "error sending request for https://alice:ERR_MSG_SECRET_PW@api.example.com/v1 and https://bob:8080 /slash_pw@internal.svc/v2"
                    .to_owned(),
            ),
            duration_ms: 4.2,
            body_json_len: 0,
        };

        let rendered = format!("{response:?}");
        assert!(
            !rendered.contains("ERR_MSG_SECRET_PW"),
            "Debug leaked error_message secret: {rendered}"
        );
        assert!(
            !rendered.contains("slash_pw"),
            "Debug leaked space+slash secret: {rendered}"
        );
        assert!(
            !rendered.contains("alice:"),
            "Debug leaked username: {rendered}"
        );
        assert!(
            rendered.contains("https://api.example.com/v1"),
            "Debug dropped sanitized URL: {rendered}"
        );
        assert!(
            rendered.contains("https://internal.svc/v2"),
            "Debug dropped second sanitized URL: {rendered}"
        );
    }

    #[tokio::test]
    async fn v0150_preserves_multi_value_response_headers_and_rejects_duplicate_conflicting_content_type()
     {
        use std::sync::{Arc, Mutex};

        let captured_request = Arc::new(Mutex::new(String::new()));
        let captured_clone = Arc::clone(&captured_request);

        let listener = TcpListener::bind("127.0.0.1:0").await.expect("bind");
        let addr = listener.local_addr().expect("local addr");
        tokio::spawn(async move {
            while let Ok((mut socket, _)) = listener.accept().await {
                let captured = Arc::clone(&captured_clone);
                tokio::spawn(async move {
                    let mut buf = vec![0u8; 8192];
                    let n = socket.read(&mut buf).await.unwrap_or(0);
                    let req_text = String::from_utf8_lossy(&buf[..n]).into_owned();
                    let first_line = req_text.lines().next().unwrap_or("");
                    if first_line.contains("/multi") {
                        let resp = concat!(
                            "HTTP/1.1 200 OK\r\n",
                            "Content-Type: application/json\r\n",
                            "Set-Cookie: sid=alpha_secret_1; Path=/; Expires=Wed, 21 Oct 2026 07:28:00 GMT\r\n",
                            "Set-Cookie: csrf=beta_secret_2; Path=/\r\n",
                            "Vary: Accept-Encoding\r\n",
                            "Vary: Origin\r\n",
                            "Link: <https://example.com/p2>; rel=\"next\"\r\n",
                            "Link: <https://example.com/p1>; rel=\"prev\"\r\n",
                            "Content-Length: 11\r\n",
                            "Connection: close\r\n\r\n",
                            "{\"ok\":true}"
                        );
                        let _ = socket.write_all(resp.as_bytes()).await;
                    } else if first_line.contains("/smuggle") {
                        let resp = concat!(
                            "HTTP/1.1 200 OK\r\n",
                            "Content-Type: text/plain\r\n",
                            "Content-Type: text/html\r\n",
                            "Content-Length: 4\r\n",
                            "Connection: close\r\n\r\n",
                            "evil"
                        );
                        let _ = socket.write_all(resp.as_bytes()).await;
                    } else if first_line.contains("/post-check") {
                        *captured.lock().unwrap() = req_text;
                        let resp = concat!(
                            "HTTP/1.1 200 OK\r\n",
                            "Content-Type: application/json\r\n",
                            "Content-Length: 2\r\n",
                            "Connection: close\r\n\r\n",
                            "{}"
                        );
                        let _ = socket.write_all(resp.as_bytes()).await;
                    }
                });
            }
        });

        let bridge = LaravelHttpBridge::new(5_000, 1_000, "Wave47Test/0.15.0");

        // 1. Multi-value response headers (Set-Cookie, Vary, Link) are preserved losslessly.
        let out = bridge
            .send_batch(
                vec![
                    HttpBatchItem {
                        key: "multi".to_owned(),
                        method: "GET".to_owned(),
                        url: format!("http://{addr}/multi"),
                        headers: BTreeMap::new(),
                        body: None,
                        content_type: None,
                        timeout_ms: Some(3_000),
                    },
                    HttpBatchItem {
                        key: "smuggle".to_owned(),
                        method: "GET".to_owned(),
                        url: format!("http://{addr}/smuggle"),
                        headers: BTreeMap::new(),
                        body: None,
                        content_type: None,
                        timeout_ms: Some(3_000),
                    },
                    HttpBatchItem {
                        key: "post-check".to_owned(),
                        method: "POST".to_owned(),
                        url: format!("http://{addr}/post-check"),
                        headers: BTreeMap::from([(
                            "Content-Type".to_owned(),
                            "application/json".to_owned(),
                        )]),
                        body: Some("{\"a\":1}".to_owned()),
                        content_type: Some("application/json".to_owned()),
                        timeout_ms: Some(3_000),
                    },
                ],
                Some(3),
            )
            .await
            .expect("batch runs");

        let multi = &out.responses[0];
        assert!(multi.ok, "multi response should succeed: {multi:?}");
        assert_eq!(
            multi.all_header_values("set-cookie"),
            vec![
                "sid=alpha_secret_1; Path=/; Expires=Wed, 21 Oct 2026 07:28:00 GMT",
                "csrf=beta_secret_2; Path=/",
            ]
        );
        assert_eq!(
            multi.all_header_values("vary"),
            vec!["Accept-Encoding", "Origin"]
        );
        assert_eq!(
            multi.all_header_values("link"),
            vec![
                "<https://example.com/p2>; rel=\"next\"",
                "<https://example.com/p1>; rel=\"prev\"",
            ]
        );
        assert_eq!(
            multi.headers.get("vary").map(String::as_str),
            Some("Accept-Encoding, Origin")
        );
        assert!(
            multi
                .headers
                .get("set-cookie")
                .is_some_and(|v| v.contains("alpha_secret_1") && v.contains("beta_secret_2"))
        );
        // Debug redacts sensitive Set-Cookie in BOTH headers and header_values.
        let debug_multi = format!("{multi:?}");
        assert!(!debug_multi.contains("alpha_secret_1"));
        assert!(!debug_multi.contains("beta_secret_2"));

        // 2. Duplicate conflicting response Content-Type headers are rejected.
        let smuggle = &out.responses[1];
        assert!(!smuggle.ok);
        assert_eq!(
            smuggle.error_kind.as_deref(),
            Some("invalid_response_headers")
        );
        assert!(
            smuggle
                .error_message
                .as_deref()
                .is_some_and(|m| m.contains("conflicting Content-Type"))
        );

        // 3. Matching Content-Type header + body sends exactly ONE Content-Type on the wire.
        assert!(out.responses[2].ok);
        let raw_post = captured_request.lock().unwrap().clone();
        let ct_lines = raw_post
            .lines()
            .filter(|line| line.to_ascii_lowercase().starts_with("content-type:"))
            .count();
        assert_eq!(
            ct_lines, 1,
            "expected exactly 1 Content-Type header on wire, got {ct_lines} in:\n{raw_post}"
        );

        // 4. Duplicate Content-Type keys in request headers and conflicting content_type are rejected.
        let dup_headers_err = bridge
            .send_batch(
                vec![HttpBatchItem {
                    key: "dup".to_owned(),
                    method: "POST".to_owned(),
                    url: format!("http://{addr}/post-check"),
                    headers: BTreeMap::from([
                        ("Content-Type".to_owned(), "text/plain".to_owned()),
                        ("content-type".to_owned(), "application/json".to_owned()),
                    ]),
                    body: Some("hi".to_owned()),
                    content_type: None,
                    timeout_ms: None,
                }],
                None,
            )
            .await
            .expect_err("duplicate request Content-Type headers must be rejected");
        assert!(dup_headers_err.to_string().contains("Content-Type"));

        let conflict_err = bridge
            .send_batch(
                vec![HttpBatchItem {
                    key: "conflict".to_owned(),
                    method: "POST".to_owned(),
                    url: format!("http://{addr}/post-check"),
                    headers: BTreeMap::from([("Content-Type".to_owned(), "text/plain".to_owned())]),
                    body: Some("hi".to_owned()),
                    content_type: Some("application/json".to_owned()),
                    timeout_ms: None,
                }],
                None,
            )
            .await
            .expect_err("conflicting content_type and header must be rejected");
        assert!(
            conflict_err
                .to_string()
                .contains("conflicting Content-Type")
        );
    }

    #[test]
    fn v0160_wave48_non_ascii_first_content_type_and_body_debug_redaction() {
        use laravel::http::header::{HeaderMap, HeaderValue};

        // 1. Non-ASCII first Content-Type followed by ASCII or non-ASCII Content-Type MUST be detected.
        let mut non_ascii_then_ascii = HeaderMap::new();
        non_ascii_then_ascii.append("content-type", HeaderValue::from_bytes(b"\xff").unwrap());
        non_ascii_then_ascii.append("content-type", HeaderValue::from_static("application/json"));
        assert!(has_conflicting_content_type(&non_ascii_then_ascii));

        let mut non_ascii_then_non_ascii = HeaderMap::new();
        non_ascii_then_non_ascii.append("content-type", HeaderValue::from_bytes(b"\xff").unwrap());
        non_ascii_then_non_ascii.append("content-type", HeaderValue::from_bytes(b"\xfe").unwrap());
        assert!(has_conflicting_content_type(&non_ascii_then_non_ascii));

        let mut ascii_then_non_ascii = HeaderMap::new();
        ascii_then_non_ascii.append("content-type", HeaderValue::from_static("application/json"));
        ascii_then_non_ascii.append("content-type", HeaderValue::from_bytes(b"\xff").unwrap());
        assert!(has_conflicting_content_type(&ascii_then_non_ascii));

        // Single non-ASCII or duplicate case/whitespace-equivalent ASCII headers are not conflicting.
        let mut single_non_ascii = HeaderMap::new();
        single_non_ascii.append("content-type", HeaderValue::from_bytes(b"\xff").unwrap());
        assert!(!has_conflicting_content_type(&single_non_ascii));

        let mut matching_ascii = HeaderMap::new();
        matching_ascii.append("content-type", HeaderValue::from_static("application/json"));
        matching_ascii.append(
            "content-type",
            HeaderValue::from_static("  APPLICATION/JSON  "),
        );
        assert!(!has_conflicting_content_type(&matching_ascii));

        let mut conflicting_ascii = HeaderMap::new();
        conflicting_ascii.append("content-type", HeaderValue::from_static("application/json"));
        conflicting_ascii.append("content-type", HeaderValue::from_static("text/html"));
        assert!(has_conflicting_content_type(&conflicting_ascii));

        // 2. HttpBatchItem and HttpBatchItemResponse Debug MUST redact non-None bodies as "[REDACTED]".
        let item_with_body = HttpBatchItem {
            key: "secret-req".to_owned(),
            method: "POST".to_owned(),
            url: "https://api.example.com/v1".to_owned(),
            headers: BTreeMap::new(),
            body: Some("{\"password\":\"hunter2-req-secret\"}".to_owned()),
            content_type: Some("application/json".to_owned()),
            timeout_ms: None,
        };
        let rendered_item = format!("{item_with_body:?}");
        assert!(!rendered_item.contains("hunter2-req-secret"));
        assert!(rendered_item.contains("body: Some(\"[REDACTED]\")"));

        let item_without_body = HttpBatchItem {
            body: None,
            ..item_with_body
        };
        assert!(format!("{item_without_body:?}").contains("body: None"));

        let resp_with_body = HttpBatchItemResponse {
            key: "secret-resp".to_owned(),
            ok: true,
            status: Some(200),
            url: "https://api.example.com/v1".to_owned(),
            headers: BTreeMap::new(),
            header_values: BTreeMap::new(),
            body: Some("{\"access_token\":\"tok_live_987654\"}".to_owned()),
            error_kind: None,
            error_message: None,
            duration_ms: 1.5,
            body_json_len: 0,
        };
        let rendered_resp = format!("{resp_with_body:?}");
        assert!(!rendered_resp.contains("tok_live_987654"));
        assert!(rendered_resp.contains("body: Some(\"[REDACTED]\")"));

        let resp_without_body = HttpBatchItemResponse {
            body: None,
            ..resp_with_body
        };
        assert!(format!("{resp_without_body:?}").contains("body: None"));
    }
}
