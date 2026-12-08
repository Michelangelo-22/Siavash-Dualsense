#!/usr/bin/env bash
# Builds the 640x360 frame sets that phones load for the canvas sequences.
#
# The full sets are 1280x720 (frames) and 854x480 (haptics, triggers); on a 390 px phone screen
# the extra pixels never show, but they are ~55% of the bytes. Each mobile frame goes next to its
# master in <set>/m/ under the same name, so seq_canvas() and flight.php find the count by glob and
# the page can point at it with data-path-m.
#
# Run from anywhere:  bash tools/build-frames-mobile.sh [set ...]
# With no arguments every set is rebuilt; pass e.g. assets/frames-triggers to rebuild one.
set -euo pipefail
cd "$(dirname "$0")/.."

FF="${FFMPEG:-}"
if [ -z "$FF" ]; then
  FF="$(command -v ffmpeg || true)"
fi
if [ -z "$FF" ]; then
  # The local tooling keeps ffmpeg in the venv next to imageio-ffmpeg.
  for py in .tools/venv/Scripts/python.exe .tools/venv/bin/python; do
    if [ -x "$py" ]; then
      FF="$("$py" -c 'import imageio_ffmpeg;print(imageio_ffmpeg.get_ffmpeg_exe())')"
      break
    fi
  done
fi
if [ -z "$FF" ]; then
  echo "ffmpeg not found: install it or set FFMPEG=/path/to/ffmpeg" >&2
  exit 1
fi

WIDTH=640
QUALITY=72

sets=("$@")
if [ "${#sets[@]}" -eq 0 ]; then
  sets=(assets/frames assets/frames-haptics assets/frames-triggers)
fi

for dir in "${sets[@]}"; do
  [ -d "$dir" ] || continue
  out="$dir/m"
  mkdir -p "$out"
  # Drop frames that no longer exist in the full set, so a shortened sequence cannot leave extras.
  rm -f "$out"/f*.webp
  n=0
  for f in "$dir"/f*.webp; do
    [ -e "$f" ] || continue
    "$FF" -hide_banner -loglevel error -y -i "$f" \
      -vf "scale=$WIDTH:-2:flags=lanczos" \
      -c:v libwebp -lossless 0 -quality "$QUALITY" -compression_level 6 \
      "$out/$(basename "$f")"
    n=$((n + 1))
  done
  echo "$out: $n frames, $(du -sh "$dir" | cut -f1) -> $(du -sh "$out" | cut -f1)"
done
