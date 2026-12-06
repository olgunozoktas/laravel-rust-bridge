# ImageLimits to_codec_limits takes self by value

Date: 2026-12-06 02:12 +0200. Agent: claude.

- **What changed:** `ImageLimits::to_codec_limits` in `examples/image-variants/rust/core/src/limits.rs` takes `self`
  in place of `&self`. `ImageLimits` is `Copy`, and Clippy 1.99 (`wrong_self_convention`) refused the old form.
  The behaviour does not change.
- **The command:** `cargo clippy -p bridge-image-variants --all-targets -- -D warnings`
- **When to run it:** before a commit that touches the image-variants core.
- **What it must never do:** change the codec limits that the method returns.
