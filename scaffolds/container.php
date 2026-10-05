<?php

declare(strict_types=1);

/**
 * Pure\Core\Container — DI Container دستی (سند C-24)
 *
 * قابلیت: ثبت Factory، Singleton (lazy)، Autowiring سبک با Reflection، resolving interface.
 * هشدار حافظه (سند L-01): در Long-running فقط WeakMap برای کش Reflection استفاده می‌شود؛
 * خود نمونه‌های singleton نگه داشته می‌شوند چون Container مالک آن‌هاست.
 */
namespace Pure\Core;

use ReflectionClass;
use ReflectionNamedType;
use WeakMap;
use Closure;

final class Container
{
    /** @var array<string, Closure> id => factory */
    private array $factories = [];
    /** @var array<string, object> id => نمونه‌ی ساخته‌شده (singleton) */
    private array $instances = [];
    /** @var array<string, bool> id => singleton? */
    private array $isShared = [];
    /** @var WeakMap<ReflectionClass, array<string,array{param:ReflectionParameter,type:ReflectionNamedType|null}>> کش Reflection — نگاشت نام‌محور (رفع F8) */
    private WeakMap $ctorCache;
    /** @var array<string,bool> تشخیص حلقه در Autowiring */
    private array $resolving = [];

    public function __construct()
    {
        $this->ctorCache = new WeakMap();
    }

    /** ثبت factory: هر get() یک نمونه‌ی تازه می‌سازد */
    public function bind(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        $this->isShared[$id] = false;
        unset($this->instances[$id]);
    }

    /** ثبت singleton: یک نمونه‌ی مشترک (lazy — فقط در اولین get ساخته می‌شود) */
    public function singleton(string $id, Closure $factory): void
    {
        $this->bind($id, $factory);
        $this->isShared[$id] = true;
    }

    /** ثبت نمونه‌ی آماده (مثلاً اتصال PDO یا Config) */
    public function instance(string $id, object $object): void
    {
        $this->instances[$id] = $object;
        $this->isShared[$id] = true;
    }

    /** اتصال interface به پیاده‌سازی (برای Port/Adapter — سند A-04) */
    public function alias(string $abstract, string $concrete): void
    {
        $this->singleton($abstract, fn (self $c) => $c->get($concrete));
    }

    /** حل سرویس: نمونه‌ی ثبت‌شده → Autowiring */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) { return $this->instances[$id]; }
        if (isset($this->factories[$id])) {
            $obj = ($this->factories[$id])($this);
            if ($this->isShared[$id]) { $this->instances[$id] = $obj; }
            return $obj;
        }
        if (class_exists($id)) { return $this->autowire($id); }
        throw new \RuntimeException("container: no entry for '{$id}'");
    }

    public function has(string $id): bool
    { return isset($this->instances[$id]) || isset($this->factories[$id]) || class_exists($id); }

    /** Autowiring سبک: constructor تایپ‌دار را از خود Container حل می‌کند */
    private function autowire(string $class): object
    {
        if (isset($this->resolving[$class])) {
            throw new \RuntimeException("circular dependency while resolving {$class}");
        }
        $this->resolving[$class] = true;
        try {
            $ref = new ReflectionClass($class);
            if (!$ref->isInstantiable()) { throw new \RuntimeException("{$class} is not instantiable"); }
            $ctor = $ref->getConstructor();
            if ($ctor === null) { return new $class(); }
            $args = [];
            // کش پارامترها با WeakMap تا Reflection دوباره تکرار نشود (P-05).
            // نگاشت نام‌محور: ReflectionParameter در کنار تایپ ذخیره می‌شود تا حل
            // مقدار پیش‌فرض/Union بدون جست‌وجوی رشته‌ای روی آرایه‌ی عددی ممکن باشد (رفع F8).
            $params = $this->ctorCache[$ref] ??= (function () use ($ctor) {
                $out = [];
                foreach ($ctor->getParameters() as $p) {
                    $t = $p->getType();
                    $out[$p->getName()] = [
                        'param' => $p,
                        'type' => ($t instanceof ReflectionNamedType && !$t->isBuiltin()) ? $t : null,
                    ];
                }
                return $out;
            })();
            foreach ($params as $name => $entry) {
                if ($entry['type'] !== null) { $args[] = $this->get($entry['type']->getName()); continue; }
                // بدون تایپ کلاس (یا Union): اگر مقدار پیش‌فرض هست استفاده، وگرنه خطای شفاف
                if ($entry['param']->isDefaultValueAvailable()) { $args[] = $entry['param']->getDefaultValue(); continue; }
                throw new \RuntimeException("cannot resolve \${$name} for {$class}");
            }
            return $ref->newInstanceArgs($args);
        } finally {
            unset($this->resolving[$class]);
        }
    }
}
