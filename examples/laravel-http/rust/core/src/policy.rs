//! Outbound HTTP security policy: scheme validation, header injection prevention, SSRF
//! protection against private/link-local/metadata IP ranges, host allowlisting, and response
//! size capping.

use std::collections::BTreeMap;
use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};

use laravel::http::header::{HeaderName, HeaderValue};
use url::Url;

/// Default maximum response body accepted per request (8 MiB).
pub const DEFAULT_MAX_RESPONSE_BODY_BYTES: usize = 8 * 1024 * 1024;

/// Default maximum response headers footprint accepted per request (64 KiB).
pub const DEFAULT_MAX_RESPONSE_HEADERS_BYTES: usize = 64 * 1024;

/// Default maximum request body accepted per request (4 MiB).
pub const DEFAULT_MAX_REQUEST_BODY_BYTES: usize = 4 * 1024 * 1024;

/// Default maximum requests accepted in a single batch.
pub const DEFAULT_MAX_BATCH_SIZE: usize = 1024;

/// Default maximum of response body bytes held at the same time by all batches of one bridge (256 MiB).
pub const DEFAULT_MAX_TOTAL_RESPONSE_BYTES: usize = 256 * 1024 * 1024;

/// Default maximum total wall-clock timeout across an entire `send_batch` call (5 minutes).
pub const DEFAULT_MAX_BATCH_TIMEOUT_MS: u64 = 300_000;

/// Security policy applied to every outgoing request dispatched by [`crate::LaravelHttpBridge`].
#[derive(Debug, Clone)]
pub struct OutboundHttpPolicy {
    /// Rejects loopback, RFC1918, link-local (including cloud metadata 169.254.169.254), ULA,
    /// and IPv4-mapped private IPv6 destinations atomically inside the transport DNS resolver.
    pub block_private_networks: bool,
    /// Optional host allowlist (`example.com` for exact match, `*.example.com` for subdomains).
    pub allowed_hosts: Vec<String>,
    /// Maximum number of requests accepted in one `send_batch` call.
    pub max_batch_size: usize,
    /// Maximum request body size permitted per request before rejecting with `request_too_large`.
    pub max_request_body_bytes: usize,
    /// Maximum response body size kept per request before rejecting with `response_too_large`.
    pub max_response_body_bytes: usize,
    /// Maximum response header bytes permitted per request before rejecting with `response_headers_too_large`.
    pub max_response_headers_bytes: usize,
    /// Maximum response body bytes held at the same time by all running batches of one bridge (all its clones and
    /// all connections). A body that does not fit fails with `response_budget_exceeded`.
    pub max_total_response_bytes: usize,
    /// Maximum total wall-clock deadline for one `send_batch` call in milliseconds.
    pub max_batch_timeout_ms: u64,
}

impl Default for OutboundHttpPolicy {
    fn default() -> Self {
        Self {
            block_private_networks: false,
            allowed_hosts: Vec::new(),
            max_batch_size: DEFAULT_MAX_BATCH_SIZE,
            max_request_body_bytes: DEFAULT_MAX_REQUEST_BODY_BYTES,
            max_response_body_bytes: DEFAULT_MAX_RESPONSE_BODY_BYTES,
            max_response_headers_bytes: DEFAULT_MAX_RESPONSE_HEADERS_BYTES,
            max_total_response_bytes: DEFAULT_MAX_TOTAL_RESPONSE_BYTES,
            max_batch_timeout_ms: DEFAULT_MAX_BATCH_TIMEOUT_MS,
        }
    }
}

/// Maximum per-item HTTP timeout accepted from callers (5 minutes), preventing unbounded socket pinning.
pub const MAX_ITEM_TIMEOUT_MS: u64 = 300_000;

/// Maximum wall-clock timeout accepted for an entire `send_batch` call (24 hours), preventing
/// `Instant + Duration` overflow panics when callers pass extreme values such as `u64::MAX`.
pub const MAX_BATCH_TIMEOUT_MS: u64 = 86_400_000;

/// Clamps `max_batch_timeout_ms` to `[1, 86_400_000]` (formally verified by AnTT).
///
/// @antt ensures: result >= 1 && result <= 86400000
#[must_use]
pub const fn clamp_max_batch_timeout_ms(ms: u64) -> u64 {
    if ms < 1 {
        1
    } else if ms > 86_400_000 {
        86_400_000
    } else {
        ms
    }
}

const _: () = assert!(MAX_BATCH_TIMEOUT_MS == 86_400_000);

/// Clamps a positive per-item timeout in milliseconds to `max_ms` (formally verified by AnTT).
///
/// @antt requires: ms >= 1 && max_ms >= 1
/// @antt ensures: result >= 1 && result <= max_ms && result <= ms
#[must_use]
pub const fn clamp_timeout_ms(ms: u64, max_ms: u64) -> u64 {
    if ms > max_ms { max_ms } else { ms }
}

/// Clamps an item's effective deadline against remaining batch deadline budget (formally verified by AnTT).
///
/// @antt requires: item_ms >= 1 && batch_remaining_ms >= 1
/// @antt ensures: result >= 1 && result <= item_ms && result <= batch_remaining_ms
#[must_use]
pub const fn clamp_batch_deadline_ms(item_ms: u64, batch_remaining_ms: u64) -> u64 {
    if item_ms > batch_remaining_ms {
        batch_remaining_ms
    } else {
        item_ms
    }
}

impl OutboundHttpPolicy {
    /// Strict production preset blocking loopback, private, and link-local/metadata networks.
    #[must_use]
    pub fn strict_production() -> Self {
        Self {
            block_private_networks: true,
            ..Self::default()
        }
    }

    /// Validates a single header value (such as `content_type` or `user-agent`) for CR/LF/NUL injection and HTTP header syntax.
    ///
    /// # Errors
    ///
    /// Returns a human-readable validation error if `value` contains CR/LF/NUL or invalid HTTP header characters.
    pub fn validate_header_value(name: &str, value: &str) -> Result<(), String> {
        if value.bytes().any(|b| matches!(b, b'\r' | b'\n' | 0)) {
            return Err(format!(
                "header `{name}` contains invalid control characters"
            ));
        }
        if HeaderValue::from_str(value).is_err() {
            return Err(format!(
                "header `{name}` contains invalid HTTP header value characters"
            ));
        }
        Ok(())
    }

    /// Validates header names and values for CR/LF/NUL injection, strict `HeaderName`/`HeaderValue` syntax,
    /// and duplicate `Content-Type` header keys (HTTP request smuggling defense).
    pub(crate) fn validate_headers(headers: &BTreeMap<String, String>) -> Result<(), String> {
        let mut content_type_count = 0usize;
        for (name, value) in headers {
            if name.trim().is_empty() || name.bytes().any(|b| matches!(b, b'\r' | b'\n' | 0)) {
                return Err(format!(
                    "header `{name}` contains invalid control characters"
                ));
            }
            if HeaderName::from_bytes(name.as_bytes()).is_err() {
                return Err(format!("header `{name}` is not a valid HTTP header name"));
            }
            Self::validate_header_value(name, value)?;
            if name.eq_ignore_ascii_case("content-type") {
                content_type_count += 1;
                if content_type_count > 1 {
                    return Err("duplicate Content-Type headers are not permitted".to_owned());
                }
            }
        }
        Ok(())
    }

    /// Validates headers against syntax rules and blocks `Host` header override when `allowed_hosts` is configured.
    pub(crate) fn validate_headers_for_policy(
        &self,
        headers: &BTreeMap<String, String>,
    ) -> Result<(), String> {
        Self::validate_headers(headers)?;
        if !self.allowed_hosts.is_empty()
            && headers.keys().any(|name| name.eq_ignore_ascii_case("host"))
        {
            return Err(
                "overriding the `Host` header is not permitted when `allowed_hosts` is configured"
                    .to_owned(),
            );
        }
        Ok(())
    }

    /// Validates URL scheme, optional host allowlist, and literal IP restrictions synchronously.
    ///
    /// Hostname DNS validation runs atomically inside [`crate::dns::SafeDnsResolver`] attached to
    /// `reqwest`'s connector so DNS is resolved only once and DNS-rebinding TOCTOU is eliminated.
    pub(crate) fn validate_url_preflight(&self, raw_url: &str) -> Result<Url, String> {
        if raw_url.bytes().any(|b| b.is_ascii_control()) {
            return Err("invalid URL: contains invalid control characters".to_owned());
        }

        let parsed = Url::parse(raw_url).map_err(|error| format!("invalid URL: {error}"))?;

        match parsed.scheme() {
            "http" | "https" => {}
            scheme => {
                return Err(format!(
                    "scheme `{scheme}` is not permitted (only http and https are allowed)"
                ));
            }
        }

        let host = parsed
            .host_str()
            .ok_or_else(|| "URL must contain a host".to_owned())?;

        if !self.allowed_hosts.is_empty() && !host_matches_allowlist(host, &self.allowed_hosts) {
            return Err(format!("host `{host}` is not in the outbound allowlist"));
        }

        if self.block_private_networks {
            // Reject literal blocked IP hosts immediately before touching the HTTP transport.
            let stripped = host.trim_start_matches('[').trim_end_matches(']');
            if let Ok(ip) = stripped.parse::<IpAddr>()
                && is_blocked_ip(ip)
            {
                return Err(format!(
                    "destination IP `{ip}` is blocked by private-network SSRF policy"
                ));
            }
        }

        Ok(parsed)
    }
}

