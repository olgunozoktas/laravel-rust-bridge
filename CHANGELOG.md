# Changelog

All notable changes to `olgunozoktas/laravel-rust-bridge` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.14.0] - 2026-12-29

### Security, Reliability, Performance & Formal Verification (Wave 46: Octane Sandbox CB Isolation, IPv6 Global Allowlist, Redaction & Hot-Path Perf)

- **Octane sandbox `SidecarTransport::class` override under `circuit_breaker.enabled = true` (`src/Sidecar/SidecarManager.php`):** When `$name === 'default'` and `$sandboxConfig->circuitBreakerEnabled` is `true` and no distinct sandbox `CircuitBreakerTransport::class` is bound, checks `resolveDistinctSandboxTransport($container, SidecarTransport::class)` and wraps that sandbox inner transport in a sandbox-scoped `CircuitBreakerTransport` (cached in `$this->sandboxTransports[$container]['default']`) instead of delegating back to root.
- **Dynamic `sidecarConnection` closures (`src/Modules/SidecarModuleDefinition.php`, `examples/laravel-http/src/LaravelHttpServiceProvider.php`, `examples/async-fanout/src/AsyncFanoutServiceProvider.php`):** Updates `SidecarModuleDefinition::__construct()` to accept `string|Closure $sidecarConnection = 'default'`, adds `resolveSidecarConnection(Application $app): string` used in both `resolve()` and `diagnose()`, and passes per-container config-reading closures from both example providers so Octane tenants can override `sidecar_connection` dynamically.
- **Fail-closed IPv6 Global Unicast (`2000::/3`) SSRF allowlist (`examples/laravel-http/rust/core/src/policy.rs`):** After `to_ipv4_mapped()` and `embedded_ipv4()` checks (preserving allowed public `64:ff9b::8.8.8.8`, `::ffff:0:8.8.8.8`, `2002:808:808::1`), rejects any IPv6 address outside IANA Global Unicast `2000::/3` (`(segments[0] & 0xe000) != 0x2000`) plus the existing `2000::/3` special-purpose carve-outs (`2001::/23`, `2001:db8::/32`, `3fff::/20`).
- **Secret redaction & pre-await zeroization (`examples/laravel-http/rust/core/src/{lib,policy}.rs`, `examples/laravel-http/src/Data/HttpBatchRequest.php`, `rust/sidecar/src/{protocol,server/connection}.rs`, `src/Data/SidecarReply.php`):**
  - Scrubs `error_message` via `policy::scrub_error_credentials(m, "", "")` inside `HttpBatchItemResponse::fmt::Debug`.
  - Fixes space+`/` credential leaks in Rust `scrub_error_credentials()` and CRLF+`/` credential leaks (plus WHATWG `Url::parse` control-char stripping bypass) in both Rust and PHP while preserving query `@` and multiline prose (`\ncontact ops@example.com`).
  - Immediately zeroizes owned `auth_token` right after `self.auth.verify(...)` in `protocol.rs` and scrubs all non-payload raw frame bytes in `line_buf` before awaiting slow async module futures in `connection.rs`.
  - Adds `#[\SensitiveParameter]` to `HttpBatchRequest::__construct($body)`, `HttpBatchRequest::postJson($payload)`, and `SidecarReply::success($result)`, plus `SidecarReply::__debugInfo()` redacting `$value` as `'[REDACTED]'`.
- **CLI, protocol, config-key & `ImageLimits` hardening:**
  - Rejects leading `.` and empty DNS labels (`host_part.starts_with('.') || host_part.split('.').any(str::is_empty)`) in `is_valid_host_pattern()`.
  - Validates `--user-agent` against CR/LF/NUL/`HeaderValue::from_str`, rejects `--max-response-bytes 0`, and exposes `--max-batch-timeout-ms` and `--max-response-headers-bytes` in `laravel-rust-http-sidecar`.
  - Masks `async-fanout` `checksum` to 63 bits (`& (i64::MAX as u64)`) for lossless PHP signed 64-bit `int` decoding; updates `docs/protocol-v1.md` with all error codes (`INVALID_PAYLOAD`, `SERIALIZATION_ERROR`, `BUSY`, `RUNTIME_ERROR`), server connection-close rules, and `"security"` health summary; aligns trimmed config keys in `SidecarManager::resolveConfig()` / `tryResolveRootConfig()` / `allNamedConfigs()`; exposes and uses clamped effective `ImageLimits` getters consistently across `limits.rs` and `lib.rs`.
- **Verified performance upgrades:**
  - Word-aligned `zeroize_slice` (`align_to_mut::<usize>()` + volatile stores, **`7.93x` faster** on 4 MiB buffers: `2,105.03 µs → 265.50 µs`, `15.80 GB/s`).
  - Eliminates duplicate full-buffer CR/LF scan on `handle_raw_held` (single pass in `BoundedFrameWriter`, compacting only on rare `InvalidData` fallback) and pre-sizes `LaravelHttpModule::run_raw()` JSON output buffers.
  - Reusable static error-handler closures in `SidecarTransport` and `PipelinedExchange` (**`2.24x` faster** hook setup over 100k calls, zero per-RPC closures, zero GC cycles).
  - Vectorized `as_chunks::<16>()` opaque-alpha check + zero-alloc in-place `Rgba8 → Rgb8` compaction for opaque screenshots (**`1.52x` faster** vs `v0.13.0` on opaque 1080p RGBA8 PNG at `effort = 4`, `-25%` pixel RAM).
- **Formal verification:** Extends `ClientConnectionPool.tla` with `NoInnerOverrideBypassUnderCircuitBreaker` + `client-pool-buggy-octane-inner-override-cb.cfg` (**68,667 states / 25,236 distinct**, 0 violations; **11/11** buggy cfgs exit 12; **48 domain invariants / 47 buggy counterexamples** across all 4 specs) and passes **73 AnTT Polyglot proofs** (`0` refused, `0` error diagnostics), **184/184** Rust release tests, and **264/264** PHP Pest tests with native `.so`.

## [0.13.0] - 2026-12-29

### Security, Reliability & Hardening (Wave 45: Octane Sandbox Auto-Resolution, Root Singleton Isolation, URL Control-Char/CRLF Redaction & Sidecar Frame/EOF Hardening)

- **Octane cross-tenant auto-resolution (`src/BridgeManager.php`, `src/Sidecar/SidecarManager.php`):** Defaults `$app === null` in `BridgeManager::module()`, `BridgeManager::sidecar()`, and `SidecarManager::connection()` to the active container (`Container::getInstance()` when it is an `Illuminate\Contracts\Foundation\Application`, else `$this->app`) while keeping `$this->app` immutable as the root container for `$container !== $this->app` isolation checks.
- **Fail-closed Octane named sidecar revocation (`src/Sidecar/SidecarManager.php`):** Removes the unconditional fallback to `$this->registeredConfigs[$name]` in `resolveConfig()`; sandboxes inherit boot-time `register()` overrides only when `$raw === $rootRaw` and fail closed with `InvalidArgumentException` when revoking or overriding with a non-array.
- **Octane socket cleanup & root singleton bleed prevention (`src/RustBridgeServiceProvider.php`, `src/Sidecar/SidecarManager.php`, `src/Support/ContainerInspector.php`, `examples/image-variants/src/ImageVariantsServiceProvider.php`):** Adds `ContainerInspector::sharedInstance()` to inspect live `Container::$instances` without triggering lazy instantiation; clears cloned root transport singletons on `RequestReceived`/`TaskReceived`/`TickReceived` without closing root sockets; makes `SidecarTransport`/`CircuitBreakerTransport` closures sandbox-config-aware; disconnects and forgets sandbox-resolved `[SidecarTransport, CircuitBreakerTransport, SidecarTransportInterface, SidecarPipelineInterface]` (`!==` root) on `RequestTerminated`/`TaskTerminated`/`TickTerminated`; switches `ImageInputValidator` and `GdImageVariantGenerator` to `bind()`.
- **Rust URL credential redaction bypass fix (`examples/laravel-http/rust/core/src/policy.rs`):** Checks `rest[token_end_rel..scan_end]` for a same-line (or CRLF-split) `@` in the remaining URL authority before accepting `Url::parse(full_token)` as credential-free, blocking whitespace/host-port/control-char credential leaks (`https://secret_tok en@example.com/v1`, `https://alice:8080 pw@example.com/v1`).
- **PHP & Rust URL ASCII control-character rejection & CRLF credential redaction (`examples/laravel-http/src/Data/HttpBatchRequest.php`, `examples/laravel-http/src/Data/HttpBatchResponse.php`, `examples/laravel-http/rust/core/src/policy.rs`):** Rejects ASCII control characters (`[\x00-\x1F\x7F]`) in `HttpBatchRequest::__construct()` and `OutboundHttpPolicy::validate_url_preflight()` before `Url::parse()`, hardens `redactUrlCredentials()` / `scrub_error_credentials()` against embedded `\r`/`\n` inside userinfo while preserving multiline prose boundaries, and redacts URL credentials in `HttpBatchResponse::__debugInfo()['errorMessage']`.
- **Unterminated NDJSON frame rejection on EOF (`rust/sidecar/src/server/connection.rs`):** Enforces `!line_buf.inner.ends_with(b"\n")` after frame-size checks so truncated frames on client EOF flush prior buffered replies, zeroize/clear buffers, and close cleanly without dispatching.
- **Bounded `LineBuf` growth without 8 MiB heap doubling (`rust/sidecar/src/server/connection.rs`):** Adds AnTT-verified `next_line_buf_capacity()` capped at `MAX_LINE_BYTES` (`4 MiB`), caps `LineBuf::extend_from_slice()` growth under both zeroizing and non-zeroizing modes, and detects overflow in `read_line_into()` via `ReadLineOutcome::Exceeded` without allocating an 8 MiB doubled buffer.
- **`#[\SensitiveParameter]`, `__debugInfo()` & `catch_unwind` parity (`src/Sidecar/SidecarTransport.php`, `src/Data/SidecarCall.php`, `examples/image-variants/rust/ext/src/lib.rs`):** Annotates `$rawLine` in `SidecarTransport::decodeReply()` with `#[\SensitiveParameter]`, adds `SidecarCall::__debugInfo()` redacting `$payload`, and wraps `laravel_rust_image_variants_version()` + `laravel_rust_image_variants_abi_version()` in `std::panic::catch_unwind`.

