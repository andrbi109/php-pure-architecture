<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Models\UserStatus;
use App\Repositories\UserRepository;
use Pure\Http\Request;
use Pure\Http\Response;

/**
 * UserController — نمایش لیست/جزئیات کاربران با Repository با PDO.
 * اگر دیتابیس در sandbox موجود نبود، صفحه با پیام شفاف دمو را نشان می‌دهد.
 */
final class UserController
{
    public function __construct(private readonly ?UserRepository $repo) {}

    public function index(Request $request): Response
    {
        if ($this->repo === null) {
            return Response::html(view('users', ['users' => [], 'notice' => 'دیتابیس در دسترس نیست — سند محیط، گام ۲/۴ را اجرا کن.']));
        }
        $users = $this->repo->findActive();
        return Response::html(view('users', ['users' => $users, 'notice' => null]));
    }

    public function show(Request $request, array $params): Response
    {
        if ($this->repo === null) {
            return Response::json(['error' => 'db_unavailable'], 503);
        }
        $user = $this->repo->find((int) $params['id']);
        if ($user === null) {
            return Response::json(['error' => 'not_found'], 404);
        }
        return Response::json([
            'id' => $user->id,
            'name' => $user->name,
            'status' => $user->status->value,
            'created_at' => $user->createdAt->format('c'),
        ]);
    }

    /**
     * API: ساخت کاربر (POST /api/users) — اعتبارسنجی با Validator + هش رمز (نمونه‌ی امن).
     * رفع F12: بدنه‌ی JSON فقط یک‌بار parse می‌شود؛ JSON نامعتبر → 400 (نه 500 هدایت‌نشده).
     * CSRF: توسط CsrfMiddleware در front controller پوشش داده می‌شود (سند S-24).
     */
    public function store(Request $request): Response
    {
        if ($this->repo === null) {
            return Response::json(['error' => 'db_unavailable'], 503);
        }
        try {
            $body = $request->json(); // یک‌بار parse؛ بارهای بعدی از همین متغیر خوانده می‌شوند
        } catch (\JsonException | \RuntimeException) {
            return Response::json(['error' => 'invalid_json_body'], 400);
        }
        $v = (new \Pure\Validation\Validator())->rules([
            'name' => 'required|min:2',
            'email' => 'required|email',
        ]);
        if (!$v->validate($body)) {
            return Response::json(['errors' => $v->firstErrors()], 422);
        }
        $user = new User(
            name: (string) $body['name'],
            email: (string) $body['email'],
            status: UserStatus::Active,
        );
        $id = $this->repo->save($user);
        return Response::json(['id' => $id, 'created' => true], 201);
    }
}
