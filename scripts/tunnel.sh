#!/usr/bin/env bash
# scripts/tunnel.sh — گام ۸: اشتراک زنده با cloudflared (تونل خروجی، URL عمومی HTTPS)
# استفاده: bash scripts/tunnel.sh [port]   |   bash scripts/tunnel.sh stop
set -euo pipefail

PREFIX="[tunnel]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
PORT="${1:-8000}"
CF="$PROJECT_ROOT/opt/bin/cloudflared"
LOG="$PROJECT_ROOT/var/log/tunnel.log"
PIDFILE="$PROJECT_ROOT/var/run/tunnel.pid"

mkdir -p "$(dirname "$LOG")" "$(dirname "$PIDFILE")" "$(dirname "$CF")"

# ---------- توقف ----------
if [[ "${1:-}" == "stop" ]]; then
  if [[ -f "$PIDFILE" ]] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then
    kill -TERM "$(cat "$PIDFILE")" && echo "$PREFIX تونل متوقف شد (PID $(cat "$PIDFILE"))."
  else
    echo "$PREFIX تونل در حال اجرا نبود."
  fi
  rm -f "$PIDFILE"
  exit 0
fi

# ---------- سرور هدف باید بالا باشد ----------
if ! curl -s -o /dev/null --max-time 3 "http://127.0.0.1:$PORT"; then
  echo "$PREFIX خطا: هیچ سروری روی 127.0.0.1:$PORT در حال اجرا نیست." >&2
  echo "$PREFIX اول سرور را استارت کن: bash scripts/serve.sh $PORT" >&2
  exit 1
fi

# ---------- دانلود cloudflared در صورت نبود (~۴۰MB تک‌فایل) ----------
if [[ ! -x "$CF" ]]; then
  echo "$PREFIX دانلود cloudflared ..."
  curl -fSL --retry 3 --max-time 300 \
    -o "$CF.tmp" \
    "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-amd64" \
    && mv "$CF.tmp" "$CF" && chmod 0755 "$CF"
fi

# ---------- استارت تونل ----------
if [[ -f "$PIDFILE" ]] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then
  echo "$PREFIX تونل از قبل اجراست (PID $(cat "$PIDFILE"))."
else
  echo "$PREFIX استارت تونل برای http://127.0.0.1:$PORT ..."
  "$CF" tunnel --no-autoupdate --url "http://127.0.0.1:$PORT" >"$LOG" 2>&1 &
  echo $! > "$PIDFILE"
fi

# ---------- استخراج URL از لاگ (تا ۲۰ ثانیه) ----------
URL=""
for i in $(seq 1 40); do
  URL="$(grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' "$LOG" 2>/dev/null | head -1 || true)"
  [[ -n "$URL" ]] && break
  sleep 0.5
done
if [[ -z "$URL" ]]; then
  echo "$PREFIX خطا: URL در لاگ یافت نشد. لاگ: $LOG" >&2
  exit 1
fi

# ---------- انتظار برای reachable شدن (200/302/404) ----------
CODE=""
for i in $(seq 1 24); do
  CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 8 "$URL" || echo 000)"
  [[ "$CODE" =~ ^(200|302|404)$ ]] && break
  sleep 1
done

echo "$PREFIX URL عمومی: $URL  (HTTP $CODE)"
echo "$PREFIX PID: $(cat "$PIDFILE") | توقف: bash scripts/tunnel.sh stop"
echo "$PREFIX یادآوری: URL موقت و random است؛ پردازش تونل در هر نشست دوباره استارت می‌شود."