## [0.12.0] - 2026-12-29

### Security, Reliability & Hardening (Wave 44: Pipeline Socket Desync Guard, Octane Precedence, URL Credential Redaction & Pre-Decode Image Limits)

- **Pipelined socket write-complete cleanliness guard (`src/Sidecar/PipelinedExchange.php`):** Requires `$allWritten = $frameIdx === $frameCount && $frameOffset === 0;` in `PipelinedExchange::run()`'s `$clean` calculation so early peer replies arriving before all request frames finish writing force `SidecarTransport` to disconnect rather than reuse a desynchronized socket.
- **Octane sandbox boot-time `register()` precedence (`src/Sidecar/SidecarManager.php`):** Compares sandbox `rust_bridge.sidecars.<name>` against root's config array when `$this->registeredConfigs[$name]` exists; unchanged sandboxes (`$raw === $rootRaw`) inherit boot-time programmatic overrides and share root's persistent transport and `CircuitBreakerTransport`, while true tenant config overrides remain isolated per sandbox.
- **Malformed `://`-in-password URL credential redaction (`examples/laravel-http/rust/core/src/policy.rs`, `examples/laravel-http/src/Data/HttpBatchRequest.php`):** Checks whether the slice before any nested `://` contains `/`, `?`, `#`, or whitespace; if not and an `@` appears later on the same non-newline line (e.g. `https://alice:foo://bar@badhost/v1`, `https://alice://bar@badhost/v1`, `https://alice:a://b://c@badhost/v1`), treats `://` as malformed userinfo and strips up to that `@` without breaking chained URLs or crossing newlines.
- **Pre-decode image target & aggregate output pixel limits (`examples/image-variants/rust/core/src/lib.rs`, `examples/image-variants/src/Php/GdImageVariantGenerator.php`):** Runs `validate_target_variants(header_w, header_h, widths, limits)?` inside `decode_once()` immediately after `limits.check_dimensions()` (before `DynamicImage::from_decoder()`) in Rust, and validates target dimensions & aggregate output pixels from `validateImageHeader()` BEFORE `imagecreatefromstring()` in PHP GD, keeping post-decode validation as defense-in-depth.
- **`#[\SensitiveParameter]` on pipelined & response DTOs (`src/Data/SidecarCall.php`, `src/Sidecar/SidecarTransport.php`, `src/Support/CircuitBreakerTransport.php`, `examples/laravel-http/src/Data/HttpBatchResponse.php`):** Annotates `$payload` (`SidecarCall::__construct`, `HttpBatchResponse::fromPayload`), `$calls` (`SidecarTransport::callMany`, `CircuitBreakerTransport::callMany`/`callOneByOne`), and `$url`/`$headers` (`HttpBatchResponse::__construct`) with `#[\SensitiveParameter]`.
- **Numeric string header key safety (`examples/laravel-http/src/LaravelRustHttpClient.php`):** Casts `(string) $name` and `(string) $value` before `preg_match()` in `sendBatch()` to prevent `TypeError` on numeric string header keys under `strict_types=1`.
- **Descriptive `SidecarPipelineInterface` sandbox error (`src/RustBridgeServiceProvider.php`):** Aligns return types on `SidecarTransportInterface` and `SidecarPipelineInterface` bindings and throws a descriptive `SidecarTransportException` when a sandbox overrides `SidecarTransportInterface` with a non-pipeline transport.
- **Unix stale-socket UID ownership check & empty `unix://` path guard (`rust/sidecar/src/server.rs`):** Verifies `metadata.uid() == libc::geteuid()` (and re-checks on `latest` before `remove_file`) returning `PermissionDenied` before probing/unlinking stale sockets, and rejects empty/whitespace `unix://` paths with `InvalidInput` before acquiring `UnixSocketBindLock`.
- **Domain-agnostic `NativeFallbackTriggered` (`src/Events/NativeFallbackTriggered.php`):** Changes default `$fallbackBackend` from `'php-gd'` to `'php'` and keeps the event docblock domain-agnostic.

## [0.11.0] - 2026-12-28

### Security, Reliability, Performance & Formal Verification (Wave 43: Memory Retention, Octane Sandbox Reuse, Secret Redaction & Bounded Streaming)

- **Permanent `THREAD_RESIZER` RSS leak fix on large-source downscales (`examples/image-variants/rust/core/src/lib.rs`):** Replaces `ResizerResetGuard { should_reset: bool }` (which only checked target `needed_bytes`) with an unconditional `Drop` guard checking `resizer.size_of_internal_buffers() > MAX_RETAINED_SCRATCH_BYTES` and calling `resizer.reset_internal_buffers()`, preventing oversized intermediate buffers (such as 36–540+ MiB premultiplied-alpha or horizontal-pass buffers retained when downscaling huge RGBA/RGB sources to small target widths) from lingering permanently on worker threads.
- **Octane single-tenant persistent socket & `CircuitBreakerTransport` reuse with strict tenant-override isolation (`src/Data/SidecarEndpointConfig.php`, `src/Sidecar/SidecarManager.php`):** Adds constant-time `SidecarEndpointConfig::equals(self $other): bool` (`hash_equals` when both `authToken` are non-null, `===` for nulls and all other fields). In `SidecarManager::connection($name, $container)` when `$container !== $this->app`, resolves `$sandboxConfig = $this->resolveConfig($name, $container)` first (preserving fail-closed throwing if removed in sandbox), and delegates to `$this->connection($name, $this->app)` whenever root has `$name` configured with an equal config — restoring persistent socket reuse and cross-request `CircuitBreakerTransport` state for single-tenant Octane apps while keeping any tenant override strictly isolated in `WeakMap` and disconnected on `RequestTerminated`.
- **Hardened `HttpBatchRequest::redactUrlCredentials()` & `#[\SensitiveParameter]` on `$url` (`examples/laravel-http/src/Data/HttpBatchRequest.php`):** Locates the inner scheme immediately preceding each `$sepPos`, runs `@parse_url()` on that inner URL slice only (fixing chained/embedded URLs), redacts whenever `isset($parsed['user']) || isset($parsed['pass']) || $parsed === false || ! isset($parsed['host'])`, and strips up to `strrpos($segment, '@')` without requiring `:` (redacting user-only/whitespace malformed credentials while preserving `@` in query strings). Adds `#[\SensitiveParameter]` to `$url` across `__construct()`, `get()`, and `postJson()`.
- **Response header & URL credential redaction (`examples/laravel-http/rust/core/src/lib.rs`, `examples/laravel-http/src/Data/HttpBatchResponse.php`):** Implements manual `fmt::Debug` on `HttpBatchItemResponse` and `__debugInfo()` on `HttpBatchResponse`, redacting sensitive response headers (`Set-Cookie`, `Authorization`, `Proxy-Authorization`, `Cookie`, `X-Api-Key`, `*token*`, `*secret*`, `*key*`) as `'[REDACTED]'` and stripping URL credentials.
- **Pre-`catch_unwind` FFI allocation elimination (`examples/image-variants/rust/ext/src/lib.rs`):** Changes `laravel_rust_image_variants_generate_webp_variants` to accept `widths: &ZendHashTable`, checking `widths.len() > limits.max_variants` inside `catch_unwind` before allocating a single `Vec<u32>` via `Zval::long`, preventing pre-guard FFI OOM from oversized PHP width arrays.
- **TOCTOU-safe bounded stream reads (`examples/image-variants/src/Jobs/GenerateScreenshotVariantsJob.php`):** Replaces unbounded `$storage->get()` with `$storage->readStream()` + `stream_get_contents($stream, $maxInputBytes + 1)` inside `try`/`finally` (`fclose`), rejecting objects whenever `strlen($bytes) > $maxInputBytes`.
- **Zero-alloc wildcard allowlist & `#[\SensitiveParameter]` on `$payload` (`examples/laravel-http/rust/core/src/policy.rs`, `src/Sidecar/SidecarTransport.php`, `src/Support/CircuitBreakerTransport.php`):** Replaces `lower_host.ends_with(&format!(".{suffix}"))` with zero-alloc `lower_host.strip_suffix(suffix).is_some_and(|prefix| prefix.len() >= 2 && prefix.ends_with('.') && !prefix.starts_with('.'))` (also rejecting degenerate `.example.com` leading-dot hosts), and annotates `array $payload` with `#[\SensitiveParameter]` on `SidecarTransport::call()`, `SidecarTransport::encodeFrame()`, and `CircuitBreakerTransport::call()`.
- **Formal verification (`docs/formal/*.tla` & AnTT Polyglot):** Extends `ClientConnectionPool.tla` with `NoPerRequestBreakerResetOnMatchingSandbox` (`client-pool-buggy-octane-no-root-reuse.cfg`) and `NoTenantOverrideSharingRoot` (`client-pool-buggy-octane-override-delegates-root.cfg`) — **47 domain safety invariants**, **46/46 buggy counterexamples** exit 12, **0 errors** across all 4 fixed specs (`ClientConnectionPool.tla`: 26,966 states / 10,432 distinct) — plus **62 AnTT Polyglot proofs** (22 contracts, 40 arithmetic guards, 0 refused).

