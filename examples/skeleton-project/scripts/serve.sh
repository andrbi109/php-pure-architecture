#!/usr/bin/env bash
# scripts/serve.sh (اسکلت) — سرور توسعه روی پورت 8000
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(dirname "$SCRIPT_DIR")"
PORT="${1:-8000}"
[[ -x "$PROJECT_ROOT/bin/php" ]] || { echo "[serve] bin/php نیست: bash scripts/setup-php-env.sh را در مخزن مهارت اجرا کن یا PHP را در bin/ نصب کن." >&2; exit 1; }
# رفع N8: سرور توسعه = debug روشن؛ در production این export را set نکنید (پیش‌فرض امن ErrorHandler، سند S-47)
export APP_DEBUG="${APP_DEBUG:-1}"
exec "$PROJECT_ROOT/bin/php" -d display_errors=1 -S "127.0.0.1:$PORT" -t "$PROJECT_ROOT/public"