/// If `\r`/`\n` at `nl_pos` splits an embedded URL authority (rather than starting a separate prose
/// line such as `\ncontact ops@example.com`), returns the exclusive end offset in `rest` of the
/// authority continuation containing `@`.
///
/// Skips ASCII `\t` (`0x09`) alongside `\r`/`\n` to match WHATWG `Url::parse` stripping while
/// keeping ASCII space (`' '`) as a prose boundary.
fn crlf_authority_continuation_end(rest: &str, nl_pos: usize) -> Option<usize> {
    crlf_authority_continuation_end_ex(rest, nl_pos, false, None)
}

fn crlf_authority_continuation_end_ex(
    rest: &str,
    nl_pos: usize,
    allow_spaces: bool,
    token_for_prose_check: Option<&str>,
) -> Option<usize> {
    let bytes = rest.as_bytes();
    let mut idx = nl_pos;
    let mut first_at: Option<usize> = None;
    let mut end = nl_pos;

    while idx < bytes.len() {
        match bytes[idx] {
            b'\r' | b'\n' | b'\t' => {
                idx += 1;
            }
            b' ' => {
                if !allow_spaces || first_at.is_some() {
                    break;
                }
                idx += 1;
                end = idx;
            }
            b'/' | b'?' | b'#' => {
                if first_at.is_some() {
                    break;
                }
                idx += 1;
                end = idx;
            }
            _ => {
                if rest[idx..].starts_with("://") {
                    idx += 3;
                    end = idx;
                    continue;
                }
                if bytes[idx] == b'@' {
                    first_at.get_or_insert(idx);
                }
                idx += 1;
                end = idx;
            }
        }
    }

    let at_pos = first_at?;
    if allow_spaces
        && let Some(token) = token_for_prose_check
        && !looks_like_trailing_userinfo(token, &rest[nl_pos..at_pos])
    {
        return None;
    }

    Some(end)
}

/// Returns `true` when `segment` ends with a non-empty valid RFC 3986 scheme token
/// (`[A-Za-z][A-Za-z0-9+.-]*`). Whitespace, control characters, digits, or punctuation immediately
/// preceding `://` indicate a schemeless `://` rather than a separate chained URL.
fn ends_with_rfc3986_scheme(segment: &str) -> bool {
    let bytes = segment.as_bytes();
    let mut start = bytes.len();
    while start > 0 {
        let b = bytes[start - 1];
        if b.is_ascii_alphanumeric() || matches!(b, b'+' | b'-' | b'.') {
            start -= 1;
        } else {
            break;
        }
    }
    start < bytes.len() && bytes[start].is_ascii_alphabetic()
}

/// Returns `true` when a post-whitespace `@` on the same line after a pathless URL token looks
/// like malformed whitespace-split userinfo rather than an unrelated prose email (such as
/// `"error connecting to https://api.service.internal (contact ops@example.com for help)"`).
fn looks_like_trailing_userinfo(token: &str, before_first_at: &str) -> bool {
    // WHATWG URL parsing strips ASCII tabs/CR/LF inside authorities; a tab-split continuation
    // without any ASCII space before `@` is always authority userinfo, never prose.
    if !before_first_at.contains(' ') {
        return true;
    }

    let bytes = before_first_at.as_bytes();
    let has_token_colon = token.contains(':');
    for (i, &b) in bytes.iter().enumerate() {
        if matches!(b, b'(' | b')' | b',' | b';') {
            let next_is_ws = bytes.get(i + 1).is_some_and(|nb| nb.is_ascii_whitespace());
            let prev_is_ws = i == 0 || bytes[i - 1].is_ascii_whitespace();
            if next_is_ws {
                return false;
            }
            if b == b'(' && prev_is_ws && bytes[i + 1..].iter().any(|nb| nb.is_ascii_whitespace()) {
                return false;
            }
            if prev_is_ws && !has_token_colon {
                return false;
            }
        }
    }

    if has_token_colon {
        return true;
    }

    if token.ends_with([',', ';', ')']) {
        return false;
    }

    let trimmed = before_first_at.trim_start_matches(|c: char| c.is_whitespace() || c.is_control());
    !trimmed.chars().any(|c| c.is_whitespace() || c.is_control())
}

/// Returns `true` when a backslash `\` appears before `@` prior to any `/`, `?`, `#`, space, or
/// newline in an authority segment. WHATWG `Url::parse` treats `\` as `/` in special schemes
/// (`http`/`https`), which would otherwise classify `https://alice\secret@example.com` as
/// credential-free host `alice` + path `/secret@example.com`.
fn has_backslash_before_at(rest: &str) -> bool {
    let mut saw_backslash = false;
    for b in rest.bytes() {
        match b {
            b'\\' => saw_backslash = true,
            b'@' => return saw_backslash,
            b'/' | b'?' | b'#' | b' ' | b'\r' | b'\n' => return false,
            _ => {}
        }
    }
    false
}

/// Returns `(scan_end, has_malformed_sep)` for scanning a URL authority immediately after `://`.
///
/// Normally bounds scanning at the next `://` when it is preceded by a delimiter and a valid
/// RFC 3986 scheme token so chained/embedded URLs (e.g.
/// `http://proxy/https://alice:secret@internal.svc/v1`) are processed independently. However,
/// when the slice before a `://` contains no `/`, `?`, `#`, whitespace, or control chars (e.g.
/// `https://alice:foo://bar@badhost/v1`), or when `://` is schemeless (e.g.
/// `https://alice:secret ://foo@example.com/v1` or `https://alice:secret\t://foo@example.com/v1`),
/// and an `@` appears later before any newline (or inside an embedded `\r`/`\n`/`\t` authority
/// continuation), that `://` belongs to malformed userinfo rather than a separate URL — so
/// scanning continues past it up to the next real URL boundary or line end.
fn malformed_authority_scan_end(rest: &str) -> (usize, bool) {
    let raw_line_end = rest.find(['\n', '\r']).unwrap_or(rest.len());
    let line_end = if raw_line_end < rest.len() {
        crlf_authority_continuation_end(rest, raw_line_end).unwrap_or(raw_line_end)
    } else {
        raw_line_end
    };
    let mut search_from = 0;
    let mut first_sep: Option<usize> = None;
    let mut skipped_malformed_sep = false;
    let mut candidate_end = rest.len();

    while let Some(rel_sep) = rest[search_from..].find("://") {
        let sep_pos = search_from + rel_sep;
        first_sep.get_or_insert(sep_pos);

        if sep_pos >= line_end {
            candidate_end = if skipped_malformed_sep {
                line_end
            } else {
                sep_pos
            };
            break;
        }

        let segment = &rest[search_from..sep_pos];
        let has_delim = segment
            .chars()
            .any(|c| matches!(c, '/' | '?' | '#') || c.is_whitespace() || c.is_control());
        if has_delim && ends_with_rfc3986_scheme(segment) {
            candidate_end = sep_pos;
            break;
        }

        if !rest[sep_pos + 3..line_end].contains('@') {
            candidate_end = sep_pos;
            break;
        }

        skipped_malformed_sep = true;
        search_from = sep_pos + 3;
        candidate_end = line_end;
    }

    if skipped_malformed_sep {
        if rest[..candidate_end].contains('@') {
            return (candidate_end, true);
        }
        return (first_sep.unwrap_or(rest.len()), false);
    }

    (candidate_end, false)
}

/// Removes any embedded `user:pass@` credentials from a URL before placing it in response metadata.
///
/// Falls back to scanning the full remainder after `://` with `rfind('@')` when `Url::parse` fails
/// or when `://` appears inside malformed userinfo (for example `https://alice:foo://bar@badhost/v1`,
/// `https://alice:pa ss@bad host/v1`, or `https://alice:p?secret@badhost/v1`), ensuring malformed
/// URLs with whitespace, control characters, `://`, `\`, `/`, `?`, or `#` in userinfo never leak secrets.
#[must_use]
pub(crate) fn redact_url_credentials(raw_url: &str) -> String {
    let has_malformed_sep = raw_url.find("://").is_some_and(|sep_idx| {
        let (_, malformed_sep) = malformed_authority_scan_end(&raw_url[sep_idx + 3..]);
        malformed_sep
    });
    // WHATWG `Url::parse` silently strips ASCII tabs/CR/LF before parsing and treats `\` as `/`,
    // which can turn malformed userinfo into a credential-free path. Bypass `Url::parse` whenever
    // control characters or `\`-before-`@` appear inside the first authority segment.
    let has_control_or_backslash = raw_url.find("://").is_some_and(|sep_idx| {
        let rest = &raw_url[sep_idx + 3..];
        let (scan_end, _) = malformed_authority_scan_end(rest);
        rest[..scan_end].bytes().any(|b| b.is_ascii_control())
            || has_backslash_before_at(&rest[..scan_end])
    });

    let outer = if !has_malformed_sep
        && !has_control_or_backslash
        && let Ok(mut parsed) = Url::parse(raw_url)
    {
        if parsed.username().is_empty() && parsed.password().is_none() {
            raw_url.to_owned()
        } else {
            let _ = parsed.set_username("");
            let _ = parsed.set_password(None);
            parsed.to_string()
        }
    } else if let Some(sep_idx) = raw_url.find("://") {
        // Fallback raw stripper for unparseable URLs, control-char URLs, or malformed `://`-in-userinfo.
        // Do NOT truncate at whitespace/control chars before `rfind('@')` so passwords containing
        // spaces, control characters, `\r`/`\n`, or `://` are always redacted.
        let auth_start = sep_idx + 3;
        let rest = &raw_url[auth_start..];
        let (scan_end, malformed_sep) = malformed_authority_scan_end(rest);
        let at_idx = if let Some(nl_pos) = rest[..scan_end].find(['\r', '\n']) {
            if let Some(cont_end) =
                crlf_authority_continuation_end_ex(&rest[..scan_end], nl_pos, true, None)
            {
                rest[..cont_end].rfind('@')
            } else {
                rest[..nl_pos].rfind('@')
            }
        } else if malformed_sep {
            let token_end = rest[..scan_end]
                .find(|c: char| c.is_whitespace() || c.is_control())
                .unwrap_or(scan_end);
            rest[..token_end]
                .rfind('@')
                .or_else(|| rest[..scan_end].rfind('@'))
        } else {
            rest[..scan_end].rfind('@')
        };
        if let Some(at_idx) = at_idx {
            let mut out = String::with_capacity(raw_url.len().saturating_sub(at_idx + 1));
            out.push_str(&raw_url[..auth_start]);
            out.push_str(&rest[at_idx + 1..]);
            out
        } else {
            raw_url.to_owned()
        }
    } else {
        return raw_url.to_owned();
    };

    if let Some(first_sep) = outer.find("://")
        && outer[first_sep + 3..].contains("://")
    {
        return scrub_error_credentials(&outer, "", "");
    }

    outer
}

