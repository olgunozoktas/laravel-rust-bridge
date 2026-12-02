# 2026-12-03 — Move `examples/laravel-app`, Add `/docs` Comparison & Bundled Extension Skill

## Summary
- Moved `example-app/` to `examples/laravel-app/` so the repository root holds only pure bridge core files while `examples/` holds all three standalone extensions and the Laravel 13 demo app.
- Added `docs/README.md` (documentation hub) and `docs/ext-php-rs-vs-sidecar.md` (detailed comparison of `ext-php-rs` native extensions vs Tokio sidecar modules, decision tree, workload catalog, measured benchmarks, side-by-side code, and pitfalls).
- Created the bundled project skill `.claude/skills/laravel-rust-bridge/` (`SKILL.md` + `references/ext-php-rs-optimization.md` + `references/sidecar-optimization.md`) following Anthropic's `skill-creator` (`57af10745cd7`) and ASD-STE100 guidelines.
- Rewrote `README.md` for faster comprehension with a clear `ext-php-rs` vs Tokio sidecar overview, copyable examples, repository layout, skill guide, and `/docs` index.
- Updated `AGENTS.md` reference links and `examples/laravel-app` paths.
