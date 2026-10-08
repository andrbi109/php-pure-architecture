#!/usr/bin/env bash
# scripts/setup-php-env.sh — گام ۱: نصب PHP استاتیک (باینری glibc، بدون root)
# منبع: https://dl.static-php.dev/static-php-cli/gnu-bulk/
# استفاده: bash scripts/setup-php-env.sh [PHPVER] [SAPI]
set -euo pipefail

PREFIX="[setup-php]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
ENV_CONFIG="$PROJECT_ROOT/templates/env-config.json"
BIN_DIR="$PROJECT_ROOT/bin"

# ---------- پارامترها: آرگومان > env-config.json > کشف ----------
PHPVER="${1:-}"
SAPI="${2:-}"
if [[ -z "$PHPVER" && -f "$ENV_CONFIG" ]] && command -v python3 >/dev/null; then
  PHPVER="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("php_version",""))' "$ENV_CONFIG" 2>/dev/null || true)"
  SAPI="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("sapi",""))' "$ENV_CONFIG" 2>/dev/null || true)"
fi
SAPI="${SAPI:-cli}"

echo "$PREFIX project root: $PROJECT_ROOT"

if [[ -z "$PHPVER" ]]; then
  echo "$PREFIX کشف آخرین نسخه از dl.static-php.dev ..."
  PHPVER="$(curl -sSL --max-time 30 https://dl.static-php.dev/static-php-cli/gnu-bulk/ \
    | grep -oE 'php-[0-9]+\.[0-9]+\.[0-9]+-'"${SAPI}"'-linux-x86_64\.tar\.gz' \
    | sed -E 's/^php-//; s/-'"${SAPI}"'-linux-x86_64\.tar\.gz$//' \
    | sort -Vu | awk '{print}' | grep -E '^8\.' | tail -1 || true)"
  if [[ -z "$PHPVER" ]]; then
    echo "$PREFIX خطا: کشف نسخه ناموفق. نسخه را صریح بده: bash scripts/setup-php-env.sh 8.4.23 ${SAPI}" >&2
    exit 1
  fi
fi

TARBALL="php-${PHPVER}-${SAPI}-linux-x86_64.tar.gz"
URL="https://dl.static-php.dev/static-php-cli/gnu-bulk/${TARBALL}"
echo "$PREFIX نسخه انتخاب‌شده: PHP ${PHPVER} (SAPI: ${SAPI})"
echo "$PREFIX دانلود: ${URL}"

TMP="$(mktemp -d /tmp/php-static.XXXXXX)"
trap 'rm -rf "$TMP"' EXIT

if ! curl -fSL --retry 3 --max-time 300 -o "$TMP/$TARBALL" "$URL"; then
  echo "$PREFIX خطا: دانلود ناموفق. اتصال شبکه یا نام فایل را بررسی کن؛ فهرست نسخه‌ها:" >&2
  echo "$PREFIX   curl -sSL https://dl.static-php.dev/static-php-cli/gnu-bulk/ | grep -oE 'php-[^ ]*tar\.gz'" >&2
  exit 1
fi

echo "$PREFIX استخراج ..."
tar -xzf "$TMP/$TARBALL" -C "$TMP"

mkdir -p "$BIN_DIR"
install -m 0755 "$TMP/php" "$BIN_DIR/php"
if [[ "$SAPI" == "fpm" && -f "$TMP/php-fpm" ]]; then
  install -m 0755 "$TMP/php-fpm" "$BIN_DIR/php-fpm"
fi

# ---------- تأیید ----------
echo "$PREFIX تأیید نصب ..."
"$BIN_DIR/php" -v || { echo "$PREFIX خطا: bin/php اجرا نشد (گلیبک ناسازگار؟)" >&2; exit 1; }
"$BIN_DIR/php" -r 'echo PHP_VERSION, " | extensions: ", count(get_loaded_extensions()), PHP_EOL;'

echo "$PREFIX موفقیت: PHP در $BIN_DIR/php نصب شد."
echo "$PREFIX یادآوری: همیشه با مسیر مطلق bin/php صدا بزن (php روی PATH نیست)."
echo "$PREFIX گام بعدی (در صورت نیاز): bash scripts/setup-mariadb.sh"