/// Scrubs any embedded `scheme://user:pass@` credentials from client error messages.
///
/// First replaces exact occurrences of `raw_url` with `safe_url`, then inspects every `://` URL
/// authority (advancing `cursor` only past the current authority so embedded/chained URLs such as
/// `http://127.0.0.1:45503/proxy/https://alice:secret@internal.svc/v1` are still scanned): valid
/// URLs without credentials preserve their path/query verbatim (never corrupting `@` in query
/// parameters), while URLs with credentials or malformed URLs (including whitespace, control chars,
/// `\r`/`\n`, or `://` inside userinfo) strip up to `rfind('@')`.
#[must_use]
pub(crate) fn scrub_error_credentials(message: &str, raw_url: &str, safe_url: &str) -> String {
    let mut cleaned = if !raw_url.is_empty() && raw_url != safe_url {
        message.replace(raw_url, safe_url)
    } else {
        message.to_owned()
    };

    let mut out = String::with_capacity(cleaned.len());
    let mut cursor = 0;
    while let Some(rel_sep) = cleaned[cursor..].find("://") {
        let sep_idx = cursor + rel_sep;
        let auth_start = sep_idx + 3;
        out.push_str(&cleaned[cursor..auth_start]);

        // Recover scheme prefix immediately before `://` so Url::parse can classify valid vs malformed URLs.
        let scheme_start = cleaned[cursor..sep_idx]
            .rfind(|c: char| !(c.is_ascii_alphanumeric() || matches!(c, '+' | '-' | '.')))
            .map_or(cursor, |idx| cursor + idx + 1);

        let rest = &cleaned[auth_start..];
        let token_end_rel = rest
            .find(|c: char| c.is_whitespace() || c.is_control())
            .unwrap_or(rest.len());
        let token = &rest[..token_end_rel];
        let full_token = &cleaned[scheme_start..auth_start + token_end_rel];
        let (scan_end, has_malformed_sep) = malformed_authority_scan_end(rest);

        // Before accepting `Url::parse(full_token)` as credential-free, check whether
        // `rest[token_end_rel..scan_end]` contains an `@` in the continuation of this URL's
        // authority (same line up to the first `/`, `?`, `#` AFTER `@`, or embedded `\r`/`\n`
        // inside userinfo).
        let token_has_path_delim = token.contains(['/', '?', '#']);
        let allow_crlf_spaces = !has_malformed_sep
            && token.contains(':')
            && !token.contains("://")
            && Url::parse(full_token).is_err();
        let trailing_authority_end = if !token_has_path_delim && token_end_rel < scan_end {
            let trailing = &rest[token_end_rel..scan_end];
            let nl_rel = trailing.find(['\n', '\r']).unwrap_or(trailing.len());
            let same_line = &trailing[..nl_rel];
            let mut first_at: Option<usize> = None;
            let mut same_line_end = same_line.len();
            for (idx, &b) in same_line.as_bytes().iter().enumerate() {
                if b == b'@' {
                    first_at.get_or_insert(idx);
                } else if matches!(b, b'/' | b'?' | b'#') && first_at.is_some() {
                    same_line_end = idx;
                    break;
                }
            }
            if let Some(first_at_idx) = first_at {
                looks_like_trailing_userinfo(token, &same_line[..first_at_idx])
                    .then_some(token_end_rel + same_line_end)
            } else if nl_rel < trailing.len() {
                crlf_authority_continuation_end_ex(
                    &rest[..scan_end],
                    token_end_rel + nl_rel,
                    allow_crlf_spaces,
                    allow_crlf_spaces.then_some(token),
                )
            } else {
                None
            }
        } else {
            None
        };

        if !has_malformed_sep
            && trailing_authority_end.is_none()
            && !has_backslash_before_at(token)
            && let Ok(parsed) = Url::parse(full_token)
        {
            let auth_end_rel = token.find(['/', '?', '#']).unwrap_or(token.len());
            let authority = &token[..auth_end_rel];
            if parsed.username().is_empty() && parsed.password().is_none() {
                out.push_str(authority);
            } else if let Some(at_idx) = authority.rfind('@') {
                out.push_str(&authority[at_idx + 1..]);
            } else {
                out.push_str(authority);
            }
            // Advance only past this URL's authority so nested/chained `://` URLs inside the same
            // non-whitespace token are still scanned and redacted on subsequent iterations.
            cursor = auth_start + auth_end_rel;
        } else {
            let token_until_scan_end = &token[..token.len().min(scan_end)];
            if let Some(auth_tail_end) = trailing_authority_end
                && let Some(at_idx) = rest[..auth_tail_end].rfind('@')
            {
                // Whitespace/control-char/CRLF-split userinfo (e.g. `https://secret_tok en@example.com/v1`,
                // `https://alice:8080 pw@example.com/v1`, `https://alice:8080 /secret@example.com/v1`,
                // `https://alice:pa\r\nss@example.com/v1`): strip up to the last `@` in the authority tail.
                cursor = auth_start + at_idx + 1;
            } else if token_end_rel < scan_end
                && matches!(rest.as_bytes()[token_end_rel], b'\r' | b'\n')
                && let Some(cont_end) = crlf_authority_continuation_end_ex(
                    &rest[..scan_end],
                    token_end_rel,
                    allow_crlf_spaces,
                    allow_crlf_spaces.then_some(token),
                )
                && let Some(at_idx) = rest[..cont_end].rfind('@')
            {
                // Malformed userinfo containing `/` or `@` followed by `\r`/`\n` continuation.
                cursor = auth_start + at_idx + 1;
            } else if let Some(at_idx) = token_until_scan_end.rfind('@') {
                // Malformed URL: fail closed and strip everything up to the last `@` before whitespace/next URL.
                out.push_str(&token_until_scan_end[at_idx + 1..]);
                cursor = auth_start + token_until_scan_end.len();
            } else if let Some(at_idx) = rest[..scan_end].rfind('@')
                && !rest[..at_idx].contains(['\n', '\r'])
            {
                // Malformed userinfo containing spaces/tabs (e.g. `https://alice:pa ss@badhost/v1`
                // or `https://alice:foo://b ar@badhost/v1`): strip up to `@` and resume right after `@`
                // so any later `://` URL is still scanned.
                cursor = auth_start + at_idx + 1;
            } else if let Some(nl_pos) = rest[..scan_end].find(['\n', '\r'])
                && let Some(cont_end) = crlf_authority_continuation_end_ex(
                    &rest[..scan_end],
                    nl_pos,
                    allow_crlf_spaces,
                    allow_crlf_spaces.then_some(token),
                )
                && let Some(at_idx) = rest[..cont_end].rfind('@')
            {
                // Malformed userinfo split by `\r`/`\n` after a malformed `://` or unparseable prefix.
                cursor = auth_start + at_idx + 1;
            } else {
                out.push_str(token_until_scan_end);
                cursor = auth_start + token_until_scan_end.len();
            }
        }
    }

    if cursor == 0 {
        return cleaned;
    }

    out.push_str(&cleaned[cursor..]);
    cleaned = out;
    cleaned
}

/// Returns `true` when `pattern` is a non-degenerate host allowlist entry (`example.com` or `*.example.com`).
#[must_use]
pub fn is_valid_host_pattern(pattern: &str) -> bool {
    let trimmed = pattern.trim();
    // Strip at most ONE trailing FQDN root dot so double-dot suffixes like `example.com..` are rejected.
    let p = trimmed
        .strip_suffix('.')
        .unwrap_or(trimmed)
        .to_ascii_lowercase();
    if p.is_empty() || p.contains("..") {
        return false;
    }
    let host_part = p.strip_prefix("*.").unwrap_or(&p);
    if host_part.is_empty()
        || host_part.contains('*')
        || host_part.starts_with('.')
        || host_part.ends_with('.')
        || host_part.split('.').any(str::is_empty)
    {
        return false;
    }
    !host_part.bytes().any(|b| {
        b.is_ascii_whitespace()
            || b.is_ascii_control()
            || matches!(b, b'/' | b'?' | b'#' | b'@' | b':')
    })
}

