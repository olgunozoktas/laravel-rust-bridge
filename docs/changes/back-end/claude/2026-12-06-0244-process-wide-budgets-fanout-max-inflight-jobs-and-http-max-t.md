# Process-wide budgets: fanout --max-inflight-jobs and HTTP --max-total-response-bytes with a ReplyHold until the reply is written

Date: 2026-12-06 02:44 +0200. Agent: claude.

- **What changed:**
  - The async-fanout sidecar has one job budget for the whole process (a Tokio semaphore that all connections
    share). A call takes one permit for each job before it starts. A call that does not fit now fails at once with
    `BUSY`. A call larger than the whole budget fails with `INVALID_INPUT`. The new option `--max-inflight-jobs`
    sets the budget (default `500000`, range 1 to 10,000,000). `system.health` shows it as `max_inflight_jobs`.
  - The laravel-http bridge has one response byte budget for the whole process
    (`OutboundHttpPolicy::max_total_response_bytes`, default 256 MiB; option `--max-total-response-bytes`). All
    clones of a `LaravelHttpBridge` share it. A body that does not fit fails with `response_budget_exceeded`, and the
    read stops. A kept body also reserves its reply copies (the JSON value and the exact JSON text length) before
    they exist, so a kept plain-text body counts about 3 times its size. New API: `LaravelHttpBridge::send_batch_held` and `response_bytes_in_use`, `ResponseHold`.
  - The sidecar runtime has a new default trait method `SidecarModule::handle_held` and a type `ReplyHold`. The
    connection drops the hold after it has written the reply. The laravel-http module uses it, so the batch's bodies
    stay in the budget until the reply frame is written. Modules with only `handle` need no change.
  - A valid UTF-8 response body now becomes a `String` without a copy.
- **The command:**
  - `./target/release/laravel-rust-async-fanout-sidecar --listen unix:///path.sock --max-inflight-jobs 200000`
  - `./target/release/laravel-rust-http-sidecar --listen unix:///path.sock --max-total-response-bytes 134217728`
- **When to run it:** Set a lower budget when the sidecar has less memory than the default needs: about 350 bytes
  for each fanout job with one worker thread. Measured peak RSS of the HTTP sidecar was about 2.2 to 2.5 times
  the HTTP byte budget (564 to 651 MB at 256 MiB).
- **What it must never do:** The budgets must never be per connection again: a new limit that bounds memory must be
  shared by all connections. A module must never drop its `ReplyHold` resource before the server has written the
  reply. The HTTP budget must never count only the raw bytes: each copy that the reply makes needs bytes in it. The fanout budget must never queue a call: a call that does not fit fails at once.
