<?php

declare(strict_types=1);

/** Helperهای View — Escape خودکار با htmlspecialchars(ENT_QUOTES, 'UTF-8') (سند C-33، S-23) */

/** Escape متن برای HTML body و attribute (با نقل‌قول) */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Escape برای URL در href/src (رفع F10: سه‌نقطه‌ی مرده هر دو شاخه یکسان بود) */
function e_url(string $url): string
{
    // در attribute فقط کاراکترهای HTML-خطرناک escape می‌شوند؛ ساختار URL (‎/ : ? &‎) حفظ می‌ماند
    // و & به &amp; تبدیل می‌شود (درست برای HTML). برای مقادیر کاملاً دلخواه در مسیر،
    // اول rawurlencode و بعد e() — سند S-23.
    return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

/** Escape برای JS درون <script> */
function e_js(mixed $value): string
{
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?: 'null';
}