## [0.10.0] - 2026-12-28

### Security, Reliability, Performance & Formal Verification (Wave 42: First-RPC Auth Promotion, Octane Default & Sibling Isolation, Aggregate ImageLimits, Secret Redaction & Hot-Path Perf)

- **Early sidecar auth promotion preventing valid first RPC >= 5s drops (`rust/sidecar/src/server/connection.rs`):** Promotes `authenticated = true`, `consecutive_auth_failures = 0`, and `consecutive_blank_lines = 0` immediately after `dispatch_frame_wire_held()` returns `Ok(...)` whenever `!is_unauthorized && !is_invalid_request_id` (BEFORE `compute_write_timeout()`), ensuring valid authenticated first RPCs whose handler runs `>= PRE_AUTH_TIMEOUT` (5 s) flush their `ok: true` reply under `idle_timeout` instead of being dropped silently.
- **Octane `'default'` sidecar cross-tenant isolation & socket leak fix (`src/Sidecar/SidecarManager.php`, `src/RustBridgeServiceProvider.php`):** Checks `if ($container !== $this->app)` BEFORE `if ($name === 'default')` in `SidecarManager::connection()`, resolving `'default'` from `(array) $container->make('config')->get('rust_bridge.sidecar', [])` via `SidecarEndpointConfig::fromArray()` and caching it in `$this->sandboxTransports[$container]['default']` (while honoring explicit sandbox-bound `SidecarTransportInterface` instance overrides distinct from root). Updates `$resolveActiveTransport` in `RustBridgeServiceProvider::register()` so `$app !== $this->app` delegates to root `SidecarManager::connection('default', $app)`, guaranteeing sandbox default sockets are isolated per tenant and disconnected cleanly on `RequestTerminated` / `WorkerStopping`.
- **Octane `RequestTerminated` sibling sandbox disconnect race fix (`src/BridgeManager.php`, `src/RustBridgeServiceProvider.php`):** Changes `BridgeManager::flushResolvedModules(?Application $sandbox)` to check `if ($sandbox !== null)` so passing an explicit `$sandbox` ALWAYS calls `disconnectSandbox($sandbox)` and never escalates to `disconnectAllSandboxes()` (even when a sandbox owns its own `BridgeManager` instance), and deduplicates `SidecarManager` / `BridgeManager` instances in `RustBridgeServiceProvider`'s termination listener.
- **Multi-variant upscaling bomb aggregate `ImageLimits` cap (`examples/image-variants/`):** Adds `max_total_output_pixels` (default `80_000_000`, clamped to `[1, 1_073_610_756]` via AnTT-verified `clamp_total_output_pixels_limit`) to `ImageLimits` (`limits.rs`), `ext/src/lib.rs`, `ImageInputValidator`, `NativeImageVariantGenerator`, and `ImageVariantsServiceProvider`; upper-clamps `max_variants` to `MAX_ALLOWED_VARIANTS` (`64`, via AnTT-verified `clamp_max_variants_limit`); rejects any request whose aggregate `sum(target_pixels)` across all widths exceeds `max_total_output_pixels` BEFORE allocating or resizing in Rust (`render_all_parallel`, `profile_webp_variants`) and PHP (`GdImageVariantGenerator`); deterministically drops `VariantTask::source` before `reply.send()` in `pool.rs`.
- **Secret redaction in `HttpBatchItem` (`fmt::Debug`) & `HttpBatchRequest` (`__debugInfo()` + `#[\SensitiveParameter]`):** Replaces derived `Debug` on `HttpBatchItem` (`examples/laravel-http/rust/core/src/lib.rs`) with a manual `fmt::Debug` redacting URL credentials via `policy::redact_url_credentials()` and replacing sensitive header values (`authorization`, `proxy-authorization`, `cookie`, `set-cookie`, `x-api-key`, `*token*`, `*secret*`, `*key*`) with `"[REDACTED]"`; adds matching `__debugInfo()` redaction and `#[\SensitiveParameter]` on `$headers` in `HttpBatchRequest` (`__construct`, `get`, `postJson`).
- **Tier-3 `RESPONSE_TOO_LARGE` protocol parity (`src/Sidecar/SidecarTransport.php`, `rust/sidecar/src/server/connection.rs`):** Adds `'RESPONSE_TOO_LARGE'` to `SidecarTransport::REQUEST_REJECTION_CODES` (treating empty-id Tier-3 fallbacks as clean RPC rejections that never trip `CircuitBreakerTransport`) and flushes + closes the connection cleanly in `connection.rs` whenever Tier-3 minimal empty-id fallback fires.
- **Hot-path performance (`examples/laravel-http`, `rust/sidecar`, `examples/async-fanout`):** Pre-sizes HTTP response body buffers via fallible `body.try_reserve(content_length.min(limit).min(256 * 1024))` in `examples/laravel-http/rust/core/src/lib.rs`; reuses a `LazyLock<Box<RawValue>>` `"null"` literal in `rust/sidecar/src/protocol.rs` when `payload` is omitted; implements `handle_raw` / `handle_raw_held` in `examples/async-fanout/rust/sidecar/src/module.rs` to eliminate double `serde_json::Value` DOM round-trips.
- **Formal verification (`docs/formal/*.tla` & AnTT Polyglot):** Extends `SidecarFramingDrain.tla` (`ValidFirstAuthRpcNeverDroppedByPreAuth` + `framing-drain-buggy-late-auth-promote.cfg`) and `ClientConnectionPool.tla` (`NoCrossTenantDefaultSidecarPoisoning` + `client-pool-buggy-octane-default-poison.cfg`, `NoSiblingSandboxDisconnectOnRequestTerminated` + `client-pool-buggy-sibling-sandbox-flush.cfg`) — **45 domain safety invariants**, **44/44 buggy counterexamples** exit 12, **0 errors** across all 4 fixed specs — plus **62 AnTT Polyglot proofs** (22 contracts including `clamp_max_variants_limit`, `clamp_total_output_pixels_limit`, `clamp_max_inflight_jobs`, and `clamp_concurrency`, 40 arithmetic guards, 0 refused).

## [0.9.0] - 2026-12-28

### Security, Reliability, Performance & Formal Verification (Wave 41 Hardening, Octane Sandbox Isolation, Zeroizing Reader & Coupled TLA+ Proofs)

