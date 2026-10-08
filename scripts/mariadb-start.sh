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

# ---------- آماده‌سازی provisioning (رفع N6) ----------
# کاربر و دیتابیس پیش‌فرض برای اسکلت؛ قابل override با متغیر محیطی.
MARIADB_USER="${MARIADB_USER:-$(id -un)}"
MARIADB_DB="${MARIADB_DB:-skeleton}"
# جلوگیری از تزریق SQL از طریق متغیر محیطی: فقط شناسه‌ی امن مجاز است
if [[ ! "$MARIADB_USER" =~ ^[A-Za-z0-9_-]+$ ]] || [[ ! "$MARIADB_DB" =~ ^[A-Za-z0-9_-]+$ ]]; then
  echo "$PREFIX خطا: MARIADB_USER/MARIADB_DB باید فقط [A-Za-z0-9_-] باشند." >&2
  exit 1
fi

# ---------- انتظار برای readiness واقعی (رفع N6: حداکثر ۱۰ ثانیه) ----------
# «ping توخالی» — mariadb-admin ping حتی روی Access denied کد 0 می‌دهد و هیچ چیز را
# اثبات نمی‌کند. معیار درست: اجرای واقعی SELECT 1 با یک اتصال SQL.
readiness_ok=0
for i in $(seq 1 20); do
  if [[ -S "$SOCK" ]]; then
    sleep 0.3
    # اول root (نصب با auth-root-authentication-method=normal)، بعد کاربر جاری (unix_socket)
    if "$BASE/bin/mariadb" --no-defaults --socket="$SOCK" -u root -e 'SELECT 1' >/dev/null 2>&1 \
       || "$BASE/bin/mariadb" --no-defaults --socket="$SOCK" -u "$MARIADB_USER" -e 'SELECT 1' >/dev/null 2>&1; then
      readiness_ok=1
      break
    fi
  fi
  sleep 0.5
done

if [[ $readiness_ok -eq 0 ]]; then
  echo "$PREFIX خطا: server پس از ۱۰ ثانیه آماده نشد (SELECT 1 ناموفق). لاگ: opt/mariadb/error.log" >&2
  tail -n 20 "$PROJECT_ROOT/opt/mariadb/error.log" 2>/dev/null || true
  exit 1
fi

# ---------- provisioning idempotent کاربر و دیتابیس (رفع N6) ----------
# بدون این گام، راهنمای اتصال (-u $(id -un)) و کد اسکلت (username => get_current_user())
# برای کاربر تازه با «1045 Access denied» می‌میرند؛ چرخه‌ی نصب→اجرا ناقص بود.
if "$BASE/bin/mariadb" --no-defaults --socket="$SOCK" -u root -e 'SELECT 1' >/dev/null 2>&1; then
  "$BASE/bin/mariadb" --no-defaults --socket="$SOCK" -u root <<SQL >/dev/null 2>&1
CREATE USER IF NOT EXISTS '${MARIADB_USER}'@'localhost' IDENTIFIED VIA unix_socket;
CREATE DATABASE IF NOT EXISTS \`${MARIADB_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON \`${MARIADB_DB}\`.* TO '${MARIADB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL
  echo "$PREFIX provisioning: user '${MARIADB_USER}'@'localhost' (unix_socket) + db '${MARIADB_DB}' idempotent آماده شد."
else
  echo "$PREFIX هشدار: اتصال admin (root) در دسترس نیست؛ provisioning رد شد." >&2
  echo "$PREFIX راهنما: CREATE USER/GRANT را دستی اجرا کن (سند محیط، گام ۲ — بخش MariaDB)." >&2
fi

echo "$PREFIX موفقیت: MariaDB آماده است (socket: $SOCK، پورت: $PORT، PID: $(cat "$PIDFILE" 2>/dev/null || echo '?'))."
echo "$PREFIX تأیید: opt/mariadb/bin/mariadb -S $SOCK -u $MARIADB_USER $MARIADB_DB -e 'SELECT 1;'"
exit 0
