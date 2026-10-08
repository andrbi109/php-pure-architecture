#!/usr/bin/env bash
# scripts/setup-mariadb.sh — گام ۲: نصب MariaDB در فضای کاربر (بدون root، بدون systemd)
# استفاده: bash scripts/setup-mariadb.sh [VERSION]
set -euo pipefail

PREFIX="[setup-mariadb]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
OPT_DIR="$PROJECT_ROOT/opt"
DATA_DIR="$PROJECT_ROOT/opt/mariadb-data"

# ---------- پارامتر: آرگومان > کشف نسخه پایدار از REST API ----------
VER="${1:-}"
if [[ -z "$VER" ]]; then
  echo "$PREFIX کشف آخرین نسخه پایدار از REST API ماریادی‌بی ..."
  VER="$(curl -sSL --max-time 30 "https://downloads.mariadb.org/rest-api/mariadb/all-releases/?maturity=stable&release_status=stable&limit=10" \
    | python3 -c '
import json, sys
data = json.load(sys.stdin)
rels = data.get("releases", [])
# فقط release های واقعا stable (نه rc)؛ ترجیح سری LTS/با پشتیبانی بلند
stable = [r["release_number"] for r in rels if r.get("status") == "stable"]
print(stable[0] if stable else (rels[0]["release_number"] if rels else ""))
' 2>/dev/null || true)"
  if [[ -z "$VER" ]]; then
    echo "$PREFIX خطا: کشف نسخه ناموفق. نسخه را صریح بده: bash scripts/setup-mariadb.sh 11.8.3" >&2
    exit 1
  fi
fi

MAJOR="${VER%%.*}"
TARBALL="mariadb-${VER}-linux-systemd-x86_64.tar.gz"
URL="https://downloads.mariadb.org/rest-api/mariadb/${VER}/${TARBALL}"
echo "$PREFIX نسخه انتخاب‌شده: MariaDB ${VER} (major ${MAJOR})"
echo "$PREFIX دانلود: ${URL}"

if [[ -x "$OPT_DIR/mariadb/bin/mariadbd" ]]; then
  echo "$PREFIX MariaDB قبلاً نصب شده است؛ فقط datadir را چک می‌کنیم."
else
  TMP="$(mktemp -d /tmp/mariadb.XXXXXX)"
  trap 'rm -rf "$TMP"' EXIT
  echo "$PREFIX دانلود tarball (اندازه ~۵۰۰MB؛ چند دقیقه طول می‌کشد) ..."
  if ! curl -fSL --retry 3 --max-time 1800 -o "$TMP/$TARBALL" "$URL"; then
    echo "$PREFIX خطا: دانلود ناموفق. جایگزین: آینه archive.mariadb.org" >&2
    echo "$PREFIX   https://archive.mariadb.org/mariadb-${VER}/bintar-linux-systemd-x86_64/${TARBALL}" >&2
    exit 1
  fi
  echo "$PREFIX استخراج در opt/ ..."
  mkdir -p "$OPT_DIR"
  tar -xzf "$TMP/$TARBALL" -C "$TMP"
  SRCDIR="$(find "$TMP" -maxdepth 1 -type d -name "mariadb-*" | head -1)"
  rm -rf "$OPT_DIR/mariadb"
  mv "$SRCDIR" "$OPT_DIR/mariadb"
fi

# ---------- ساخت datadir (فقط بار اول؛ ماندگار در $PROJECT_ROOT) ----------
if [[ ! -d "$DATA_DIR/mysql" ]]; then
  echo "$PREFIX ساخت datadir: $DATA_DIR"
  mkdir -p "$DATA_DIR"
  export LD_LIBRARY_PATH="$OPT_DIR/mariadb/lib:${LD_LIBRARY_PATH:-}"
  "$OPT_DIR/mariadb/scripts/mariadb-install-db" \
    --basedir="$OPT_DIR/mariadb" \
    --datadir="$DATA_DIR" \
    --user="$(id -un)" \
    --skip-test-db \
    --auth-root-authentication-method=normal || {
    echo "$PREFIX خطا: mariadb-install-db ناموفق. LD_LIBRARY_PATH و نسخه tarball را بررسی کن." >&2
    exit 1
  }
fi

# ---------- اسکریپت‌های start/stop در صورت نبود ----------
if [[ ! -f "$PROJECT_ROOT/scripts/mariadb-start.sh" ]]; then
  echo "$PREFIX هشدار: scripts/mariadb-start.sh یافت نشد؛ آن را از مخزن مهارت کپی کن."
fi

echo "$PREFIX موفقیت: MariaDB در $OPT_DIR/mariadb نصب شد و datadir آماده است."
echo "$PREFIX استارت در هر نشست: bash scripts/mariadb-start.sh"
echo "$PREFIX اتصال: opt/mariadb/bin/mariadb -S opt/mariadb/mysql.sock -u \$(id -un)"
