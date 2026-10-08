#!/usr/bin/env bash
# scripts/screenshot.sh — گام ۸-ب: بازبینی بصری ایجنت با agent-browser (Chromium headless)
# استفاده: bash scripts/screenshot.sh <url> [out.png] [--full]
set -euo pipefail

PREFIX="[screenshot]"
URL="${1:-}"
OUT="${2:-screenshot-$(date +%s).png}"
FULL="${3:-}"

if [[ -z "$URL" ]]; then
  echo "$PREFIX خطا: URL لازم است. مثال: bash scripts/screenshot.sh http://127.0.0.1:8000 /tmp/page.png --full" >&2
  exit 1
fi
if ! command -v agent-browser >/dev/null; then
  echo "$PREFIX خطا: agent-browser در دسترس نیست (Chromium headless sandbox). از snapshot -i برای ساختار DOM استفاده کن." >&2
  exit 1
fi

echo "$PREFIX باز کردن: $URL"
agent-browser open "$URL"
sleep 1  # انتظار برای رندر

if [[ "$FULL" == "--full" ]]; then
  agent-browser screenshot --full "$OUT"
else
  agent-browser screenshot "$OUT"
fi

agent-browser close

if [[ -f "$OUT" ]]; then
  SIZE="$(wc -c < "$OUT")"
  echo "$PREFIX ذخیره شد: $OUT (${SIZE} bytes)"
  # بررسی ساده: PNG واقعی و غیرخالی
  if [[ "$SIZE" -lt 2000 ]]; then
    echo "$PREFIX هشدار: فایل خیلی کوچک است؛ ممکن است صفحه خالی باشد (با snapshot -i ساختار را بررسی کن)."
  fi
else
  echo "$PREFIX خطا: فایل خروجی ساخته نشد." >&2
  exit 1
fi
