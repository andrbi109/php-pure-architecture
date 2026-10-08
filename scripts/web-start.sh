#!/usr/bin/env bash
# scripts/web-start.sh — گام ۶: استارت nginx + PHP-FPM (سرور واقعی چندنخی)
# پیش‌نیاز: بیلد fpm از static-php-cli (bin/php-fpm) + nginx بیلدشده در opt/nginx
set -euo pipefail

PREFIX="[web]"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(dirname "$SCRIPT_DIR")}"
PORT="${1:-8080}"
DOCROOT="${DOCROOT:-$PROJECT_ROOT/public}"
FPM="$PROJECT_ROOT/bin/php-fpm"
NGINX="$PROJECT_ROOT/opt/nginx/sbin/nginx"
FPM_CONF="$PROJECT_ROOT/opt/php-fpm.conf"
NGINX_CONF="$PROJECT_ROOT/opt/nginx/conf/nginx.conf"
FPM_PID="$PROJECT_ROOT/opt/php-fpm.pid"
FPM_SOCK="$PROJECT_ROOT/opt/php-fpm.sock"

[[ -x "$FPM" ]] || { echo "$PREFIX خطا: bin/php-fpm نیست. بیلد fpm را نصب کن: bash scripts/setup-php-env.sh <ver> fpm" >&2; exit 1; }
[[ -x "$NGINX" ]] || { echo "$PREFIX خطا: nginx بیلد نشده (گام ۶ سند محیط: ./configure --prefix=$PROJECT_ROOT/opt/nginx ...)." >&2; exit 1; }

# ---------- پیکربندی PHP-FPM (اگر نبود، حداقلی می‌سازد) ----------
if [[ ! -f "$FPM_CONF" ]]; then
  echo "$PREFIX ساخت $FPM_CONF"
  cat > "$FPM_CONF" <<EOF
[global]
pid = $FPM_PID
error_log = $PROJECT_ROOT/opt/php-fpm-error.log

[www]
user = $(id -un)
group = $(id -gn)
listen = $FPM_SOCK
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $PROJECT_ROOT/opt/php-fpm-app-error.log
EOF
fi

# ---------- پیکربندی nginx (حداقلی، try_files به Front Controller) ----------
if [[ ! -f "$NGINX_CONF" ]]; then
  echo "$PREFIX ساخت $NGINX_CONF"
  mkdir -p "$PROJECT_ROOT/opt/nginx/conf" "$PROJECT_ROOT/opt/nginx/logs"
  cat > "$NGINX_CONF" <<EOF
worker_processes 2;
pid $PROJECT_ROOT/opt/nginx/nginx.pid;
error_log $PROJECT_ROOT/opt/nginx/logs/error.log warn;
events { worker_connections 256; }
http {
  access_log $PROJECT_ROOT/opt/nginx/logs/access.log;
  server {
    listen 127.0.0.1:$PORT;
    root $DOCROOT;
    index index.php;
    location / { try_files \$uri /index.php?\$query_string; }
    location ~ \.php\$ {
      fastcgi_pass unix:$FPM_SOCK;
      fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
      include fastcgi_params;
    }
    location ~ /\. { deny all; }
  }
}
EOF
fi

# ---------- استارت PHP-FPM ----------
if [[ -f "$FPM_PID" ]] && kill -0 "$(cat "$FPM_PID")" 2>/dev/null; then
  echo "$PREFIX PHP-FPM از قبل اجراست (PID $(cat "$FPM_PID"))."
else
  rm -f "$FPM_SOCK" "$FPM_PID"
  "$FPM" --fpm-config "$FPM_CONF" --prefix "$PROJECT_ROOT/opt" -d
  for i in $(seq 1 20); do [[ -S "$FPM_SOCK" ]] && break; sleep 0.5; done
  [[ -S "$FPM_SOCK" ]] || { echo "$PREFIX خطا: fpm socket ساخته نشد. لاگ: opt/php-fpm-error.log" >&2; exit 1; }
  echo "$PREFIX PHP-FPM آماده (socket: $FPM_SOCK)."
fi

# ---------- استارت یا reload nginx ----------
if [[ -f "$PROJECT_ROOT/opt/nginx/nginx.pid" ]] && kill -0 "$(cat "$PROJECT_ROOT/opt/nginx/nginx.pid")" 2>/dev/null; then
  echo "$PREFIX nginx reload ..."
  "$NGINX" -p "$PROJECT_ROOT/opt/nginx" -c "$NGINX_CONF" -s reload
else
  echo "$PREFIX استارت nginx روی http://127.0.0.1:$PORT ..."
  "$NGINX" -p "$PROJECT_ROOT/opt/nginx" -c "$NGINX_CONF"
fi

sleep 1
CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/" || echo 000)"
echo "$PREFIX تأیید: HTTP $CODE از http://127.0.0.1:$PORT/"
echo "$PREFIX تست چندنخی: دو curl همزمان با & ... & wait باید همزمان پاسخ دهند (سند محیط گام ۶)."
