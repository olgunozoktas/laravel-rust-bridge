# PHP pipelined sidecar calls: SidecarPipelineInterface::callMany()

Date: 2026-12-06 03:23 +0200. Agent: claude.

- **What changed:** `SidecarTransport` and `CircuitBreakerTransport` implement the new
  `Olgun\RustBridge\Contracts\SidecarPipelineInterface` (it extends `SidecarTransportInterface`). `callMany(list<SidecarCall>,
  bool $idempotent = false)` writes all request frames on one connection and reads the replies in the same order. It returns
  one `SidecarReply` per call. `src/Sidecar/PipelinedExchange.php` writes and reads in one non-blocking `stream_select()` loop,
  so large requests and large replies cannot deadlock. A line over `max_response_bytes` fails its call. After a transport
  failure, each later call gets a failed reply ("No reply: …"). `CircuitBreakerTransport::callMany()` counts one batch as one
  attempt, and runs the calls one by one when its inner transport cannot pipeline. `docs/protocol-v1.md` now states that a
  server answers the frames of one connection in order.
- **The command:** `php benchmarks/run_sidecar_pipeline_bench.php --batch=1000 --rounds=20` measures `call()` against
  `callMany()`. Tests: `php -d extension=./target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest
  tests/Feature/SidecarPipelineTest.php tests/Feature/PipelinedExchangeLimitsTest.php
  tests/Feature/CircuitBreakerPipelineTest.php`.
- **When to run it:** run the benchmark after a change to `SidecarTransport`, `PipelinedExchange` or the sidecar connection
  loop (`rust/sidecar/src/server/connection.rs`). Run the tests after a change to these files or to
  `tests/Support/scripted_sidecar.php`.
- **What it must never do:** `callMany()` must never repeat a batch that is not idempotent, and must never throw after it
  sent a frame: each later outcome goes into that call's `SidecarReply`. A sidecar server must never answer the frames of
  one connection out of order. Never change `PipelinedExchange` to a blocking "write all, then read all": it deadlocks
  when the replies fill the socket buffers. Never let it keep a line after the last expected reply: its memory must stay
  under `count($frames) * (max_response_bytes + 1)` plus one 64 KiB chunk, whatever the sidecar sends.
