#!/usr/bin/env bash
# tests/integration-test.sh — درگاه ۷ با orchestration کامل (توصیه‌شده)
# شروع idempotent MariaDB (با رفع N6: readiness=SELECT 1 + provisioning کاربر/db) و سپس اجرای درگاه PHP.
# PHP خودش فرایند شروع نمی‌کند (توابع process در RULES.json ممنوع‌اند) — orchestration وظیفه‌ی bash است.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(dirname "$SCRIPT_DIR")"
SOCK="$PROJECT_ROOT/opt/mariadb/mysql.sock"

if [[ ! -x "$PROJECT_ROOT/bin/php" ]]; then
  echo "[integration] bin/php نیست: اول bash scripts/setup-php-env.sh" >&2
  exit 1
fi

# استارت idempotent: اگر socket نیست، mariadb-start.sh (readiness واقعی + provisioning) اجرا می‌شود
if [[ ! -d "$PROJECT_ROOT/opt/mariadb" ]]; then
  echo "[integration] MariaDB نصب نیست؛ درگاه SKIP صادقانه می‌دهد. نصب: bash scripts/setup-mariadb.sh"
fi
if [[ -d "$PROJECT_ROOT/opt/mariadb" && ! -e "$SOCK" ]]; then
  # رفع N1: بررسی socket با file_exists/-e نه -f (socket فایل معمولی نیست)
  bash "$PROJECT_ROOT/scripts/mariadb-start.sh"
fi

exec "$PROJECT_ROOT/bin/php" "$SCRIPT_DIR/integration-test.php"
