#!/usr/bin/env bash
# scripts/serve.sh — سرور توسعه با php -S (گام ۴)
# یادآوری: php -S تک‌نخی است و فقط برای توسعه/دمو؛ production-like → scripts/web-start.sh
set -euo pipefail

PREFIX="[serve]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
PORT="${1:-${SERVE_PORT:-8000}}"
DOCROOT="${DOCROOT:-$PROJECT_ROOT/public}"

if [[ ! -x "$PROJECT_ROOT/bin/php" ]]; then
  echo "$PREFIX خطا: bin/php موجود نیست. اول اجرا کن: bash scripts/setup-php-env.sh" >&2
  exit 1
fi
if [[ ! -f "$DOCROOT/index.php" ]]; then
  # رفع F24: ریشه‌ی مخزن public/ ندارد — به‌طور خودکار به اسکلت نمونه fallback می‌کنیم
  SKELETON_PUBLIC="$PROJECT_ROOT/examples/skeleton-project/public"
  if [[ -f "$SKELETON_PUBLIC/index.php" ]]; then
    DOCROOT="$SKELETON_PUBLIC"
    echo "$PREFIX public/ در این ریشه یافت نشد — fallback به اسکلت نمونه: $DOCROOT"
    echo "$PREFIX (برای پروژه‌ی خودتان: DOCROOT=/path/to/your/public bash scripts/serve.sh)"
  else
    echo "$PREFIX خطا: $DOCROOT/index.php یافت نشد (DOCROOT=$DOCROOT)." >&2
    echo "$PREFIX راهنما: ساختار استاندارد public/index.php را بساز یا DOCROOT را ست کن." >&2
    exit 1
  fi
fi

# رفع N8: سرور توسعه = debug روشن (APP_DEBUG=1)؛ در production این export وجود ندارد
# و ErrorHandler پیش‌فرض امن را می‌گیرد (بدنه‌ی 500 عمومی + جزئیات فقط در لاگ، سند S-47).
export APP_DEBUG="${APP_DEBUG:-1}"

echo "$PREFIX سرور توسعه: http://127.0.0.1:$PORT (docroot: $DOCROOT)"
echo "$PREFIX توقف: Ctrl+C | اشتراک زنده با کاربر: bash scripts/tunnel.sh $PORT"
exec "$PROJECT_ROOT/bin/php" \
  -d display_errors=1 -d error_reporting=E_ALL \
  -S "127.0.0.1:$PORT" -t "$DOCROOT"
