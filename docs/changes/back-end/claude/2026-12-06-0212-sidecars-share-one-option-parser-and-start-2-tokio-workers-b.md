# Sidecars share one option parser and start 2 Tokio workers by default

Date: 2026-12-06 02:12 +0200. Agent: claude.

- **What changed:** `rust/sidecar/src/cli.rs` holds `CommonOptions`: the options that both sidecar binaries share
  (`--listen`, `--auth-token-env`, `--allow-unauthenticated-network`, `--max-connections`, `--idle-timeout-ms`, and
  the new `--worker-threads`). Each binary has a `parse_args(args, env)` that takes the arguments and an environment
  reader as parameters, so tests call it without a process. `--help` returns a value in place of `process::exit`.
  The binaries build the Tokio runtime with `CommonOptions::build_runtime`: 2 worker threads by default,
  `TOKIO_WORKER_THREADS` when the flag is not given, 1 to 1024. The health `security` block shows `worker_threads`.
  Measured on a 14-core Mac (2026-12-06): idle threads 15 to 3, idle RSS 2.66 to 2.08 MB (async-fanout) and
  8.42 to 7.79 MB (http); 100,000 fan-out jobs used 127 to 175 ms sidecar CPU in place of 706 to 736 ms, at the
  same wall time.
- **The command:** `laravel-rust-http-sidecar --worker-threads <N>` or `laravel-rust-async-fanout-sidecar --worker-threads <N>`;
  `--help` lists every option.
- **When to run it:** raise `--worker-threads` only when one sidecar does CPU-heavy work for many parallel PHP workers.
- **What it must never do:** accept 0 or more than 1024 workers, or print the auth token (`Debug` shows
  `[REDACTED]`).
