#!/usr/bin/env bash
# Rebuilds the haptics AVIF frames from their WebP masters.
#
# AVIF is shipped only for the haptics sequence (with a WebP fallback). Each frame is
# encoded with libaom-av1 in still-picture mode, tune=ssim (tune=1), cpu-used 1.
#
# Per-frame fallback (documented): CRF 30 is tried first for every frame. If a frame's SSIM
# against its WebP master is below SSIM_MIN (default 0.975, a safety margin above the 0.97
# floor), CRF is lowered one step at a time down to CRF 20 until it passes; if none pass the
# run fails. Only the frames that cannot hold CRF 30 are reported at the end. The mobile twin
# set (assets/frames-haptics/m/) is rebuilt too.
#
# Run from anywhere:  bash tools/build-frames-avif.sh
# Override:            CRF=28 SSIM_MIN=0.98 bash tools/build-frames-avif.sh
#                      FFMPEG=/path/to/ffmpeg bash tools/build-frames-avif.sh
set -euo pipefail
cd "$(dirname "$0")/.."

FF="${FFMPEG:-}"
if [ -z "$FF" ]; then
  FF="$(command -v ffmpeg || true)"
fi
if [ -z "$FF" ]; then
  for py in .tools/venv/Scripts/python.exe .tools/venv/bin/python; do
    if [ -x "$py" ]; then
      FF="$("$py" -c 'import imageio_ffmpeg; print(imageio_ffmpeg.get_ffmpeg_exe())')"
      break
    fi
  done
fi
if [ -z "$FF" ]; then
  echo "ffmpeg not found: install it or set FFMPEG=/path/to/ffmpeg" >&2
  exit 1
fi

CRF="${CRF:-30}"
# Safety margin: aim above the 0.97 floor so a re-encode never lands on the edge.
SSIM_MIN="${SSIM_MIN:-0.975}"
TUNE=1
CPU_USED=1
CRF_FLOOR=20

# Frames that could not hold CRF $CRF at the target SSIM and had to be lowered.
fallback_entries=()

count=0
fail=0
min_ssim=1
kept_crf=0
lowered_28=0
lowered_29=0
lowered_other=0

ssim_y() {
  "$FF" -hide_banner -i "$1" -i "$2" -lavfi "ssim" -f null - 2>&1 \
    | grep -oE 'SSIM Y:[0-9.]+' | head -1 | cut -d: -f2
}

for dir in assets/frames-haptics assets/frames-haptics/m; do
  [ -d "$dir" ] || continue
  for f in "$dir"/f*.webp; do
    [ -e "$f" ] || continue
    out="${f%.webp}.avif"
    ok=0
    best=""
    used_crf=""
    for c in $(seq "$CRF" -1 "$CRF_FLOOR"); do
      "$FF" -hide_banner -loglevel error -y -i "$f" \
        -c:v libaom-av1 -still-picture 1 -crf "$c" -b:v 0 \
        -tune "$TUNE" -cpu-used "$CPU_USED" "$out"
      y="$(ssim_y "$out" "$f")"
      best="$y"
      if awk -v a="$y" -v t="$SSIM_MIN" 'BEGIN { exit (a + 0 >= t + 0) ? 0 : 1 }'; then
        ok=1
        used_crf="$c"
        break
      fi
    done
    if [ "$ok" -ne 1 ]; then
      echo "FAIL $out: best SSIM Y=$best < $SSIM_MIN (CRF down to $CRF_FLOOR)" >&2
      fail=1
      continue
    fi
    if [ "$used_crf" != "$CRF" ]; then
      fallback_entries+=("$out (CRF $used_crf, SSIM $best)")
    fi
    min_ssim="$(awk -v m="$min_ssim" -v y="$best" 'BEGIN { print (y + 0 < m + 0) ? y : m }')"
    if [ "$used_crf" = "$CRF" ]; then
      kept_crf=$((kept_crf + 1))
    elif [ "$used_crf" = "29" ]; then
      lowered_29=$((lowered_29 + 1))
    elif [ "$used_crf" = "28" ]; then
      lowered_28=$((lowered_28 + 1))
    else
      lowered_other=$((lowered_other + 1))
    fi
    count=$((count + 1))
  done
done

echo "rebuilt $count AVIF frames; min SSIM Y=$min_ssim (threshold $SSIM_MIN)"
if [ "${#fallback_entries[@]}" -gt 0 ]; then
  echo "frames that needed CRF below $CRF (safety margin):"
  for item in "${fallback_entries[@]}"; do
    echo "  $item"
  done
fi
echo "CRF summary: kept CRF $CRF: $kept_crf | CRF 29: $lowered_29 | CRF 28: $lowered_28 | below CRF 28: $lowered_other"
if [ "$fail" -ne 0 ]; then
  exit 1
fi
