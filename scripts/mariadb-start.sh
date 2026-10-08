#!/usr/bin/env bash
# scripts/mariadb-start.sh — گام ۴: استارت MariaDB در نشست فعلی
# پورت پیش‌فرض 13306 (جلوگیری از تداخل)، socket در opt/mariadb/mysql.sock
set -euo pipefail

PREFIX="[mariadb]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
BASE="$PROJECT_ROOT/opt/mariadb"
DATA="$PROJECT_ROOT/opt/mariadb-data"
SOCK="$PROJECT_ROOT/opt/mariadb/mysql.sock"
PIDFILE="$PROJECT_ROOT/opt/mariadb/mariadb.pid"
PORT="${MARIADB_PORT:-13306}"

if [[ ! -x "$BASE/bin/mariadbd" ]]; then
  echo "$PREFIX خطا: MariaDB نصب نشده. اول اجرا کن: bash scripts/setup-mariadb.sh" >&2
  exit 1
fi

# ---------- استارت دوباره در هر نشست (پردازش‌ها ماندگار نیستند) ----------
if [[ -f "$PIDFILE" ]] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then
  echo "$PREFIX MariaDB از قبل در حال اجراست (PID $(cat "$PIDFILE"))."
  exit 0
fi
rm -f "$SOCK" "$PIDFILE"

export LD_LIBRARY_PATH="$BASE/lib:${LD_LIBRARY_PATH:-}"
echo "$PREFIX استارت mariadbd روی پورت $PORT ..."
"$BASE/bin/mariadbd" \
  --no-defaults \
  --basedir="$BASE" \
  --datadir="$DATA" \
  --socket="$SOCK" \
  --port="$PORT" \
  --bind-address=127.0.0.1 \
  --pid-file="$PIDFILE" \
  --skip-networking=0 \
  --skip-name-resolve \
  --log-error="$PROJECT_ROOT/opt/mariadb/error.log" \
  >>"$PROJECT_ROOT/opt/mariadb/stdout.log" 2>&1 &

# ---------- انتظار برای socket (حداکثر ۱۰ ثانیه) ----------
for i in $(seq 1 20); do
  if [[ -S "$SOCK" ]]; then
    sleep 0.3
    if "$BASE/bin/mariadb-admin" --no-defaults --socket="$SOCK" -u "$(id -un)" ping >/dev/null 2>&1; then
      echo "$PREFIX موفقیت: MariaDB آماده است (socket: $SOCK، پورت: $PORT، PID: $(cat "$PIDFILE" 2>/dev/null || echo '?'))."
      echo "$PREFIX تأیید: opt/mariadb/bin/mariadb -S $SOCK -u $(id -un) -e 'SELECT VERSION();'"
      exit 0
    fi
  fi
  sleep 0.5
done

echo "$PREFIX خطا: socket پس از ۱۰ ثانیه آماده نشد. لاگ: opt/mariadb/error.log" >&2
tail -n 20 "$PROJECT_ROOT/opt/mariadb/error.log" 2>/dev/null || true
exit 1