fn host_matches_allowlist(host: &str, patterns: &[String]) -> bool {
    // Strip at most ONE trailing FQDN root dot so `api.example.com.` normalizes cleanly while
    // malformed double-dot hostnames (`a..example.com`, `api.example.com..`, `.example.com`) are rejected.
    let lower_host = host.strip_suffix('.').unwrap_or(host).to_ascii_lowercase();
    if lower_host.is_empty()
        || lower_host.starts_with('.')
        || lower_host.ends_with('.')
        || lower_host.contains("..")
    {
        return false;
    }
    patterns.iter().any(|pattern| {
        let trimmed = pattern.trim();
        let p = trimmed
            .strip_suffix('.')
            .unwrap_or(trimmed)
            .to_ascii_lowercase();
        if p.is_empty() || p.starts_with('.') || p.ends_with('.') || p.contains("..") {
            return false;
        }
        if let Some(suffix) = p.strip_prefix("*.") {
            !suffix.is_empty()
                && !suffix.contains('*')
                && !suffix.starts_with('.')
                && lower_host.strip_suffix(suffix).is_some_and(|prefix| {
                    prefix.len() >= 2
                        && prefix.ends_with('.')
                        && !prefix.starts_with('.')
                        && !prefix.contains("..")
                })
        } else {
            lower_host == p
        }
    })
}

/// Returns `true` for loopback, private, link-local (AWS/GCP/Azure metadata), CGNAT, multicast,
/// unspecified, special-purpose RFC ranges, deprecated IPv4-compatible IPv6 (`::/96`),
/// non-Global-Unicast IPv6 addresses, or IPv4-mapped/embedded private IPv6 addresses.
#[must_use]
pub fn is_blocked_ip(ip: IpAddr) -> bool {
    match ip {
        IpAddr::V4(v4) => is_blocked_v4(v4),
        IpAddr::V6(v6) => is_blocked_v6(v6),
    }
}

fn is_blocked_v4(ip: Ipv4Addr) -> bool {
    let [a, b, c, _] = ip.octets();
    ip.is_private()
        || ip.is_loopback()
        || ip.is_link_local()
        || ip.is_broadcast()
        || ip.is_unspecified()
        || ip.is_multicast()
        || ip.is_documentation()
        || a == 0
        // Shared Address Space / CGNAT (100.64.0.0/10)
        || (a == 100 && (64..=127).contains(&b))
        // IETF Protocol Assignments (192.0.0.0/24)
        || (a == 192 && b == 0 && c == 0)
        // Deprecated 6to4 Relay Anycast (192.88.99.0/24, RFC 7526)
        || (a == 192 && b == 88 && c == 99)
        // Benchmarking (198.18.0.0/15)
        || (a == 198 && (b == 18 || b == 19))
        // Reserved for future use / Class E (240.0.0.0/4)
        || a >= 240
}

fn is_blocked_v6(ip: Ipv6Addr) -> bool {
    let segments = ip.segments();

    // Unconditionally block deprecated IPv4-compatible IPv6 (`::/96`, RFC 4291 §2.5.5.1),
    // including `::`, `::1`, `::127.0.0.1`, `::169.254.169.254`, and `::8.8.8.8`.
    if segments[0..6] == [0, 0, 0, 0, 0, 0] {
        return true;
    }

    if let Some(v4) = ip.to_ipv4_mapped() {
        return is_blocked_v4(v4);
    }

    if let Some(v4) = embedded_ipv4(ip) {
        return is_blocked_v4(v4);
    }

    // RFC 5214 ISATAP is only a lower-64-bit interface identifier, not an IPv6 prefix:
    // block private embedded IPv4 tails, then ALWAYS fall through to the `2000::/3` Global
    // Unicast and special-purpose IPv6 checks so `fe80::5efe:8.8.8.8`, `fd00::5efe:8.8.8.8`,
    // `ff02::5efe:8.8.8.8`, `2001:db8::5efe:8.8.8.8`, etc. are never allowed.
    if let Some(v4) = isatap_embedded_ipv4(ip)
        && is_blocked_v4(v4)
    {
        return true;
    }

    // Fail-closed IANA Global Unicast (`2000::/3`) allowlist: rejects loopback (`::1`), unspecified
    // (`::`), multicast (`ff00::/8`), ULA (`fc00::/7`), link-local (`fe80::/10`), site-local
    // (`fec0::/10`), reserved IETF (`fe00::/9`), Discard-Only (`100::/64`), Dummy Translator
    // (`100:0:0:1::/64`), SRv6 (`5f00::/16`), local-use NAT64 (`64:ff9b:1::/48`), and all other
    // unassigned/reserved IPv6 prefixes outside `2000::/3`.
    if (segments[0] & 0xe000) != 0x2000 {
        return true;
    }

    // Special-purpose non-global blocks carved out inside `2000::/3`:
    // IETF Protocol Assignments (2001::/23, RFC 2928), which encompasses:
    //   - Teredo (2001::/32, RFC 4380)
    //   - Benchmarking (2001:2::/48, RFC 5180)
    //   - Deprecated ORCHID (2001:10::/28, RFC 4843)
    //   - ORCHIDv2 (2001:20::/28, RFC 7343)
    (segments[0] == 0x2001 && (segments[1] & 0xfe00) == 0x0000)
        // Documentation (2001:db8::/32, RFC 3849)
        || (segments[0] == 0x2001 && segments[1] == 0x0db8)
        // Documentation (3fff::/20, RFC 9637)
        || (segments[0] == 0x3fff && (segments[1] & 0xf000) == 0x0000)
}

/// Returns the IPv4 address carried by an RFC 5214 ISATAP interface identifier
/// (`::[0|200]:5efe:a.b.c.d`), regardless of the upper 64-bit IPv6 prefix.
fn isatap_embedded_ipv4(ip: Ipv6Addr) -> Option<Ipv4Addr> {
    let s = ip.segments();
    if (s[4] == 0x0000 || s[4] == 0x0200) && s[5] == 0x5efe {
        return Some(Ipv4Addr::new(
            (s[6] >> 8) as u8,
            s[6] as u8,
            (s[7] >> 8) as u8,
            s[7] as u8,
        ));
    }
    None
}

/// Returns the IPv4 address that an active IPv6 translation or tunnel prefix carries, so that the IPv4 rules also
/// apply to it: NAT64 `64:ff9b::/96` (RFC 6052), SIIT IPv4-translated `::ffff:0:0:0/96` (RFC 2765), and 6to4
/// `2002::/16`. Deprecated IPv4-compatible `::/96` addresses are blocked unconditionally in [`is_blocked_v6`].
fn embedded_ipv4(ip: Ipv6Addr) -> Option<Ipv4Addr> {
    let s = ip.segments();
    let low =
        |hi: u16, lo: u16| Ipv4Addr::new((hi >> 8) as u8, hi as u8, (lo >> 8) as u8, lo as u8);
    if s[0] == 0x0064 && s[1] == 0xff9b && s[2..6] == [0, 0, 0, 0] {
        return Some(low(s[6], s[7]));
    }
    if s[0..4] == [0, 0, 0, 0] && s[4] == 0xffff && s[5] == 0 {
        // RFC 2765 SIIT IPv4-translated (::ffff:0:a.b.c.d)
        return Some(low(s[6], s[7]));
    }
    if s[0] == 0x2002 {
        return Some(low(s[1], s[2]));
    }
    None
}

