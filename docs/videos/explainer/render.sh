#!/usr/bin/env bash
# render.sh — renders the explainer page to one MP4 (1920x1080, H.264, 30 fps) on macOS.
#
#   docs/videos/explainer/render.sh <out.mp4> [jobs]
#
# It compiles render.swift and join.swift into target/, renders the video in chunks of 5 seconds with
# <jobs> renderers at the same time (default 6), renders a failed chunk again (up to 3 tries), joins the
# chunks without encoding them again, and removes the chunks. Exit 0 = written; 1 = a step failed.
set -euo pipefail

if [[ $# -lt 1 ]]; then
  echo "usage: render.sh <out.mp4> [jobs]" >&2
  exit 2
fi

here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../../.." && pwd)"
out="$1"
jobs="${2:-6}"
fps=30
chunk=$((fps * 5))

mkdir -p "$root/target"
swiftc -O "$here/render.swift" -o "$root/target/explainer-render"
swiftc -O "$here/join.swift" -o "$root/target/explainer-join"

duration="$(grep -E '^const DURATION = ' "$here/timeline.js" | grep -oE '[0-9]+(\.[0-9]+)?' | head -1)"
total="$(awk -v d="$duration" -v f="$fps" 'BEGIN { printf "%d", d * f + 0.5 }')"

parts="$(dirname "$out")/.$(basename "$out" .mp4).parts"
rm -rf "$parts"
mkdir -p "$parts"

render_chunk() {
  local start="$1" end="$2" try
  local file="$parts/$(printf '%05d' "$start").mp4"
  for try in 1 2 3; do
    if "$root/target/explainer-render" "$here/index.html" "$file" --fps "$fps" --frames "$start:$end" >/dev/null; then
      echo "chunk $start:$end ok"
      return 0
    fi
    echo "chunk $start:$end failed (try $try)" >&2
  done
  return 1
}
export -f render_chunk
export root here fps parts

for ((s = 0; s < total; s += chunk)); do
  e=$((s + chunk < total ? s + chunk : total))
  printf '%s %s\n' "$s" "$e"
done | xargs -P "$jobs" -L 1 bash -c 'render_chunk "$0" "$1"'

files=()
for f in "$parts"/*.mp4; do [[ -f "$f" ]] && files+=("$f"); done
expected=$(((total + chunk - 1) / chunk))
if [[ ${#files[@]} -ne $expected ]]; then
  echo "render.sh: ${#files[@]} of $expected chunks were written" >&2
  exit 1
fi

"$root/target/explainer-join" "$out" "${files[@]}"
rm -rf "$parts"