- **NDJSON frame injection prevention via `RawValue` (`rust/sidecar/src/protocol.rs`, `rust/sidecar/src/server/connection.rs`):** Validates `RawValue` results in `dispatch_frame_wire_held()` against raw `\n`/`\r` bytes (compacting valid pretty-printed JSON into single-line `RpcResponse` or returning `SERIALIZATION_ERROR`) AND rejects any `b'\n'` or `b'\r'` byte inside `BoundedFrameWriter::write()` (truncating `write_buf` cleanly on error), guaranteeing no module can emit >1 NDJSON line per RPC.
- **Octane multi-tenant named sidecar sandbox isolation (`src/Sidecar/SidecarManager.php`, `src/BridgeManager.php`, `src/RustBridgeServiceProvider.php`):** Isolates per-request Octane sandbox containers (`$container !== $this->app`) inside a `WeakMap<Application, array>` without reading or mutating root `$this->configs` or `$this->transports`; adds `disconnectSandbox()` and `disconnectAllSandboxes()` wired into `BridgeManager::flushResolvedModules()` and Octane `RequestTerminated`/`TaskTerminated`/`TickTerminated`/`WorkerStopping` hooks so Tenant A overriding a named sidecar never poisons Tenant B or root `$this->app`; normalizes `trim($name)` consistently across `register()`, `connection()`, and `resolveConfig()`.
- **Config array & JSON secret redaction (`src/Data/SidecarEndpointConfig.php`):** Annotates `fromArray(#[\SensitiveParameter] array $config)` and implements `JsonSerializable` redacting non-null `authToken` as `'[REDACTED]'` so `json_encode($config)` and exception traces (even under `zend.exception_ignore_args=0`) never leak plaintext tokens.
- **`FD_SETSIZE = 1024` elimination, `STREAM_PEEK` probe & reduced error-handler churn (`src/Sidecar/SidecarTransport.php`, `src/Sidecar/PipelinedExchange.php`):** Replaces `stream_select(0, 0)` in `SidecarTransport::isStreamReusable()` with non-blocking `stream_socket_recvfrom($stream, 1, STREAM_PEEK)` + `!feof($stream)` (zero `FD_SETSIZE` limit, zero per-probe error-handler overhead, cleanly catching FIN `''`, trailing bytes, and TCP RST `false + feof === true`); consolidates `set_error_handler()`/`restore_error_handler()` to once per `SidecarTransport::exchange()` and once per `PipelinedExchange::run()`; adds bounded non-blocking polling fallback in `PipelinedExchange::run()` if `stream_select()` hits `FD_SETSIZE`; matches `errno=4` in `isInterruptedSystemCall()`, handles `EINTR` on `fwrite()`/`fread()`, and fast-fails with `'closed'` once aborted writes drain all replies for already-sent frames.
- **Embedded/chained URL credential redaction (`examples/laravel-http/rust/core/src/policy.rs`):** Advances `cursor` only past the current URL's authority (`auth_start + auth_end_rel`) in `scrub_error_credentials()`, handles malformed whitespace userinfo fail-closed even without `raw_url`, and scrubs chained `://` URLs in `redact_url_credentials()` so nested URLs such as `http://127.0.0.1:45503/proxy/https://alice:TOP_SECRET_PW@internal.svc/v1` are fully redacted while preserving `@` in query strings.
- **Zeroizing sidecar read buffer & reallocation scrubbing (`rust/sidecar/src/server/connection.rs`, `rust/sidecar/src/auth.rs`):** Replaces `tokio::io::BufReader` with a fixed-buffer `ZeroizingBufReader` that volatile-zeroizes consumed slices immediately on `consume()` and scrubs its entire backing slice on `Drop`, adds cancel-safe `read_line_into()` + zeroizing `LineBuf::extend_from_slice()` growth (scrubbing old allocations before freeing), trims `auth_token` consistently across `AuthGuard` and `CommonOptions` (zeroizing original untrimmed allocations), and closes the connection immediately on `INVALID_REQUEST_ID`.
- **Lock-protected `SocketFileGuard::drop()` (`rust/sidecar/src/server.rs`):** Acquires `UnixSocketBindLock::acquire(&self.path)` inside `SocketFileGuard::drop()` around `symlink_metadata` `(st_dev, st_ino)` verification and `remove_file` (failing closed if a restarting server holds the lock), and cleans up validation failures inside `bind_private_unix_socket()` directly under the caller's held lock without self-deadlock.
- **SWAR multibyte UTF-8 fast path (`examples/laravel-http/rust/core/src/budget.rs`):** Optimizes `word_needs_json_escape_scan()` to `(word.wrapping_sub(CTRL_MASK) & !word & HI) != 0 || has_byte(word, b'"') || has_byte(word, b'\\')` so non-ASCII multibyte UTF-8 payloads (`0x80..=0xFF`) stay on the 8-byte SWAR fast path, proven exact across all byte values `0x00..=0xFF`.
- **Formal verification (`docs/formal/*.tla` & AnTT Polyglot):** Splits `SocketFileGuard::drop()` into non-atomic `GuardStatSocket` + `GuardUnlinkSocket` in `UnixSocketBind.tla` (`unix-bind-buggy-unlocked-drop.cfg`), adds `NoRawNewlineInEmittedFrame` (`framing-drain-buggy-raw-newline.cfg`) to `SidecarFramingDrain.tla`, and adds `NoCrossTenantSandboxPoisoning` (`client-pool-buggy-octane-sandbox-poison.cfg`) to `ClientConnectionPool.tla` — **42 domain safety invariants**, **41/41 buggy counterexamples** verified exit 12, **0 errors** across all 4 fixed specs, and **47 AnTT Polyglot proofs** (18 contracts, 29 arithmetic guards, 0 refused).

## [0.8.0] - 2026-12-28

### Security, Reliability, Performance & Formal Verification (Wave 40 Hardening, Raw-JSON Fast Path & Coupled TLA+ Proofs)

- **Stack-trace secret redaction (`src/Sidecar/SidecarTransport.php`, `src/Sidecar/PipelinedExchange.php`):** Annotates `$frame` in `SidecarTransport::exchange()`, `$slice` in `SidecarTransport::writeSliceWithEintrRetry()`, and `$frames` in `PipelinedExchange::run()` with `#[\SensitiveParameter]` so `SidecarTransportException` and `InvalidArgumentException` stack traces never leak plaintext `auth_token` secrets.
- **Malformed userinfo credential redaction (`examples/laravel-http/rust/core/src/policy.rs`):** Fixes `redact_url_credentials()` to scan the full remainder after `://` via `rfind('@')` on `Url::parse` failure (protecting passwords containing spaces/control characters such as `https://alice:pa ss@bad host/v1`), and fixes `scrub_error_credentials()` so `"` and `>` inside userinfo (`https://alice:pa"ss@badhost/v1`) never break redaction before `@`.
- **Half-closed & trailing-bytes persistent socket readiness probe (`src/Sidecar/SidecarTransport.php`):** Adds `isStreamReusable()` in `connect(&$reused)` checking `stream_get_meta_data($stream)['unread_bytes'] > 0` AND a 0-timeout `stream_select([$stream], null, null, 0, 0)` probe with scoped `EINTR` handling; any `$ready !== 0` (FIN/RST after sidecar `idle_timeout` or trailing garbage) reconnects cleanly with `$reused = false` so non-idempotent POST RPCs never trip `CircuitBreakerTransport`.
- **Cancel-safe `Vec<u8>` framing, multi-byte UTF-8 size ordering, secret zeroization & drain-bounded dispatch (`rust/sidecar`):** Replaces `read_line(&mut String)` with a volatile-zeroizing `LineBuf` (`Vec<u8>`) + `take(max_remaining).read_until(b'\n', &mut line_buf.inner)`; checks `line_buf.len() > MAX_LINE_BYTES` before `std::str::from_utf8()` (guaranteeing `FRAME_TOO_LARGE` across multi-byte UTF-8 splits and `MALFORMED_JSON` on invalid in-bound UTF-8); makes `tokio::select!` with `shutdown.changed()` cancel-safe; adds `Drop` zeroization to `RpcRequest::auth_token` and `RequestEnvelope::auth_token`; and bounds in-flight `dispatch_frame_wire_held()` against `drain_deadline` via `tokio::time::timeout_at`.
- **Symlink/TOCTOU-safe Unix socket lock & fail-closed bind (`rust/sidecar/src/server.rs`):** Hardens `UnixSocketBindLock::acquire()` with `O_NOFOLLOW | O_CLOEXEC`, `is_file()`, `meta.uid() == geteuid()`, and fd-level `libc::fchmod(fd, 0o600)`; eliminates path-based `chmod(2)` TOCTOU in `bind_private_unix_socket()` by failing closed whenever `meta.uid() != geteuid()` or `(meta.mode() & 0o777) != 0o600` after `umask(0o177)`.
- **Scoped `EINTR` retries, `$timeoutDirty` ordering & unbuffered writes (`src/Sidecar/SidecarTransport.php`):** Wraps blocking `fwrite()`/`fgets()` in `exchange()` with scoped `set_error_handler()`/`finally` `EINTR` retry loops bounded by `$deadlineNs`, sets `$this->timeoutDirty = true` before `applyRemainingDeadlineTimeout()`, configures `@stream_set_write_buffer($stream, 0)` in `connect()`, and removes redundant per-RPC `@fflush($stream)`.
- **Octane sandbox isolation, consistent `authToken` normalization, trimmed `"default"` guard & canonicalized URLs:** Threads `?Application $app = null` from `SidecarModuleDefinition::resolve()` into `SidecarManager::connection()` and `BridgeManager::sidecar()`; normalizes/trims whitespace-only `authToken` consistently across `SidecarEndpointConfig`, `SidecarTransport`, and `RustBridgeServiceProvider`; rejects `trim($name) === 'default'` in `SidecarManager::register()`; passes canonicalized `parsed_url.as_str().to_owned()` to `client::request()` in `examples/laravel-http/rust/core/src/lib.rs`.
- **Performance wins (zero-DOM `handle_raw` & SWAR `json_text_len()`):**
  - Adds opt-in `SidecarModule::handle_raw` / `handle_raw_held` (`serde_json::value::RawValue`, defaulting to `handle_held` for full backwards compatibility) and implements zero-DOM `WireResponse` framing in `LaravelHttpModule` while preserving `ReplyHold` memory budgeting.
  - Optimizes `examples/laravel-http/rust/core/src/budget.rs::json_text_len()` with safe 8-byte SWAR printable-ASCII word scanning (`as_chunks::<8>()`).