#[cfg(test)]
mod edge_tests;

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn hardening_blocks_ipv6_prefixes_that_carry_or_hide_a_private_ipv4() {
        let blocked = [
            "64:ff9b::a00:1",           // NAT64 of 10.0.0.1
            "64:ff9b::a9fe:a9fe",       // NAT64 of 169.254.169.254 (metadata)
            "64:ff9b:1::a00:1",         // local-use NAT64 (RFC 8215)
            "64:ff9b:1::808:808",       // local-use NAT64 (RFC 8215) blocked unconditionally
            "64:ff9b:1:a9fe:a9fe::1",   // local-use NAT64 with non-/96 embedding
            "::ffff:0:127.0.0.1",       // RFC 2765 SIIT of 127.0.0.1
            "::ffff:0:169.254.169.254", // RFC 2765 SIIT of metadata IP
            "::7f00:1",                 // IPv4-compatible 127.0.0.1
            "2002:a00:1::",             // 6to4 of 10.0.0.1
            "2002:a9fe:a9fe::1",        // 6to4 of 169.254.169.254
            "fec0::1",                  // site-local
            "2001::1",                  // Teredo
            "2001:db8::1",              // documentation
            "192.0.0.1",                // IETF Protocol Assignments (192.0.0.0/24)
            "240.0.0.1",                // Class E reserved (240.0.0.0/4)
            "254.255.255.254",          // Class E reserved upper bound
        ];
        for raw in blocked {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }

        let allowed = [
            "64:ff9b::808:808",     // NAT64 of public 8.8.8.8
            "::ffff:0:8.8.8.8",     // RFC 2765 SIIT of public 8.8.8.8
            "2002:808:808::1",      // 6to4 of public 8.8.8.8
            "2001:4860:4860::8888", // public, inside 2001::/16 but outside Teredo
            "2606:4700:4700::1111",
        ];
        for raw in allowed {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(!is_blocked_ip(ip), "expected {raw} to be allowed");
        }
    }

    #[test]
    fn blocks_private_loopback_metadata_and_mapped_ipv6_addresses() {
        let blocked = [
            "127.0.0.1",
            "10.0.0.5",
            "172.16.10.1",
            "192.168.1.1",
            "169.254.169.254",
            "100.64.0.1",
            "0.0.0.0",
            "::1",
            "fc00::1",
            "fd12:3456::1",
            "fe80::1",
            "::ffff:127.0.0.1",
            "::ffff:169.254.169.254",
        ];

        for raw in blocked {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }

        let allowed = ["93.184.216.34", "1.1.1.1", "2606:4700:4700::1111"];
        for raw in allowed {
            let ip: IpAddr = raw.parse().expect("valid IP literal");
            assert!(!is_blocked_ip(ip), "expected {raw} to be allowed");
        }
    }

    #[test]
    fn enforces_schemes_allowlist_ssrf_and_redacts_url_credentials() {
        let policy = OutboundHttpPolicy {
            block_private_networks: true,
            allowed_hosts: vec!["api.example.com".to_owned(), "*.trusted.test".to_owned()],
            ..OutboundHttpPolicy::default()
        };

        assert!(policy.validate_url_preflight("file:///etc/passwd").is_err());
        assert!(
            policy
                .validate_url_preflight("https://evil.example.org/x")
                .is_err()
        );
        assert!(
            policy
                .validate_url_preflight("https://sub.trusted.test/ok")
                .is_ok()
        );

        let ssrf_only = OutboundHttpPolicy::strict_production();
        assert!(
            ssrf_only
                .validate_url_preflight("http://127.0.0.1:8080/a")
                .is_err()
        );
        assert!(
            ssrf_only
                .validate_url_preflight("http://169.254.169.254/latest/meta-data/")
                .is_err()
        );
        assert!(
            ssrf_only
                .validate_url_preflight("http://[::1]:8080/a")
                .is_err()
        );

        assert_eq!(
            redact_url_credentials("https://alice:supersecret@api.example.com/v1?ok=1"),
            "https://api.example.com/v1?ok=1"
        );
    }

    #[test]
    fn rejects_header_crlf_and_nul_injection() {
        let bad = BTreeMap::from([("x-test".to_owned(), "ok\r\nX-Injected: yes".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&bad).is_err());

        let bad_nul = BTreeMap::from([("x-test".to_owned(), "ok\0value".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&bad_nul).is_err());

        let good = BTreeMap::from([("x-test".to_owned(), "clean-value".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&good).is_ok());
    }

    #[test]
    fn wave35_hardens_allowlist_content_type_and_timeout_cap() {
        let policy = OutboundHttpPolicy {
            block_private_networks: false,
            allowed_hosts: vec![
                "api.example.com".to_owned(),
                "*.trusted.test".to_owned(),
                "*.".to_owned(),
                ".".to_owned(),
            ],
            ..OutboundHttpPolicy::default()
        };

        assert!(
            policy
                .validate_url_preflight("https://api.example.com./v1")
                .is_ok()
        );
        assert!(
            policy
                .validate_url_preflight("https://sub.trusted.test./v1")
                .is_ok()
        );
        assert!(
            policy
                .validate_url_preflight("https://evil.org/v1")
                .is_err()
        );
        assert!(
            policy
                .validate_url_preflight("https://evil.org./v1")
                .is_err()
        );

        assert!(
            OutboundHttpPolicy::validate_header_value("content-type", "application/json\r\nX: 1")
                .is_err()
        );
        assert!(
            OutboundHttpPolicy::validate_header_value("content-type", "application/json\0")
                .is_err()
        );
        assert!(
            OutboundHttpPolicy::validate_header_value(
                "content-type",
                "application/json; charset=utf-8"
            )
            .is_ok()
        );

        assert_eq!(clamp_timeout_ms(500, MAX_ITEM_TIMEOUT_MS), 500);
        assert_eq!(
            clamp_timeout_ms(u64::MAX, MAX_ITEM_TIMEOUT_MS),
            MAX_ITEM_TIMEOUT_MS
        );
    }

    #[test]
    fn v050_scrubs_url_credentials_from_error_messages_and_validates_host_patterns() {
        let raw = "https://alice:top-secret-pw@api.example.com/v1?x=1";
        let safe = redact_url_credentials(raw);
        let err = format!("error sending request for url ({raw}): connection refused");
        let scrubbed = scrub_error_credentials(&err, raw, &safe);
        assert!(!scrubbed.contains("top-secret-pw"), "{scrubbed}");
        assert!(!scrubbed.contains("alice:"), "{scrubbed}");
        assert!(
            scrubbed.contains("https://api.example.com/v1?x=1"),
            "{scrubbed}"
        );

        let indirect = "failed connecting to http://bob:pw123@other.host:8080/path (timeout)";
        let scrubbed2 = scrub_error_credentials(indirect, "", "");
        assert!(!scrubbed2.contains("pw123"), "{scrubbed2}");
        assert!(
            scrubbed2.contains("http://other.host:8080/path"),
            "{scrubbed2}"
        );

        assert!(is_valid_host_pattern("api.example.com"));
        assert!(is_valid_host_pattern("*.trusted.test"));
        assert!(!is_valid_host_pattern(""));
        assert!(!is_valid_host_pattern("   "));
        assert!(!is_valid_host_pattern("."));
        assert!(!is_valid_host_pattern("*."));
        assert!(!is_valid_host_pattern("*"));
    }

    #[test]
    fn v060_redacts_unparseable_url_credentials_and_subdelim_error_urls() {
        // Unparseable URL containing a space in the host must still have credentials stripped.
        let unparseable = "https://alice:topsecret@bad host/v1?ok=1";
        let redacted = redact_url_credentials(unparseable);
        assert!(!redacted.contains("topsecret"), "{redacted}");
        assert!(!redacted.contains("alice:"), "{redacted}");
        assert_eq!(redacted, "https://bad host/v1?ok=1");

        // Password containing `@` and `)` in an unparseable URL must also be stripped completely.
        let nested_at = "https://alice:p@ss)word@bad host/v2#frag";
        let redacted2 = redact_url_credentials(nested_at);
        assert!(!redacted2.contains("alice"), "{redacted2}");
        assert!(!redacted2.contains("word"), "{redacted2}");
        assert_eq!(redacted2, "https://bad host/v2#frag");

        // RFC 3986 sub-delims like `)` and `'` inside userinfo must not abort authority scanning before `@`.
        let err_paren = "error sending request for url (https://alice:my)pw@api.example.com/v1): connection refused";
        let scrubbed_paren = scrub_error_credentials(err_paren, "", "");
        assert!(!scrubbed_paren.contains("my)pw"), "{scrubbed_paren}");
        assert!(!scrubbed_paren.contains("alice:"), "{scrubbed_paren}");
        assert!(
            scrubbed_paren.contains("https://api.example.com/v1"),
            "{scrubbed_paren}"
        );

        let err_quote = "failed requesting 'https://bob:sec'ret@api.example.com/v2'";
        let scrubbed_quote = scrub_error_credentials(err_quote, "", "");
        assert!(!scrubbed_quote.contains("sec'ret"), "{scrubbed_quote}");
        assert!(
            scrubbed_quote.contains("https://api.example.com/v2"),
            "{scrubbed_quote}"
        );
    }

    #[test]
    fn v060_blocks_rfc_special_ips_and_host_override_with_allowlist() {
        for raw in [
            "192.88.99.1", // RFC 7526 Deprecated 6to4 Relay Anycast
            "100::1",      // RFC 6666 Discard-Only
            "2001:1::1",   // RFC 2928 IETF Protocol Assignments
            "2001:2::1",   // RFC 5180 Benchmarking
            "2001:10::1",  // RFC 4843 Deprecated ORCHID
            "2001:20::1",  // RFC 7343 ORCHIDv2
            "3fff::1",     // RFC 9637 Documentation
            "3fff:fff::1", // RFC 9637 upper bound
        ] {
            let ip: IpAddr = raw.parse().expect("valid IP");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }

        // Strict HeaderName / HeaderValue validation
        let bad_name = BTreeMap::from([("bad header name".to_owned(), "ok".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&bad_name).is_err());

        let bad_val = BTreeMap::from([("x-test".to_owned(), "bad\x7fvalue".to_owned())]);
        assert!(OutboundHttpPolicy::validate_headers(&bad_val).is_err());

        // Host override blocked when allowed_hosts is configured, allowed when empty
        let host_hdr = BTreeMap::from([("Host".to_owned(), "evil.internal".to_owned())]);
        let open_policy = OutboundHttpPolicy::default();
        assert!(open_policy.validate_headers_for_policy(&host_hdr).is_ok());

        let allowlisted = OutboundHttpPolicy {
            allowed_hosts: vec!["api.example.com".to_owned()],
            ..OutboundHttpPolicy::default()
        };
        assert!(allowlisted.validate_headers_for_policy(&host_hdr).is_err());

        assert_eq!(clamp_batch_deadline_ms(5_000, 1_200), 1_200);
        assert_eq!(clamp_batch_deadline_ms(500, 1_200), 500);
    }

    #[test]
    fn v070_redacts_malformed_userinfo_with_slash_question_hash_and_blocks_new_ipv6_ranges() {
        // P0-3: Malformed URLs with `/`, `?`, or `#` inside userinfo before `@` must NEVER leak credentials.
        for (raw, leaked, expected) in [
            (
                "https://alice:p?secret@badhost/v1",
                "p?secret",
                "https://badhost/v1",
            ),
            (
                "https://alice:p/secret@badhost/v1",
                "p/secret",
                "https://badhost/v1",
            ),
            (
                "https://alice:p#secret@badhost/v1",
                "p#secret",
                "https://badhost/v1",
            ),
            (
                "https://alice:p?sec/ret#1@bad host/v2",
                "sec/ret",
                "https://bad host/v2",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert!(!redacted.contains(leaked), "leaked in redact: {redacted}");
            assert!(!redacted.contains("alice:"), "leaked user: {redacted}");
            assert_eq!(redacted, expected);

            let err_msg = format!("invalid URL ({raw}): invalid port");
            let scrubbed = scrub_error_credentials(&err_msg, "", "");
            assert!(!scrubbed.contains(leaked), "leaked in scrub: {scrubbed}");
            assert!(!scrubbed.contains("alice:"), "leaked user: {scrubbed}");
        }

        // Valid URL with `@` in query string and NO credentials must NOT be corrupted.
        let clean_query =
            "failed requesting https://api.example.com/users?email=bob@example.com timeout";
        assert_eq!(scrub_error_credentials(clean_query, "", ""), clean_query);

        // P0-6: clamp_max_batch_timeout_ms bounds
        assert_eq!(clamp_max_batch_timeout_ms(0), 1);
        assert_eq!(clamp_max_batch_timeout_ms(5_000), 5_000);
        assert_eq!(clamp_max_batch_timeout_ms(u64::MAX), MAX_BATCH_TIMEOUT_MS);

        // P1-15: RFC 9602 (5f00::/16), RFC 9780 (100:0:0:1::/64), and reserved fe00::/9
        for raw in [
            "5f00::1",
            "5f00:abcd::1",
            "100:0:0:1::1",
            "100:0:0:1:ffff::1",
            "fe00::1",
            "fe7f:ffff::1",
        ] {
            let ip: IpAddr = raw.parse().expect("valid IPv6");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }
        // Non-Global-Unicast prefixes outside 2000::/3 are blocked; Global Unicast remains allowed.
        for raw in ["5f01::1", "100:0:0:2::1", "4000::1", "1fff::1"] {
            let ip: IpAddr = raw.parse().expect("valid IPv6");
            assert!(
                is_blocked_ip(ip),
                "expected {raw} outside 2000::/3 to be blocked"
            );
        }
        for raw in ["2001:200::1", "2606:4700:4700::1111", "3fff:1000::1"] {
            let ip: IpAddr = raw.parse().expect("valid IPv6");
            assert!(
                !is_blocked_ip(ip),
                "expected Global Unicast {raw} to remain allowed"
            );
        }
    }

    #[test]
    fn v080_redacts_whitespace_and_quote_angle_userinfo_credentials() {
        // P0-2: Whitespace/control chars inside malformed userinfo must NOT stop scanning before `@`.
        for (raw, expected) in [
            ("https://alice:pa ss@bad host/v1", "https://bad host/v1"),
            ("https://alice:p\tss@bad host/v2", "https://bad host/v2"),
        ] {
            let redacted = redact_url_credentials(raw);
            assert!(!redacted.contains("alice"), "{redacted}");
            assert!(!redacted.contains("ss@"), "{redacted}");
            assert_eq!(redacted, expected);

            let err = format!("invalid URL ({raw}): invalid host");
            let scrubbed = scrub_error_credentials(&err, raw, &redacted);
            assert!(!scrubbed.contains("alice"), "{scrubbed}");
            assert!(!scrubbed.contains("ss@"), "{scrubbed}");
            assert!(scrubbed.contains(expected), "{scrubbed}");
        }

        // P0-2: `"` and `>` inside userinfo must NOT break redaction before `@` even without raw_url.
        for (raw, leaked, expected_host_path) in [
            (
                "https://alice:pa\"ss@badhost/v1",
                "pa\"ss",
                "https://badhost/v1",
            ),
            (
                "https://alice:pa>ss@badhost/v1",
                "pa>ss",
                "https://badhost/v1",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert!(!redacted.contains(leaked), "leaked in redact: {redacted}");
            assert!(!redacted.contains("alice:"), "leaked user: {redacted}");
            assert_eq!(redacted, expected_host_path);

            let err_msg = format!("failed requesting \"{raw}\" (timeout)");
            let scrubbed = scrub_error_credentials(&err_msg, "", "");
            assert!(!scrubbed.contains(leaked), "leaked in scrub: {scrubbed}");
            assert!(!scrubbed.contains("alice:"), "leaked user: {scrubbed}");
        }

        // Clean quoted/bracketed URL with `@` in query string and NO credentials stays intact.
        let clean_quoted =
            "failed requesting \"https://api.example.com/users?email=bob@example.com\" timeout";
        assert_eq!(scrub_error_credentials(clean_quoted, "", ""), clean_quoted);
    }

    #[test]
    fn v090_redacts_embedded_chained_urls_and_whitespace_userinfo() {
        // Embedded/chained URL inside a single non-whitespace token (outer URL has no userinfo).
        let chained = "http://127.0.0.1:45503/proxy/https://alice:TOP_SECRET_PW@internal.svc/v1";
        let redacted = redact_url_credentials(chained);
        assert!(!redacted.contains("TOP_SECRET_PW"), "{redacted}");
        assert!(!redacted.contains("alice:"), "{redacted}");
        assert_eq!(
            redacted,
            "http://127.0.0.1:45503/proxy/https://internal.svc/v1"
        );

        let err = format!("connection refused for {chained} during redirect");
        let scrubbed = scrub_error_credentials(&err, "", "");
        assert!(!scrubbed.contains("TOP_SECRET_PW"), "{scrubbed}");
        assert!(!scrubbed.contains("alice:"), "{scrubbed}");
        assert!(
            scrubbed.contains("http://127.0.0.1:45503/proxy/https://internal.svc/v1"),
            "{scrubbed}"
        );

        // Both outer and inner URLs carrying credentials, plus `@` in query string preserved.
        let double_chained = "failed requesting https://outer:PW_ONE@proxy.example.com/fetch?target=https://inner:PW_TWO@internal.svc/v2&email=bob@example.com";
        let scrubbed_double = scrub_error_credentials(double_chained, "", "");
        assert!(!scrubbed_double.contains("PW_ONE"), "{scrubbed_double}");
        assert!(!scrubbed_double.contains("PW_TWO"), "{scrubbed_double}");
        assert!(
            scrubbed_double.contains("email=bob@example.com"),
            "{scrubbed_double}"
        );
        assert!(
            scrubbed_double
                .contains("https://proxy.example.com/fetch?target=https://internal.svc/v2"),
            "{scrubbed_double}"
        );

        // Malformed whitespace userinfo even when raw_url is empty (e.g. indirect upstream error string).
        let ws_err = "upstream failed on https://alice:pa ss@badhost/v1 (invalid host)";
        let scrubbed_ws = scrub_error_credentials(ws_err, "", "");
        assert!(!scrubbed_ws.contains("alice"), "{scrubbed_ws}");
        assert!(!scrubbed_ws.contains("pa ss"), "{scrubbed_ws}");
        assert!(scrubbed_ws.contains("https://badhost/v1"), "{scrubbed_ws}");
    }

    #[test]
    fn v0110_wildcard_host_allowlist_edge_cases() {
        let patterns = vec!["*.example.com".to_owned(), "exact.org.".to_owned()];

        assert!(host_matches_allowlist("api.example.com", &patterns));
        assert!(host_matches_allowlist("a.example.com", &patterns));
        assert!(host_matches_allowlist("deep.sub.example.com.", &patterns));
        assert!(host_matches_allowlist("API.EXAMPLE.COM", &patterns));
        assert!(host_matches_allowlist("exact.org", &patterns));
        assert!(host_matches_allowlist("exact.org.", &patterns));

        // Reject apex, suffix-confusion, and degenerate leading-dot hosts.
        assert!(!host_matches_allowlist("example.com", &patterns));
        assert!(!host_matches_allowlist("badexample.com", &patterns));
        assert!(!host_matches_allowlist(".example.com", &patterns));
        assert!(!host_matches_allowlist("..example.com", &patterns));
        assert!(!host_matches_allowlist("", &patterns));
        assert!(!host_matches_allowlist(".", &patterns));
    }

    #[test]
    fn v0120_redacts_malformed_scheme_separator_inside_password_without_breaking_chained_urls() {
        for (raw, expected) in [
            ("https://alice:foo://bar@badhost/v1", "https://badhost/v1"),
            ("https://alice://bar@badhost/v1", "https://badhost/v1"),
            ("https://alice:a://b://c@badhost/v1", "https://badhost/v1"),
            ("https://alice:p@ss://word@badhost/v1", "https://badhost/v1"),
            (
                "https://alice:foo://b ar@bad host/v1",
                "https://bad host/v1",
            ),
            (
                "https://alice:foo://bar@badhost/proxy/https://bob:pw2@internal.svc/v1",
                "https://badhost/proxy/https://internal.svc/v1",
            ),
            (
                "http://127.0.0.1:45503/proxy/https://alice:foo://bar@internal.svc/v1",
                "http://127.0.0.1:45503/proxy/https://internal.svc/v1",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert_eq!(redacted, expected, "redact_url_credentials({raw})");
            assert!(!redacted.contains("alice"), "leaked user in {redacted}");
            assert!(!redacted.contains("foo"), "leaked secret in {redacted}");
            assert!(
                !redacted.contains("pw2"),
                "leaked inner secret in {redacted}"
            );

            let err = format!("request failed for {raw} (invalid host)");
            let scrubbed = scrub_error_credentials(&err, "", "");
            assert!(
                scrubbed.contains(expected),
                "scrub_error_credentials({err}) => {scrubbed}"
            );
            assert!(!scrubbed.contains("alice"), "leaked user in {scrubbed}");
            assert!(!scrubbed.contains("foo"), "leaked secret in {scrubbed}");
            assert!(
                !scrubbed.contains("pw2"),
                "leaked inner secret in {scrubbed}"
            );
        }

        // Trailing email in the same error line stays intact when malformed URL token has `@`.
        let err_with_email =
            "failed on https://alice:foo://bar@badhost/v1 (contact ops@example.com)";
        let scrubbed_email = scrub_error_credentials(err_with_email, "", "");
        assert_eq!(
            scrubbed_email,
            "failed on https://badhost/v1 (contact ops@example.com)"
        );

        // Must never cross a newline to match an `@` on a subsequent line.
        let multiline = "https://alice:foo://bar\ncontact ops@example.com";
        let scrubbed_multiline = scrub_error_credentials(multiline, "", "");
        assert!(
            scrubbed_multiline.contains("contact ops@example.com"),
            "newline boundary crossed: {scrubbed_multiline}"
        );

        // Legitimate chained URLs with `/` or `?` before inner `://` remain intact while scrubbing inner credentials.
        let valid_chained = "https://proxy.example.com/fetch?next=https://alice:secret@internal.svc/v1&email=bob@example.com";
        assert_eq!(
            redact_url_credentials(valid_chained),
            "https://proxy.example.com/fetch?next=https://internal.svc/v1&email=bob@example.com"
        );
    }

    #[test]
    fn v0130_rejects_url_control_characters_and_redacts_whitespace_and_crlf_userinfo() {
        let policy = OutboundHttpPolicy::default();

        // P1-5: Reject ASCII control characters (\r, \n, \0, \t, 0x1F, 0x7F) BEFORE Url::parse().
        for bad_url in [
            "https://api.example.com/v1\r\nX-Injected: 1",
            "https://api.example.com/v1\nfoo",
            "https://api.example.com/v1\rbar",
            "https://api.example.com/v1\0baz",
            "https://api.example.com/\tv1",
            "https://api.example.com/\x1fv1",
            "https://api.example.com/\x7fv1",
            "https://alice:pa\r\nss@example.com/v1",
        ] {
            let err = policy
                .validate_url_preflight(bad_url)
                .expect_err("control characters in URL must be rejected");
            assert!(
                err.contains("invalid control characters"),
                "expected control character rejection for {bad_url:?}, got {err}"
            );
        }

        // P1-4 & P1-5: Whitespace, numeric-port-like prefix, NUL/tab, and embedded CR/LF inside
        // userinfo must NEVER bypass credential stripping in scrub_error_credentials or redact_url_credentials.
        for (raw, expected) in [
            (
                "https://secret_tok en@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080 pw@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\0ss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\tss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\r\nss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080\r\npw@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice\n:secret@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://secret_tok\r\nen@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:p@ss\r\nword@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:foo://b\r\nar@badhost/v1",
                "https://badhost/v1",
            ),
            ("https://alice:pa\r\nss@bad host/v1", "https://bad host/v1"),
            (
                "http://proxy.test/go/https://secret_tok en@internal.svc/v1",
                "http://proxy.test/go/https://internal.svc/v1",
            ),
            (
                "http://proxy.test/go/https://alice:pa\r\nss@internal.svc/v1",
                "http://proxy.test/go/https://internal.svc/v1",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert_eq!(redacted, expected, "redact_url_credentials({raw:?})");
            assert!(!redacted.contains("secret_tok"), "leaked in {redacted}");
            assert!(!redacted.contains("alice"), "leaked in {redacted}");

            let err = format!("request failed for {raw} (timeout)");
            let scrubbed = scrub_error_credentials(&err, "", "");
            assert!(
                scrubbed.contains(expected),
                "scrub_error_credentials({err:?}) => {scrubbed:?}"
            );
            assert!(!scrubbed.contains("secret_tok"), "leaked in {scrubbed}");
            assert!(!scrubbed.contains("alice"), "leaked in {scrubbed}");
        }

        // Trailing unrelated email on the same line after path or on a separate prose line stays intact.
        let with_email = "failed on https://alice:8080 pw@example.com/v1 (contact ops@example.com)";
        assert_eq!(
            scrub_error_credentials(with_email, "", ""),
            "failed on https://example.com/v1 (contact ops@example.com)"
        );

        let clean_with_email = "failed on https://api.example.com/v1 (contact ops@example.com)";
        assert_eq!(
            scrub_error_credentials(clean_with_email, "", ""),
            clean_with_email
        );

        let multiline = "https://alice:foo://bar\ncontact ops@example.com";
        assert!(scrub_error_credentials(multiline, "", "").contains("contact ops@example.com"));
    }

    #[test]
    fn v0140_ipv6_global_unicast_allowlist_redaction_and_host_patterns() {
        // F3: Fail-closed IANA Global Unicast (2000::/3) allowlist blocks all non-2000::/3 prefixes
        // while preserving allowed public IPv4-mapped/embedded addresses and public 2000::/3 hosts.
        for raw in [
            "::",
            "::1",
            "0100::1",
            "1fff:ffff::1",
            "4000::1",
            "5f00::1",
            "5f01::1",
            "6000::1",
            "8000::1",
            "a000::1",
            "c000::1",
            "e000::1",
            "fc00::1",
            "fe80::1",
            "fec0::1",
            "ff00::1",
            "2001::1",
            "2001:1ff:ffff::1",
            "2001:db8::1",
            "3fff::1",
            "3fff:0fff:ffff::1",
            "64:ff9b::10.0.0.1",
            "64:ff9b:1::8.8.8.8",
            "::ffff:0:127.0.0.1",
            "2002:7f00:1::1",
        ] {
            let ip: IpAddr = raw.parse().expect("valid IPv6");
            assert!(is_blocked_ip(ip), "expected {raw} to be blocked");
        }

        for raw in [
            "64:ff9b::8.8.8.8",
            "::ffff:0:8.8.8.8",
            "::ffff:8.8.8.8",
            "2002:808:808::1",
            "2000::1",
            "2001:200::1",
            "2001:4860:4860::8888",
            "2606:4700:4700::1111",
            "3fff:1000::1",
        ] {
            let ip: IpAddr = raw.parse().expect("valid IPv6");
            assert!(!is_blocked_ip(ip), "expected {raw} to be allowed");
        }

        // F4b: space+slash and CRLF+slash passwords must NEVER leak while preserving normal prose & query emails.
        for (raw, expected) in [
            (
                "https://alice:8080 /secret@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080 pa/ss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://secret_tok /en@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080 pa?sec@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080 pa#sec@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\r\n/ss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080\r\n/ss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\n/ss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\r\nss/word@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:p@ss\r\n/word@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:p/a@ss\r\n/word@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\r\nss?sec@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\r\nss#sec@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pa\r\nss@example.com/users?email=bob@example.com",
                "https://example.com/users?email=bob@example.com",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert_eq!(redacted, expected, "redact_url_credentials({raw:?})");
            assert!(!redacted.contains("alice"), "leaked in {redacted}");
            assert!(!redacted.contains("secret_tok"), "leaked in {redacted}");

            let err = format!("failed on {raw} (contact ops@example.com)");
            let scrubbed = scrub_error_credentials(&err, "", "");
            assert_eq!(
                scrubbed,
                format!("failed on {expected} (contact ops@example.com)"),
                "scrub_error_credentials({err:?})"
            );
        }

        let multiline = "https://alice:foo://bar\ncontact ops@example.com";
        assert!(scrub_error_credentials(multiline, "", "").contains("contact ops@example.com"));

        // F5: Reject leading dot and empty DNS labels in host allowlist patterns.
        for invalid in [
            ".example.com",
            "..example.com",
            "*..example.com",
            "api..example.com",
            "*.api..example.com",
        ] {
            assert!(
                !is_valid_host_pattern(invalid),
                "expected invalid host pattern `{invalid}` to be rejected"
            );
        }
        for valid in ["api.example.com", "*.example.com", "api.example.com."] {
            assert!(
                is_valid_host_pattern(valid),
                "expected valid host pattern `{valid}` to be accepted"
            );
        }
    }

    #[test]
    fn v0150_rejects_double_dot_allowlist_and_blocks_ipv4_compatible_ipv6_unconditionally() {
        // 1. Double-dot patterns (including trailing `..`) are rejected by `is_valid_host_pattern`.
        for invalid in [
            "example.com..",
            "*.example.com..",
            "a..example.com",
            "*.a..example.com",
            "..example.com",
            ".example.com",
        ] {
            assert!(
                !is_valid_host_pattern(invalid),
                "expected invalid pattern `{invalid}` to be rejected"
            );
        }

        // 2. Double-dot hostnames never match wildcard or exact allowlist rules.
        let policy = OutboundHttpPolicy {
            allowed_hosts: vec!["api.example.com".to_owned(), "*.trusted.test".to_owned()],
            ..OutboundHttpPolicy::default()
        };
        for bad_url in [
            "https://a..trusted.test/v1",
            "https://a.b..trusted.test/v1",
            "https://sub.trusted.test../v1",
            "https://api.example.com../v1",
            "https://.trusted.test/v1",
        ] {
            assert!(
                policy.validate_url_preflight(bad_url).is_err(),
                "expected double-dot host URL `{bad_url}` to be rejected"
            );
        }
        for ok_url in [
            "https://api.example.com./v1",
            "https://sub.trusted.test./v1",
            "https://a.b.trusted.test/v1",
        ] {
            assert!(
                policy.validate_url_preflight(ok_url).is_ok(),
                "expected valid FQDN URL `{ok_url}` to be allowed"
            );
        }

        // 3. Unconditionally block deprecated RFC 4291 IPv4-compatible IPv6 (`::/96`),
        //    including public-looking IPv4 embeddings like `::8.8.8.8` as well as loopback/metadata/private,
        //    while enforcing IPv4 SSRF checks on `::ffff:0:0/96` and `64:ff9b::/96`.
        for raw in [
            "::",
            "::1",
            "::0.0.0.0",
            "::127.0.0.1",
            "::169.254.169.254",
            "::10.0.0.1",
            "::192.168.1.1",
            "::8.8.8.8",
            "::1.1.1.1",
            "::ffff:0.0.0.0",
            "::ffff:127.0.0.1",
            "::ffff:10.0.0.1",
            "::ffff:169.254.169.254",
            "64:ff9b::0.0.0.0",
            "64:ff9b::127.0.0.1",
            "64:ff9b::10.0.0.1",
            "64:ff9b::169.254.169.254",
        ] {
            let ip: IpAddr = raw.parse().expect("valid IPv6 literal");
            assert!(is_blocked_ip(ip), "expected `{raw}` to be blocked");
        }

        for allowed in [
            "::ffff:8.8.8.8",
            "64:ff9b::8.8.8.8",
            "::ffff:0:8.8.8.8",
            "2002:808:808::1",
            "2606:4700:4700::1111",
        ] {
            let ip: IpAddr = allowed.parse().expect("valid IPv6 literal");
            assert!(!is_blocked_ip(ip), "expected `{allowed}` to be allowed");
        }
    }

    #[test]
    fn v0170_wave49_redacts_tab_crlf_and_schemeless_sep_and_preserves_host_only_prose_emails() {
        // P1-3(a): WHATWG Url::parse strips \r, \n, AND \t anywhere in a URL. Tab inside CRLF
        // authority continuations must be skipped alongside \r/\n while space stays a prose boundary.
        for (raw, expected) in [
            (
                "https://alice:secret\r\n\t@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret\r\n\tpw@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret\n\t\tpw@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret\r\n\tp\tw@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret \r\n\t@example.com/v1",
                "https://example.com/v1",
            ),
            // P1-3(b): Schemeless `://` (preceded by space, tab, control char, punctuation, or
            // digits rather than a valid RFC 3986 scheme) followed by `@` before line end must be
            // scanned as malformed userinfo.
            (
                "https://alice:secret ://foo@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret\t://foo@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret 123://foo@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret/://foo@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret\r\n://foo@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:p@ss ://foo@example.com/v1",
                "https://example.com/v1",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert_eq!(redacted, expected, "redact_url_credentials({raw:?})");
            assert!(!redacted.contains("alice"), "leaked in {redacted:?}");
            assert!(!redacted.contains("secret"), "leaked in {redacted:?}");

            let err = format!("failed on {raw} (contact ops@example.com)");
            let scrubbed = scrub_error_credentials(&err, "", "");
            assert_eq!(
                scrubbed,
                format!("failed on {expected} (contact ops@example.com)"),
                "scrub_error_credentials({err:?})"
            );
        }

        // Valid chained URLs preceded by a valid RFC 3986 scheme remain independent boundaries.
        let chained_prose =
            "failed on https://api.example.com/v1 and https://bob:pw@other.example.com/v2";
        assert_eq!(
            scrub_error_credentials(chained_prose, "", ""),
            "failed on https://api.example.com/v1 and https://other.example.com/v2"
        );

        // Tab-indented prose line after CRLF still stops at `' '` and stays intact.
        let tab_prose = "failed on https://api.service.internal\r\n\tcontact ops@example.com";
        assert_eq!(scrub_error_credentials(tab_prose, "", ""), tab_prose);

        // P2-6: Valid credential-free host-only URL followed by prose email on the same line
        // must NOT be corrupted.
        for clean in [
            "error connecting to https://api.service.internal (contact ops@example.com for help)",
            "error connecting to https://api.service.internal:8443 (contact ops@example.com for help)",
            "error connecting to https://api.service.internal contact ops@example.com",
            "error connecting to https://api.service.internal, ops@example.com",
            "see (https://api.service.internal) ops@example.com",
        ] {
            assert_eq!(
                scrub_error_credentials(clean, "", ""),
                clean,
                "must preserve clean prose message: {clean:?}"
            );
        }

        // Malformed userinfo with colon or single-word tail continues to be redacted.
        for (raw, expected) in [
            (
                "https://alice:8080 pw@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080 pw1 pw2@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://secret_tok en@example.com/v1",
                "https://example.com/v1",
            ),
        ] {
            assert_eq!(scrub_error_credentials(raw, "", ""), expected);
        }
    }

    #[test]
    fn wave50_redacts_tab_punctuation_and_backslash_userinfo() {
        for (raw, expected) in [
            (
                "https://alice\t(secret)@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice\tp,1@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice\tfoo;bar@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:pass (1)@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:8080 foo,bar@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice\\secret@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:secret\\foo@example.com/v1",
                "https://example.com/v1",
            ),
        ] {
            let redacted = redact_url_credentials(raw);
            assert_eq!(redacted, expected, "redact_url_credentials({raw:?})");
            assert!(!redacted.contains("alice"));
            assert!(!redacted.contains("secret"));

            let scrubbed = scrub_error_credentials(raw, "", "");
            assert_eq!(scrubbed, expected, "scrub_error_credentials({raw:?})");
        }
    }

    #[test]
    fn wave51_blocks_rfc5214_isatap_private_and_metadata_embedded_ipv4() {
        for blocked in [
            "2001:db9::5efe:127.0.0.1",
            "2001:db9::5efe:169.254.169.254",
            "2001:db9::200:5efe:10.0.0.1",
            "2001:db9::200:5efe:169.254.169.254",
        ] {
            let ip: IpAddr = blocked.parse().unwrap();
            assert!(
                is_blocked_ip(ip),
                "ISATAP private/metadata address must be blocked: {blocked}"
            );
        }
        let public_isatap: IpAddr = "2001:db9::200:5efe:93.184.216.34".parse().unwrap();
        assert!(
            !is_blocked_ip(public_isatap),
            "ISATAP public IPv4 should remain allowed when global prefix is public"
        );
    }

    #[test]
    fn wave52_blocks_non_global_ipv6_with_isatap_public_tail_and_redacts_crlf_space_userinfo() {
        for blocked in [
            "fe80::5efe:8.8.8.8",
            "fe80::200:5efe:1.1.1.1",
            "fd00::5efe:8.8.8.8",
            "fc00::200:5efe:93.184.216.34",
            "ff02::5efe:8.8.8.8",
            "fec0::5efe:8.8.8.8",
            "64:ff9b:1::5efe:8.8.8.8",
            "100::5efe:8.8.8.8",
            "2001::5efe:8.8.8.8",
            "2001:db8::5efe:8.8.8.8",
            "3fff::5efe:8.8.8.8",
        ] {
            let ip: IpAddr = blocked.parse().unwrap();
            assert!(
                is_blocked_ip(ip),
                "Non-global IPv6 with ISATAP public IPv4 tail MUST be blocked: {blocked}"
            );
        }

        for (raw, expected) in [
            (
                "https://alice:supersecret\r\npa ss@example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:supersecret\r\n @example.com/v1",
                "https://example.com/v1",
            ),
            (
                "https://alice:supersecret\n pa ss@example.com/v1",
                "https://example.com/v1",
            ),
        ] {
            assert_eq!(redact_url_credentials(raw), expected);
            assert_eq!(scrub_error_credentials(raw, "", ""), expected);
        }

        // Preserve unrelated prose emails after CRLF
        let prose = "failed on https://api.service.internal\r\n\tcontact ops@example.com";
        assert_eq!(scrub_error_credentials(prose, "", ""), prose);
        let prose_port = "failed on https://api.service.internal:8443\r\ncontact ops@example.com";
        assert_eq!(scrub_error_credentials(prose_port, "", ""), prose_port);
    }
}
