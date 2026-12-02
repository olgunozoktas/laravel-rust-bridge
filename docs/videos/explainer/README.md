# Explainer video

A 56-second animated explainer of Laravel Rust Bridge, made for social posts (X/Twitter, LinkedIn).
It is 1920 × 1080, H.264, 30 fps, with an original background track (no voice). Every number in it comes from the README and
`docs/benchmarks.md` (measured on 2026-12-02).

| Time | Scene |
| --- | --- |
| 0 – 5 s | Title: use any Rust crate in Laravel through typed PHP interfaces |
| 5 – 11 s | The problem: image encoding, 100,000 async jobs, 200 HTTP calls |
| 11 – 18 s | The idea: inject Rust like any Laravel service (controller code) |
| 18 – 28 s | Two paths: native `ext-php-rs` extension and Tokio sidecar |
| 28 – 38 s | Benchmarks: 4.12× image encoding, 100,000 jobs in 1,079 ms, 8.8× less PHP CPU |
| 38 – 43.5 s | Security controls |
| 43.5 – 49.5 s | Bring your own crate: `RustBridge::registerNativeModule()` |
| 49.5 – 56 s | Install command and GitHub address |

## Files

- `index.html`, `explainer.css`, `timeline.js` — the animation. Open `index.html` in a browser to watch it
  (the Pause button stops it; `?t=30` starts at 30 s).
- `render.swift` — draws the page frame by frame with WebKit and writes an MP4 with AVFoundation.
- `join.swift` — joins the rendered chunks into one MP4 without encoding them again.
- `render.sh` — compiles both tools into `target/` and renders the whole video.
- `music.swift` — synthesizes the original background track (120 BPM, A minor, no samples) into a WAV file.
  Every scene start is on a beat and gets a soft impact. When the scene times change, change `scenes` in it too.
- `music-smooth.swift` — a warmer, softer launch track in the same time grid (Fmaj7 - G6 - Am7 - Cmaj7/E, electric
  piano, bell arpeggio with a ping-pong delay, a half-time kick). Same usage as `music.swift`.

## Render the video (macOS)

```bash
docs/videos/explainer/render.sh ~/Movies/laravel-rust-bridge-explainer.mp4
```

It needs only the Xcode Command Line Tools (`swiftc`). It renders 5-second chunks with 6 renderers at the
same time and renders a failed chunk again. One frame as a PNG, for a quick look:

```bash
swiftc -O docs/videos/explainer/render.swift -o target/explainer-render
target/explainer-render docs/videos/explainer/index.html --still 30 target/frame-30s.png
```

## Change the video

Each animation is a CSS animation whose delay is a time on one timeline: the scene start `--s` plus the
element's offset `--at`. To change a scene, edit its text in `index.html` and its times in the `style`
attributes. When you change the length, change `DURATION` in `timeline.js` and the `--s` of the scenes.

## Add the music

```bash
swiftc -O docs/videos/explainer/music.swift -o target/explainer-music
target/explainer-music target/explainer-music.wav
afconvert -f m4af -d aac -b 192000 target/explainer-music.wav target/explainer-music.m4a
```

Then put the track under the video with any muxer that copies both streams (no new encode of the picture).
