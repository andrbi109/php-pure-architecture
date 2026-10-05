<?php
declare(strict_types=1);

/**
 * اتوبوس فرمان (Command Bus) — ارسال فرمان به handler ثبت‌شده با پشتیبانی میان‌افزار
 * استفاده:
 *   final class CreateUser { public function __construct(public readonly string $name) {} }
 *   $bus = new CommandBus();
 *   $bus->register(CreateUser::class, function (CreateUser $c) use ($repo) {
 *       return $repo->insert($c->name);
 *   });
 *   $bus->pipe(function (object $cmd, callable $next) use ($logger) {
 *       $logger->info('command', [$cmd::class]); // میان‌افزار: لاگ/تراکنش/اعتبارسنجی
 *       return $next($cmd);
 *   });
 *   $id = $bus->dispatch(new CreateUser('ali'));
 * handler می‌تواند callable یا شیء دارای متد handle(object $command) باشد؛
 * اگر فرمان ثبت نشده باشد RuntimeException پرتاب می‌شود.
 */

namespace Pure\Bus;

use RuntimeException;

final class CommandBus
{
    /** @var array<string, callable|object> نگاشت کلاس فرمان به اجراکننده */
    private array $handlers = [];

    /** @var list<callable> میان‌افزارها به‌ترتیب ثبت */
    private array $middleware = [];

    /** ثبت اجراکننده برای یک کلاس فرمان (آخرین ثبت جایگزین می‌شود) */
    public function register(string $commandClass, callable|object $handler): void
    {
        $this->handlers[$commandClass] = $handler;
    }

    /** افزودن میان‌افزار با امضای fn(object $command, callable $next): mixed */
    public function pipe(callable $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    /** ارسال فرمان؛ میان‌افزارها به‌صورت زنجیره‌ای حول اجرا قرار می‌گیرند */
    public function dispatch(object $command): mixed
    {
        $chain = fn(object $cmd): mixed => $this->invoke($cmd);
        foreach (array_reverse($this->middleware) as $mw) {
            $next = $chain;
            $chain = static fn(object $cmd): mixed => $mw($cmd, $next);
        }
        return $chain($command);
    }

    /** یافتن و اجرای handler متناظر با فرمان */
    private function invoke(object $command): mixed
    {
        $class = $command::class;
        if (!array_key_exists($class, $this->handlers)) {
            throw new RuntimeException('no handler registered for command: ' . $class);
        }
        $handler = $this->handlers[$class];
        if (is_object($handler) && !is_callable($handler)) {
            if (!method_exists($handler, 'handle')) {
                throw new RuntimeException('handler object must define handle(): ' . $class);
            }
            return $handler->handle($command);
        }
        return $handler($command);
    }
}
