# Add a 56-second explainer video source (HTML/CSS timeline, WebKit renderer, chunk joiner) and two original synthesized music tracks under docs/videos/explainer

Date: 2026-12-03 02:14 +0300. Agent: claude.

- **What changed:** `docs/videos/explainer/` holds the source of a 56-second 1920x1080 explainer video: `index.html`, `explainer.css` and `timeline.js` (one CSS animation timeline), `render.swift` and `join.swift` (a WebKit frame renderer and a passthrough chunk joiner), `render.sh` (a parallel chunked render), and two original synthesized music tracks: `music.swift` (A minor, drums) and `music-smooth.swift` (the chosen smooth launch track).
- **The command:** `docs/videos/explainer/render.sh ~/Movies/laravel-rust-bridge-explainer.mp4`, then `swiftc -O docs/videos/explainer/music-smooth.swift -o target/explainer-music-smooth && target/explainer-music-smooth target/explainer-music.wav`, then put the track under the video with a passthrough muxer.
- **When to run it:** after a change to a scene's text or times. When scene times change, change `scenes` in both music files too.
- **What it must never do:** never use samples or outside audio in the music (the tracks are fully synthesized), and never post the video before the owner says that it is ready.
