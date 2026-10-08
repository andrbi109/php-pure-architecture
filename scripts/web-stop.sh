#!/usr/bin/env bash
# scripts/web-stop.sh — توقف nginx و PHP-FPM و پاک‌سازی socket
set -euo pipefail

PREFIX="[web]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
NGINX="$PROJECT_ROOT/opt/nginx/sbin/nginx"
NGINX_CONF="$PROJECT_ROOT/opt/nginx/conf/nginx.conf"
NGINX_PID="$PROJECT_ROOT/opt/nginx/nginx.pid"
FPM_PID="$PROJECT_ROOT/opt/php-fpm.pid"
FPM_SOCK="$PROJECT_ROOT/opt/php-fpm.sock"

# ۱) توقف nginx با -s stop (graceful)
if [[ -x "$NGINX" && -f "$NGINX_PID" ]] && kill -0 "$(cat "$NGINX_PID")" 2>/dev/null; then
  "$NGINX" -p "$PROJECT_ROOT/opt/nginx" -c "$NGINX_CONF" -s stop && echo "$PREFIX nginx متوقف شد."
else
  echo "$PREFIX nginx در حال اجرا نبود."
fi

# ۲) توقف PHP-FPM با SIGTERM به master (workerها graceful بسته می‌شوند)
if [[ -f "$FPM_PID" ]] && kill -0 "$(cat "$FPM_PID")" 2>/dev/null; then
  PID="$(cat "$FPM_PID")"
  echo "$PREFIX توقف PHP-FPM (PID $PID) ..."
  kill -TERM "$PID" || true
  for i in $(seq 1 20); do kill -0 "$PID" 2>/dev/null || break; sleep 0.5; done
  kill -0 "$PID" 2>/dev/null && kill -KILL "$PID" || true
fi

# ۳) پاک‌سازی
rm -f "$FPM_SOCK" "$FPM_PID"
echo "$PREFIX همه‌ی سرویس‌های وب متوقف شدند."