- **Formal verification (`docs/formal/*.tla` & AnTT Polyglot):** Adds 3 focused coupled TLA+ models (`ClientConnectionPool.tla`, `UnixSocketBind.tla`, `SidecarFramingDrain.tla`, all at `MAX_STEPS = 12` / depth 13) alongside `SidecarPipeline.tla` (**41 safety invariants**, **38/38 buggy counterexamples** verified exit 12, **0 errors** across all 4 fixed specs) and **47 AnTT Polyglot proofs** (18 contracts including `bounded_frame_remaining_capacity`, `remainingCoalesceBytes`, and `coalescedWriteLength`, 29 arithmetic guards, 0 refused).

## [0.7.0] - 2026-12-28

### Security, Reliability & Performance (Zero-Trust Red-Team Hardening, Syscall/SIMD Perf & Coupled TLA+ Proofs)

- **Shutdown channel drop busy-spin fix & shared global drain deadline (`rust/sidecar/src/server.rs`, `connection.rs`):** Handles `Err(_)` from `shutdown.changed()` identically to shutdown (flushing `write_buf` under `drain_deadline`, clearing `pending_holds`, and breaking cleanly with zero 100% CPU spin on dropped `watch::Sender`), and broadcasts `watch::channel::<Option<tokio::time::Instant>>(None)` once on shutdown so post-RPC flushes share one global `GRACEFUL_DRAIN_TIMEOUT` deadline.
- **Bounded `--max-connections`, `--max-frame-response-bytes`, `BoundedFrameWriter` fallback & secret zeroization (`rust/sidecar`):** Defines `MAX_CONNECTIONS = 65_535`, validates `--max-connections` on CLI and clamps via AnTT-verified `effective_max_connections()` (eliminating `Semaphore::new()` panics); raises `MIN_MAX_RESPONSE_BYTES` floor to `512` via AnTT-verified `effective_max_response_bytes()`, routes `RESPONSE_TOO_LARGE` fallback frames (including empty-id safety fallback) through `BoundedFrameWriter`, adds `--max-frame-response-bytes` to `CommonOptions`; adds `CommonOptions::take_auth_guard(&mut self)` (moving secrets without cloning) + volatile-zeroizing `Drop` on `CommonOptions`, and rejects empty/whitespace-only tokens fail-closed in `AuthGuard`.
- **Unix socket advisory `flock()` + async liveness probe (`rust/sidecar/src/server.rs`):** Guards stale-socket check + unlink + bind with an advisory `flock(LOCK_EX | LOCK_NB)` on a sibling `<socket>.lock` file and probes existing sockets asynchronously via `tokio::net::UnixStream::connect` with a `250 ms` timeout.
- **Malformed URL credential redaction, typed SSRF DNS errors, IPv6 ranges & fail-fast CLI (`examples/laravel-http`):** Scans up to whitespace/control characters with `rfind('@')` whenever `Url::parse()` fails in `redact_url_credentials()` and `scrub_error_credentials()` so malformed URLs with `/`, `?`, or `#` in userinfo (`https://alice:p?secret@badhost/v1`) never leak credentials; clamps `max_batch_timeout_ms` to `1..=86_400_000` via AnTT-verified `clamp_max_batch_timeout_ms` + `Instant::checked_add` and validates CLI `--timeout-ms`/`--connect-timeout-ms` to `1..=MAX_ITEM_TIMEOUT_MS`; relies strictly on `err.is::<SsrfBlockedDnsError>()` (blocking URL-spoofed `SSRF_DNS_BLOCKED:` strings); adds RFC 9602 (`5f00::/16`), RFC 9780 (`100:0:0:1::/64`), and `fe00::/9` to `is_blocked_v6()`; fails fast on any invalid host pattern in `--allowed-hosts`.
- **Coupled per-connection `UNAUTHORIZED` tracking, finite positive bounds, accurate `$reused` & scoped `EINTR` handling (`SidecarTransport`, `PipelinedExchange`, `CircuitBreakerTransport`, `SidecarEndpointConfig`):** Promotes `$consecutiveUnauthorized` to per-connection state on `SidecarTransport` (reset on `disconnect()` or non-`UNAUTHORIZED` reply), disconnects immediately upon reaching `3` (never caching a server-closed socket), and classifies remaining pipelined batch calls as `abortedInBatch`; rejects `<= 0.0`, non-finite, and `> 86_400.0` timeouts/cooldowns (backed by AnTT-verified `PipelinedExchange::timeoutBudgetNs`), `maxBatchCalls < 1`, and `maxResponseBytes`/`maxBatchResponseBytes < 512`; adds configurable `maxBatchResponseBytes` (default `64 MiB`) + inner `fread()` `$deadlineNs` check in `PipelinedExchange`; wraps `stream_select()` in a scoped `set_error_handler()` (restored in `finally`) detecting `EINTR` via `[4]` / `EINTR` / `'Interrupted system call'` without clobbering `error_get_last()`; updates `connect(?bool &$reused)` so fresh sockets reopened after `feof()` or `fork()` never double-retry; unifies `CircuitBreakerTransport` CLOSED-state reset on `provesSidecarReachable()` across `call()` and `callMany()`.
- **Octane DI safety, dot-name sidecars, GD & `image-variants` bounds (`RustBridgeServiceProvider`, `SidecarManager`, `BridgeManager`, `examples/image-variants`, `examples/async-fanout`):** Guards shutdown resolution with `$app->isShared($abstract)` and includes `SidecarPipelineInterface::class`; fixes dot-name sidecar config lookup in `SidecarManager::resolveConfig()`; threads resolving `?Application $app` through `BridgeManager::module()`; wraps `ob_start()`/`ob_get_clean()` in `try/finally`, checks `imagepalettetotruecolor() === false`, and asserts `is_int($width)` in `ImageInputValidator::validateParameters()`; resets `THREAD_RESIZER` buffers when `needed_bytes > MAX_RETAINED_SCRATCH_BYTES`, uses `try_reserve` on `encode_webp_yuv` output, and clamps `max_source_pixels <= MAX_DIMENSION^2` via AnTT-verified `clamp_source_pixels_limit`; caches Linux `sysconf(_SC_PAGESIZE)` in `OnceLock<u64>` in `examples/async-fanout`.
- **Hot-path performance wins (syscalls, SIMD UTF-8 & libwebp threading):**
  - Tracks `$timeoutDirty` in `SidecarTransport::exchange()`, cutting common-path `setsockopt` syscalls from **6 → 0** while keeping slow/multi-chunk write+read deadlines strictly bounded.
  - Fuses 3 UTF-8 scans into 1 SIMD pass (`String::from_utf8` fast path + single-pass `utf8_lossy_metrics`) in `examples/laravel-http/rust/core`.
  - Disables nested `libwebp` `config.thread_level = 1` inside `VariantPool` helper worker threads (keeping it only on single-variant / calling thread's largest variant).
- **Formal verification (`docs/formal/SidecarPipeline.tla` & AnTT Polyglot):** Upgraded to 25 coupled non-tautological TLA+/TLC safety invariants (`fixed.cfg`: 234,771 states generated / 44,341 distinct states, depth 6, 0 errors; all 25 `buggy-*.cfg` counterexamples exit 12) and 35 AnTT Polyglot proofs (15 contracts, 20 overflow guards, 0 refused) across Rust and PHP.

## [0.6.0] - 2026-12-28

### Security, Reliability & Performance (Red-Team Hardening & Formal Proofs)

- **URL credential redaction bypass & RFC 3986 `sub-delims` scrubbing (`examples/laravel-http/rust/core`):** adds a fallback raw `://...@` authority stripper in `redact_url_credentials()` when `Url::parse` fails (e.g. `https://alice:secret@bad host/v1`), and prevents RFC 3986 `sub-delims` such as `)` or `'` inside `userinfo` (`https://alice:my)pw@api.example.com/`) from prematurely ending authority scanning in `scrub_error_credentials()`.
- **Bounded 64 KiB monotonic writes & timeout classification (`SidecarTransport`):** writes frames in bounded 64 KiB slices (eliminating `O(N^2)` partial-write `substr()` copies) via AnTT-verified `effectiveWriteChunkSize`, tightens `stream_set_timeout()` to remaining `$deadlineNs` before partial writes and before the first `fgets()`, and inspects `stream_get_meta_data($stream)['timed_out']` on write failure to throw `SidecarTransportException::timeout()` directly (never misclassified as `protocolError` and never retried).
- **Pipelined batch client rejection isolation (`SidecarTransport`, `PipelinedExchange`, `SidecarTransportException`, `CircuitBreakerTransport`):** adds `INVALID_REQUEST_ID` to `REQUEST_REJECTION_CODES` and introduces `SidecarTransportException::abortedInBatch()` (`transport_failure => false`) for downstream batch calls aborted after a caller-induced request rejection or 3× `UNAUTHORIZED` disconnect, ensuring `CircuitBreakerTransport::callMany()` never trips on a healthy sidecar.
- **POSIX `fork()` PID guard on persistent PHP sockets (`SidecarTransport`):** tracks `$streamOwnerPid`; `connect()` drops any inherited parent FD via `disconnect()` and opens a fresh socket whenever the OS PID changes.
- **Pipelined `fread() === false` busy-spin fix, `EINTR` retry, `maxBatchCalls` & streaming frame writes (`PipelinedExchange`, `SidecarTransport`, `SidecarEndpointConfig`):** breaks immediately with `'closed'` on `fread() === false` even when `feof()` stays false, retries `stream_select()` on `EINTR` within `$deadlineNs`, enforces configurable `maxBatchCalls` (default `256`), and streams writes directly from `$frames[$frameIdx]` (bounded 64 KiB coalescing, eliminating `implode()` peak memory doubling).
- **Sidecar server, connection & auth hardening (`rust/sidecar`):**
  - Logs a warning and awaits `std::future::pending()` if `SIGTERM`/`SIGINT` signal registration fails instead of exiting immediately on startup.
  - Clamps response write timeouts via AnTT-verified `effective_write_timeout_ms` against remaining `pre_auth_deadline` and `drain_deadline`.
  - Aborts incomplete partial lines immediately on watch shutdown (finishing only in-flight RPCs).
  - Enforces server-side `max_response_bytes` (default `16 MiB`) via `BoundedFrameWriter` before allocating oversized JSON replies.
  - Pre-resolves TCP bind addresses via `tokio::net::lookup_host` and validates loopback **before** invoking `TcpListener::bind()`.
  - Verifies Unix socket file type and `(st_dev, st_ino)` before `set_permissions(0o600)` and hardens `clear_stale_socket()` against concurrent-restart TOCTOU races.
  - Makes `constant_time_eq` branchless and volatile-zeroizes `AuthGuard::expected` on `Drop`.
- **`VariantPool` cancel/drain, bounded channel, `try_reserve_exact`, dimension clamping & GD post-decode limits (`examples/image-variants`):** adds `Arc<AtomicBool>` cancel flag + RAII `PendingDrainGuard` (zero orphaned `Arc<DecodedPixels>` helper tasks on error), bounds the pool with `mpsc::sync_channel(HELPER_WORKERS * 2)` (`TrySendError::Full` inline fallback + `POOL_STATE` eviction on `Disconnected`), guards `scratch.resize()` with `try_reserve_exact()`, clamps `max_source_width`/`max_source_height <= MAX_DIMENSION` via AnTT-verified `clamp_dimension_limit` in Rust FFI and `ImageInputValidator` (`<= 0` rejected), and re-checks decoded `imagesx()`/`imagesy()` post-decode in `GdImageVariantGenerator`.
- **Octane, DI, finite floats, RFC IPv4/IPv6 SSRF & `async-fanout` fairness:** binds `SidecarPipelineInterface::class`; flushes `$event->sandbox` and `$this->app` on Octane `RequestTerminated`, `TaskTerminated`, and `TickTerminated`; disconnects custom `SidecarTransportInterface` on `WorkerStopping`; keeps `SidecarManager::disconnectAll()` preserving circuit breaker state; rejects non-finite floats (`NAN`/`INF`/`-INF`); blocks RFC 6666/5180/4843/7343/2928/9637 IPv6 and RFC 7526 `192.88.99.0/24` IPv4 ranges; validates `HeaderName`/`HeaderValue` and blocks `Host` override when `allowed_hosts` is set; validates CR/LF/NUL on PHP `HttpBatchRequest`; enforces `remaining.is_zero()`, `saturating_add`, `max_response_headers_bytes`, and `clamp_batch_deadline_ms` batch deadlines; adds periodic `yield_now()`, RAII `AbortOnDrop` sampler guard, and pre-permit `delay_ms` validation in `async-fanout`.
- **Formal verification (`docs/formal/SidecarPipeline.tla` & AnTT Polyglot):** 18 non-tautological TLA+/TLC safety invariants (`fixed.cfg`: 82,619 states generated / 15,620 distinct states, 0 errors; all 18 `buggy-*.cfg` counterexamples exit 12) and 24/24 AnTT Polyglot proofs across Rust and PHP.

## [0.5.0] - 2026-12-28

### Security, Reliability & Performance (Zero-Trust Red-Team Audit)

- **Fork-safe, panic-isolated `VariantPool` (`examples/image-variants/rust/core`):** pre-validates all target widths, heights, and pixel limits before task dispatch; wraps worker execution in `std::panic::catch_unwind`; keys the pool on `std::process::id()` so POSIX `fork()` (PHP-FPM / Horizon) initializes fresh child workers cleanly, with inline sequential fallback if thread spawn fails.
- **Persistent socket timeout reset (`SidecarTransport`):** resets `stream_set_timeout()` to full `readTimeoutSeconds` at the start of `exchange()` and restores in `finally` whenever multi-chunk deadline clamping shortened it.
- **Bounded pipelined writes, EOF busy-spin guard & exact frame limit (`PipelinedExchange`):** writes in 64 KiB slices (eliminating `O(N^2)` large-batch copies), breaks write loops on `false` or peer EOF / 3 zero-byte writes, and fixes the `maxResponseBytes` off-by-one check (`($newline - $lineStart + 1) > $limit`).
- **CircuitBreaker local-validation isolation & monotonic clock (`CircuitBreakerTransport`, `SidecarTransportException`):** distinguishes local pre-send validation errors (`isLocalRequestError()`) from remote RPC errors (`provesSidecarReachable()`) so local `invalidRequest()` never closes a half-open circuit; switches default clock to monotonic `hrtime(true) / 1e9`.
- **Upscaling memory-bomb & tall-variant parity (`examples/image-variants` Rust + PHP GD):** enforces `target_width * target_height <= max_source_pixels` and `MAX_DIMENSION` (`16,383`) height bounds in both Rust and PHP GD before allocating buffers/canvases.
- **Secret redaction & credential scrubbing (`rust/sidecar`, `examples/laravel-http`):** manual `fmt::Debug` on `RpcRequest` redacting `auth_token` as `[REDACTED]`; scrubs `user:pass@` credentials from `HttpBatchItemResponse.error_message`.
- **HTTP deadline, lossy UTF-8 & header budgeting + fail-closed `--allowed-hosts` (`examples/laravel-http`):** applies clamped `deadline` to `pending.timeout(deadline)` and `tokio::time::timeout(deadline, pending.stream())`; computes UTF-8 lossy length and JSON copy size zero-copy via `utf8_chunks()` before allocating `String::from_utf8_lossy`; budgets response header bytes and extracts headers after body validation; exits `2` when `--allowed-hosts` parses to zero valid host patterns.
- **Graceful watch-signal shutdown & inode-verified Unix socket guard (`rust/sidecar`):** broadcasts `tokio::sync::watch` shutdown to wake idle persistent sockets immediately while in-flight RPCs finish; verifies `(st_dev, st_ino)` in `SocketFileGuard::drop` before unlinking.
- **Laravel Octane lifecycle & transport cleanup (`SidecarManager`, `BridgeManager`, `RustBridgeServiceProvider`):** disconnects overwritten transports in `SidecarManager::register()`; adds `disconnectAll()`, `flushResolvedModules()`, `disconnectSidecars()`, and string-named Octane `RequestTerminated` / `WorkerStopping` listeners.
- **Auth/blank-line hardening, 4 MiB client frame cap & FFI/job pre-checks:** stops resetting `consecutive_blank_lines` on `UNAUTHORIZED` and enforces a `5s` pre-auth deadline; enforces 4 MiB request frame cap client-side in `SidecarTransport::encodeFrame()`; checks `widths.len() <= limits.max_variants` before `Vec::with_capacity` in `ext-php-rs`; re-validates relative paths (rejecting leading `/`) and checks `$storage->size()` against `maxInputBytes` before `$storage->get()` in `GenerateScreenshotVariantsJob`.
- **Non-tautological TLA+ / TLC verification (`docs/formal/SidecarPipeline.tla`):** 12 real state-machine safety invariants verified with TLC (`fixed.cfg`: 7,879 states / 1,633 distinct, 0 errors; all 12 `buggy-*.cfg` counterexamples exit 12) plus 16/16 AnTT Polyglot proofs.

## [Unreleased]

### Fixed

- **Named sidecar connections honour `max_response_bytes`:** `SidecarEndpointConfig` has a new `maxResponseBytes` field (array key `max_response_bytes`, default 16 MiB), and `SidecarManager` passes it to `SidecarTransport`. Before, a named sidecar always used the 16 MiB default.
- **Sidecar server (`rust/sidecar`):** the accept loop installs its `SIGINT`/`SIGTERM` listener once. Before, it made a new listener on each loop pass, so a signal that arrived between two passes could be lost.

### Changed

- **Sidecar server connections** read and write through one `BufReader` in place of `tokio::io::split`, which added a lock to each read and write. A connection runs its requests one after another, so it needs no split.
- **`BridgeManager::module()`** reuses one immutable `BridgeContext` in place of a new one on each call.
- **`ext-php-rs` 0.16.5 to 0.17.1** for the image-variants example extension. Its two breaking changes are for `#[php_class]` types; the extension exports only functions, so its code did not change. PHP 8.2 to 8.6 stays supported. `laravel-rust` stays at `=0.1.4`: its 0.2.0 release pins the pre-release `multer` 4.0.0-rc.1.
- **Development packages:** `pestphp/pest` v4.7.8 to v5.3.7 and `phpunit/phpunit` 12.5.33 to 13.4.7. PHPUnit stays below 13.5: Pest 5.3.7 and `orchestra/testbench-core` 11.6.2 do not allow it yet. The `require-dev` constraints keep Pest 3/4 and PHPUnit 11/12 for PHP 8.2 and 8.3.
- **Website (`docs/index.html`):** a new design. The first screen has the install command, two buttons and the package facts as chips. The parts now come in this order: how it works, transport choice, examples, benchmarks, compatibility, downloads, docs. The architecture diagram is HTML, so it reads on a phone without horizontal scroll. A Menu button opens the navigation on narrow screens. The tables stack on narrow screens. The styles moved to `docs/assets/site.css`. In the dark theme, the primary button text now has WCAG AA contrast. All facts, numbers, code samples and links stay the same.
- **README:** the sections follow the website order, so the example, the architecture and the transport choice come before the reference tables. The CI and Release Binaries badges are replaced by a Latest Release badge, because those workflows are disabled and their badges no longer change. `docs/README.md` follows the same order.

### Added

- **Pipelined sidecar calls (`SidecarPipelineInterface::callMany()`):** `SidecarTransport` and `CircuitBreakerTransport` write many request frames on one connection and read the replies after them, in one non-blocking `stream_select()` loop (`src/Sidecar/PipelinedExchange.php`), so large requests and replies cannot deadlock. Each call gets its own `SidecarReply` (`src/Data/SidecarReply.php`); `callMany()` throws only before it sends a frame. For 1000 `system.health` calls the time per call fell from `40.6 µs` to `10.6 µs` on TCP and from `19.0 µs` to `5.8 µs` on a Unix socket ([docs/benchmarks.md §5](docs/benchmarks.md#5-sidecar-pipelining-call-vs-callmany), `benchmarks/run_sidecar_pipeline_bench.php`). The protocol now states that a server answers the frames of one connection in order.
- **`benchmarks/run_sidecar_rtt_bench.php`:** measures the sidecar round trip on TCP loopback and on a Unix socket. On macOS `arm64` the Unix socket cut the mean round trip by 48% (`23.0 µs` to `11.9 µs`) and the sidecar CPU per call by 31% ([docs/benchmarks.md §4](docs/benchmarks.md#4-sidecar-round-trip-tcp-loopback-vs-unix-domain-socket)).
- **Docs:** when to use `unix://`, and `TOKIO_WORKER_THREADS` for fewer sidecar threads on a small host.

## [0.3.4] - 2026-12-03

### Security & Reliability

- **PHP sidecar client (`src/Sidecar/SidecarTransport.php`, PR #22):**
  - Close the persistent socket before every protocol error (wrong response id, bad JSON, missing `result`), so a late answer can never be read as the answer to the next request.
  - Read each response line in 64 KiB chunks: the line must end in `\n` and may not pass `rust_bridge.sidecar.max_response_bytes` (env `RUST_BRIDGE_SIDECAR_MAX_RESPONSE_BYTES`, default 16 MiB).
  - A payload that `json_encode` refuses (new `SidecarTransportException::invalidRequest`) and the sidecar's own `MALFORMED_JSON` / `FRAME_TOO_LARGE` replies are request errors, not transport failures, so they no longer open the circuit breaker.
  - Mark the auth token parameter `#[\SensitiveParameter]`.
- **Image variants example (`examples/image-variants`, PR #21):**
  - Check the decoder buffer plus the 8-bit conversion buffer against the allocation limit before decoding (`DynamicImage::from_decoder` does not apply `max_alloc` itself).
  - `MAX_DIMENSION` is now `16383` (libwebp `WEBP_MAX_DIMENSION`) in Rust and PHP; a variant taller than that is refused before any scratch buffer grows.
  - Shrink the per-thread scratch buffer on every exit through an RAII guard, also after a resize or encode error.

### Changed

- **Rust example dependencies (PR #23):** `libwebp-sys` `0.9.6` → `0.14.5` and the newest compatible patch versions in `Cargo.lock`. `laravel-rust` stays pinned at `=0.1.4`.

### Removed

- **Full Laravel example application (`examples/laravel-app`, PR #24):** removed with its CI steps, `.gitignore` lines and documentation links. The package and the three standalone examples (`image-variants`, `laravel-http`, `async-fanout`) stay.

## [0.3.3] - 2026-12-03

### Security & Reliability

- **Hardened Tokio sidecar server (`rust/sidecar/src/server.rs`):**
  - Close connections immediately after returning `MALFORMED_JSON`, preventing cross-protocol HTTP requests from smuggling an RPC frame on a later line or resetting consecutive auth-failure counters.
  - Cap consecutive blank lines per connection at 16 so idle clients cannot hold connection slots indefinitely.
  - Log and back off `100 ms` on transient `accept()` errors (such as `EMFILE`) instead of terminating the listener loop.
  - Clean up stale Unix domain socket files on startup (only when no listener answers) and remove the socket file on every exit path via an RAII guard.
  - Emit a stderr warning when binding a TCP listener without an authentication token.

### Changed

- **Cleaner public repository tree (`.gitignore`):**
  - Untracked internal snapshot files under `docs/context/` and ignored `docs/context/` in `.gitignore`.

## [0.3.2] - 2026-12-03

### Added

- **Cross-platform GitHub Actions CI & Prebuilt Release Binaries (`.github/workflows/ci.yml`, `.github/workflows/release-binaries.yml`):**
  - Added automated CI running package tests across PHP `8.2`, `8.3`, `8.4`, and `8.5`, Rust builds and unit tests across Linux `x86_64`, macOS `arm64`, and Windows `x86_64`, plus a full Laravel integration job compiling and smoke-testing `ext-php-rs` and Tokio sidecars.
  - Added a tag-triggered Release Binaries workflow publishing prebuilt native extensions (`.so` for Linux `x86_64`/`arm64`, `.dylib` for macOS `arm64`/`x86_64`, `.dll` for Windows `x86_64` across PHP `8.2`–`8.5`) and prebuilt Tokio sidecar binaries with `SHA256SUMS.txt` directly to GitHub Releases.
- **Top-of-README Quick Install, System Requirements & Prebuilt Downloads (`README.md`, `docs/index.html`, `docs/building-the-extension.md`):**
  - Moved `composer require olgunozoktas/laravel-rust-bridge`, system requirements (runtime vs build-from-source), and prebuilt binary download instructions to the top of the README and GitHub Pages site.
- **Windows Cross-Platform RSS Telemetry & Test (`examples/async-fanout/rust/core/`):**
  - Implemented native Windows live RSS measurement (`K32GetProcessMemoryInfo` via `kernel32`) in `current_rss_bytes()`, scoped `libc` dependencies to `[target.'cfg(unix)'.dependencies]`, added `#[cfg(unix)]` on Unix socket imports in `rust/sidecar/src/server.rs`, and added `examples/async-fanout/rust/core/tests/rss_telemetry.rs`.

## [0.3.1] - 2026-12-03

### Fixed

- **Idempotent-only sidecar reconnect retries (`SidecarTransport`):**
  - Updated `SidecarTransportInterface::call(string $module, string $action, array $payload = [], bool $idempotent = false)` so automatic retry after a reused persistent socket closes mid-flight is opt-in (`$idempotent = false` by default). Non-idempotent write operations now fail fast instead of risking duplicate execution if the sidecar already completed the first request.
  - Updated `CircuitBreakerTransport` to forward `$idempotent`, marked read-only health checks (`system.health`) and simulated fan-out jobs as `idempotent: true`, and updated `LaravelRustHttpClient::sendBatch()` to retry only when every request in the batch uses `GET`, `HEAD`, or `OPTIONS`.
  - Added deterministic mid-flight disconnect tests (`tests/Support/drop_after_first_sidecar.php` and `tests/Feature/SecurityAndDesignPatternsTest.php`).

### Added

- **GitHub Pages documentation site:**
  - Added a zero-dependency static landing page (`docs/index.html`, `docs/.nojekyll`, `docs/assets/logos/*.svg`) published directly from `main /docs` with light/dark mode, accessible code-copy buttons, interactive `ext-php-rs` vs Tokio sidecar tabs, architecture diagram, benchmark breakdown, PHP 8.2–8.6 compatibility matrix, and `/docs` links.
- **Project branding and author ecosystem:**
  - Added the custom Laravel Rust Bridge SVG icon (`assets/logos/laravel-rust-bridge.svg`) in `README.md` and `docs/index.html`.
  - Added the author's other apps (`Main App`, `FindUtils`, `Emoji Favicons`, `DataVisitors`) with SVG logos (`assets/logos/*.svg`) in `README.md` and `docs/index.html`.

### Changed

- **Transparent paired PHP GD benchmark baselines:**
  - Clarified WebP benchmark tables in `README.md`, `docs/ext-php-rs-vs-sidecar.md`, and `docs/index.html` by showing both paired PHP GD baselines separately: Run A (`131.205 ms` GD → `57.793 ms` at `effort = 4`, `2.27x`) and Run B (`146.227 ms` GD → `35.512 ms` at `effort = 2`, `4.12x` vs paired Run B GD and `3.70x` vs Run A GD).

## [0.3.0] - 2026-12-03

### Added

- **Multi-PHP (`8.2–8.6`) and Multi-Laravel (`11 / 12 / 13`) support:**
  - Broadened `composer.json` to `php ^8.2` and `illuminate/contracts` / `illuminate/support` `^11.0|^12.0|^13.0` (matching `ext-php-rs 0.16.5` `ZEND_MODULE_API` support from PHP `8.2` through `8.6`, while Tokio sidecars work across all PHP versions without recompilation).
  - Removed PHP 8.3-only typed class constants from `examples/` so all package and example PHP code runs on PHP `8.2+`.
  - Added `PHP` and `PHP_CONFIG` `cargo::rerun-if-env-changed` triggers to `examples/image-variants/rust/ext/build.rs`.
  - Added active `PHP runtime` reporting to `php artisan rust-bridge:status`.
- **Documentation Hub, Mermaid Diagrams, and Bundled Agent Skill:**
  - Added `docs/README.md` (documentation hub) and `docs/ext-php-rs-vs-sidecar.md` (in-depth comparison of native `ext-php-rs` extensions vs Tokio sidecar modules with architecture, decision tree, sequence, and pipeline Mermaid diagrams).
  - Added Mermaid diagrams across `README.md`, `docs/architecture-and-security.md`, and `examples/*/README.md`.
  - Bundled the project-specific extension builder skill at `.claude/skills/laravel-rust-bridge/` (`SKILL.md`, `references/ext-php-rs-optimization.md`, `references/sidecar-optimization.md`).

### Changed

- Moved `example-app/` into `examples/laravel-app/` (`examples/laravel-app/README.md`) so the repository root holds only the pure bridge core.
- Rewrote `README.md` for faster comprehension with an upfront `ext-php-rs` vs Tokio sidecar comparison, PHP/Laravel compatibility matrix, examples showcase, and `/docs` index.

## [0.2.0] - 2026-12-02

### Changed (Breaking)

- **Separated pure bridge core from reference Rust extensions:**
  - `src/` and `config/rust_bridge.php` now contain only the Laravel ↔ Rust bridge core (`BridgeManager`, `RustBridgeServiceProvider`, `RustBridge`, `RustBridgeStatusCommand`, `RustModuleDefinition`, `NativeModuleDefinition`, `SidecarModuleDefinition`, `BridgeContext`, `NativeExtensionSpec`, `NativeExtensionDetector`, `NativeExtensionRegistry`, `SidecarManager`, `SidecarEndpointConfig`, `SidecarTransport`, `CircuitBreakerTransport`).
  - Moved the three reference modules out of `src/` and `rust/` into standalone extensions under `examples/`:
    - `examples/image-variants/` (`Olgun\RustBridge\Examples\ImageVariants\*`, native PHP extension `laravel_rust_image_variants`, crate `laravel-rust-image-variants-ext`).
    - `examples/laravel-http/` (`Olgun\RustBridge\Examples\LaravelHttp\*`, standalone sidecar binary `laravel-rust-http-sidecar`, powered by pinned `laravel-rust = "=0.1.4"`).
    - `examples/async-fanout/` (`Olgun\RustBridge\Examples\AsyncFanout\*`, standalone sidecar binary `laravel-rust-async-fanout-sidecar`).
  - Turned `rust/sidecar/` (`laravel_rust_bridge_sidecar`) into a pure reusable Tokio RPC server library crate with zero domain crate dependencies.
  - Slimmed root `composer.json` runtime dependencies to `php ^8.4`, `ext-json`, `illuminate/contracts ^13.0`, and `illuminate/support ^13.0` (moved `ext-gd` and `illuminate/queue` to `require-dev`/`suggest`).

### Added

- **SOLID third-party plugin SDK (no fork required):**
  - Open/Closed `RustModuleDefinition` contract, `NativeModuleDefinition`, `SidecarModuleDefinition`, `BridgeContext` mediator, `NativeExtensionRegistry`, `NativeExtensionSpec`, `SidecarManager`, and `SidecarEndpointConfig` with `[REDACTED]` secret redaction.
  - `RustBridge::registerModule()`, `registerNativeModule()`, `registerSidecarModule()`, `registerSidecar()`, `overrideDetector()`, `module()`, `hasModule()`, `registeredModules()`, `detector()`, and `sidecar()`.
  - Multi-sidecar diagnostics and live module reporting in `php artisan rust-bridge:status`.
  - Documentation guides: `docs/building-a-third-party-package.md`, `docs/protocol-v1.md`, per-example READMEs under `examples/*/README.md`, and project `AGENTS.md`.

### Security

- Cleared placeholder `base64:` `APP_KEY` values from `example-app/.env.example` and `example-app/config/app.php` with a regression test.

## [0.1.0] - 2026-12-02

### Added

- **First-party Laravel Rust HTTP integration (`ConcurrentHttpClient`):**
  - Pinned `laravel-rust = "=0.1.4"` (`default-features = false`, re-exporting `laravel-rust-client = "=0.1.4"`).
  - Long-lived Tokio sidecar daemon (`laravel-rust-bridge-sidecar`) with dynamic `SidecarModule` plugin registry (`laravel-http`, `async-fanout`) and NDJSON framing over TCP or Unix sockets.
  - Typed PHP contracts and value objects (`HttpBatchRequest`, `HttpBatchResponse`, `HttpBatchResult`) over `SidecarTransportInterface`.
- **Native PHP 8.4 performance integration (`ImageVariantGenerator`):**
  - Pure Rust single-decode WebP variant core (`bridge-image-variants`) generating `[768, 960, 1536]` lossy WebP variants in one call using single-pass zero-copy decoding (`image 0.25.10`), `fast_image_resize 6.2.0` with reusable thread-local `Resizer` and `THREAD_SCRATCH` buffers, direct `libwebp-sys 0.9.6` YUV420 import (`use_argb = 0`, adaptive `thread_level`, zero-copy `vec_webp_writer`), and a persistent bounded 2-worker pool.
  - Thin `ext-php-rs 0.16.5` PHP 8.4 extension (`laravel_rust_bridge`) with `catch_unwind` FFI panic guards, ABI version checking, custom security limit forwarding, and configurable WebP `effort` (`0..=6`).
  - Pure PHP GD fallback (`GdImageVariantGenerator`) with identical output dimensions and comparable quality settings.
- **Massive async fan-out module (`ConcurrentTaskRunner`):**
  - `bridge-async-fanout` supporting up to 250,000 concurrent Tokio async wait jobs with live RSS and CPU reporting.
- **Laravel 13 developer experience:**
  - Composer auto-discovered `RustBridgeServiceProvider`, `BridgeManager`, `RustBridge` facade, `NativeFallbackTriggered` event, `GenerateScreenshotVariantsJob` (Horizon-compatible), and `php artisan rust-bridge:status`.
  - Optional `CircuitBreakerTransport` decorator for fail-fast sidecar resilience.
- **Security controls:**
  - Header-first image decompression-bomb limits (`ImageLimits`, `ImageInputValidator`) enforcing max input bytes, dimensions, megapixels, and variant counts before decoding across both PHP and Rust backends.
  - Outbound HTTP `OutboundHttpPolicy` and `SafeDnsResolver` (`reqwest::dns::Resolve`) enforcing `http`/`https` schemes, header CR/LF/NUL rejection, zero-TOCTOU anti-DNS-rebinding SSRF blocking (`--block-private-networks`), host allowlisting (`--allowed-hosts`), disabled redirects under SSRF policy, URL credential redaction, and request/response body caps.
  - Constant-time shared-secret sidecar authentication (`--auth-token-env`) with per-connection brute-force cutoff, fail-closed non-loopback TCP bind guard, `Debug`/`__debugInfo()` secret redaction, strict bounded frame allocation, reusable I/O buffers, connection semaphore, idle timeout, atomic `0600` Unix socket creation, and job path-traversal protection.
- **Verification, example app, benchmarks, and docs:**
  - Real Laravel 13 example application (`example-app/`), three-tier WebP benchmark (`benchmarks/run_all.php`), PHP vs Rust 100k concurrency and HTTP benchmark (`benchmarks/run_concurrency_bench.php`), ADR 0001, build guide (Linux + macOS), third-crate guide, ecosystem audit, and architecture/security documentation.
