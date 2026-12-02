# Keep the explainer video source and music local only: untrack docs/videos and ignore it

Date: 2026-12-03 02:28 +0300. Agent: claude.

- **What changed:** the owner chose to keep the explainer video source and its music out of the public repository (2026-12-03). `docs/videos/` is no longer tracked and is in `.gitignore`. The files stay on the owner's computer in `docs/videos/explainer/` (ignored) and in `~/Movies/Laravel Rust Bridge/source/explainer/`.
- **The command:** none; render the video locally with `docs/videos/explainer/render.sh <out.mp4>` from the ignored copy.
- **When to run it:** when the owner asks for a new render or a new music track.
- **What it must never do:** never commit `docs/videos/` again or force-add it (`git add -f`) unless the owner asks.
