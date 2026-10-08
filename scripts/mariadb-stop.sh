#!/usr/bin/env bash
# scripts/mariadb-stop.sh — توقف تمیز MariaDB و پاک‌سازی socket/PID
set -euo pipefail

PREFIX="[mariadb]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
BASE="$PROJECT_ROOT/opt/mariadb"
SOCK="$PROJECT_ROOT/opt/mariadb/mysql.sock"
PIDFILE="$PROJECT_ROOT/opt/mariadb/mariadb.pid"

# ۱) توقف با shutdown تمیز (تراکنش‌ها flush می‌شوند)
if "$BASE/bin/mariadb-admin" --no-defaults --socket="$SOCK" -u "$(id -un)" shutdown 2>/dev/null; then
  echo "$PREFIX shutdown تمیز انجام شد."
else
  # ۲) fallback: kill با PID
  if [[ -f "$PIDFILE" ]]; then
    PID="$(cat "$PIDFILE")"
    if kill -0 "$PID" 2>/dev/null; then
      echo "$PREFIX ارسال SIGTERM به PID $PID ..."
      kill -TERM "$PID" || true
      for i in $(seq 1 20); do kill -0 "$PID" 2>/dev/null || break; sleep 0.5; done
      kill -0 "$PID" 2>/dev/null && kill -KILL "$PID" || true
    fi
  fi
fi

# ۳) پاک‌سازی
rm -f "$SOCK" "$PIDFILE"
echo "$PREFIX MariaDB متوقف شد."
