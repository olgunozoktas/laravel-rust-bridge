# Laravel Rust Bridge Sidecar Wire Protocol (v1)

Any standalone daemon (written in Rust or any other language) that implements this newline-delimited JSON (NDJSON) protocol can plug directly into `olgunozoktas/laravel-rust-bridge` via `RustBridge::registerSidecar()` and `RustBridge::registerSidecarModule()`.

---

## 1. Transport & Startup Handshake

- **Supported endpoints:**
  - Unix domain socket: `unix:///absolute/path/to/sidecar.sock` (recommended on Linux/macOS; create with `0600` permissions via `umask(0o177)` around `bind()`).
  - TCP loopback: `tcp://127.0.0.1:<port>` (set `TCP_NODELAY`; refuse non-loopback binds unless authentication is enabled).
- **Framing:** UTF-8 JSON objects terminated by a single `\n` byte (LF). Maximum frame size: `4 MiB` (`4,194,304` bytes).
- **Persistent connections:** A single TCP or Unix connection handles multiple sequential request/response frames until the client disconnects or the server's idle timeout expires.
- **Pipelining:** A client may write several request frames before it reads a response. The server must answer the frames of one connection in the order it received them, with exactly one response frame per request frame. PHP's `SidecarTransport::callMany()` depends on this order. After it sends a `MALFORMED_JSON` or `FRAME_TOO_LARGE` error, the server closes the connection, so the later frames of that connection get no response.
- **Startup readiness line (optional for process supervisors/tests):** Print `READY <endpoint>\n` to stdout and flush once the listener is bound.

---

## 2. Request Frame (PHP → Sidecar)

```json
{
  "id": "r1",
  "module": "acme-search",
  "action": "query",
  "auth_token": "optional-shared-secret",
  "payload": {
    "q": "laravel"
  }
}
```

| Field | Type | Required | Description |
| --- | --- | --- | --- |
| `id` | `string` | Yes | Unique per-connection correlation ID echoed verbatim in the response. |
| `module` | `string` | Yes | Registered module slug (or `"system"` for built-in control actions). |
| `action` | `string` | Yes | Operation name inside the module. |
| `auth_token` | `string` | Conditional | Shared secret verified in constant time when server authentication is active. |
| `payload` | `object` | Yes | JSON object of module-specific arguments (`{}` when empty). |

---

## 3. Response Frame (Sidecar → PHP)

### Success

```json
{
  "id": "r1",
  "ok": true,
  "result": {
    "hits": []
  }
}
```

### Error

```json
{
  "id": "r1",
  "ok": false,
  "error": {
    "code": "INVALID_INPUT",
    "message": "query cannot be empty"
  }
}
```

### Standard Error Codes

| Code | Meaning | Circuit Breaker Behaviour |
| --- | --- | --- |
| `UNAUTHORIZED` | Missing or invalid `auth_token` | Does **not** trip circuit breaker |
| `UNKNOWN_MODULE` | Requested `module` is not registered | Does **not** trip circuit breaker |
| `UNKNOWN_ACTION` | Requested `action` is not supported | Does **not** trip circuit breaker |
| `INVALID_INPUT` | Malformed or out-of-range payload | Does **not** trip circuit breaker |
| `FRAME_TOO_LARGE` | Request exceeded 4 MiB line limit (server closes socket) | Does **not** trip circuit breaker |
| `MALFORMED_JSON` | Request line was not valid JSON (server closes socket) | Does **not** trip circuit breaker |
| `INVALID_REQUEST_ID` | Request `id` exceeded 128 bytes (empty `id`; server closes socket) | Does **not** trip circuit breaker |
| `RESPONSE_TOO_LARGE` | Response exceeded `--max-frame-response-bytes` (empty `id` Tier-3 fallback closes socket) | Does **not** trip circuit breaker |

Transport-level failures (refused connection, socket closed mid-exchange, read timeout) trip `CircuitBreakerTransport` when enabled.

---

## 4. Required Health Action (`system.health`)

`php artisan rust-bridge:status` and `BridgeManager::diagnostics()` call `module = "system"`, `action = "health"`, `payload = {}`.

Servers must respond with:

```json
{
  "id": "r1",
  "ok": true,
  "result": {
    "status": "ok",
    "protocol_version": 1,
    "sidecar_version": "0.1.0",
    "auth_enabled": true,
    "modules": ["acme-search"],
    "actions": {
      "acme-search": ["query"]
    }
  }
}
```
