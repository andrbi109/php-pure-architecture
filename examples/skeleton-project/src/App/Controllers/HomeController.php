<?php

declare(strict_types=1);

namespace App\Controllers;

use Pure\Http\Request;
use Pure\Http\Response;

/** Controller نمونه — صفحات HTML با View دستی (سند C-33) */
final class HomeController
{
    public function index(Request $request): Response
    {
        $data = [
            'title' => 'Pure PHP Skeleton',
            'phpVersion' => PHP_VERSION,
            'extCount' => count(get_loaded_extensions()),
        ];
        return Response::html(view('home', $data));
    }
}

/** View دستی: include امن + layout + escape خودکار با e() */
function view(string $name, array $data = []): string
{
    extract($data, EXTR_SKIP); // متغیرها از data؛ برخورد با متغیرهای داخلی ناممکن
    ob_start();
    require __DIR__ . '/../views/' . str_replace(['..', '/'], '', $name) . '.php'; // بدون Path Traversal
    $content = (string) ob_get_clean();
    ob_start();
    require __DIR__ . '/../views/layout.php';
    return (string) ob_get_clean();
}
