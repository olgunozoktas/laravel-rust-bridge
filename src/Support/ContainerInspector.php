<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;

/**
 * Inspects currently live shared instances in a Laravel Container without triggering
 * lazy factory instantiation (even after forgetInstance() leaves Container::$resolved set).
 *
 * @internal
 */
final class ContainerInspector
{
    /** @var (Closure(Container, string): ?object)|null */
    private static ?Closure $reader = null;

    /** @var (Closure(Container, Container, string): bool)|null */
    private static ?Closure $bindingComparator = null;

    /**
     * Returns the currently live shared instance for `$abstract` if one exists in `$container`,
     * or `null` without ever invoking binding closures.
     */
    public static function sharedInstance(Application $container, string $abstract): ?object
    {
        if ($container instanceof Container) {
            self::$reader ??= Closure::bind(
                static function (Container $c, string $key): ?object {
                    $resolvedKey = $c->getAlias($key);
                    $instance = $c->instances[$resolvedKey] ?? $c->instances[$key] ?? null;

                    return is_object($instance) ? $instance : null;
                },
                null,
                Container::class,
            );

            return (self::$reader)($container, $abstract);
        }

        if (! $container->resolved($abstract)
            || ! method_exists($container, 'isShared')
            || ! $container->isShared($abstract)) {
            return null;
        }

        $instance = $container->make($abstract);

        return is_object($instance) ? $instance : null;
    }

    /**
     * Returns `true` when `$sandbox` defines a lazy binding (`bind()`, `singleton()`, `scoped()`),
     * alias, or extender for `$abstract` that differs from `$root`'s binding — without ever invoking
     * any binding closure.
     */
    public static function hasDistinctBinding(Application $sandbox, Application $root, string $abstract): bool
    {
        if ($sandbox === $root) {
            return false;
        }

        if ($sandbox instanceof Container && $root instanceof Container) {
            self::$bindingComparator ??= Closure::bind(
                static function (Container $sandboxContainer, Container $rootContainer, string $key): bool {
                    $sandboxAlias = $sandboxContainer->getAlias($key);
                    $rootAlias = $rootContainer->getAlias($key);
                    if ($sandboxAlias !== $rootAlias) {
                        return true;
                    }

                    $sandboxBinding = $sandboxContainer->bindings[$sandboxAlias] ?? $sandboxContainer->bindings[$key] ?? null;
                    $rootBinding = $rootContainer->bindings[$rootAlias] ?? $rootContainer->bindings[$key] ?? null;
                    if ($sandboxBinding !== $rootBinding) {
                        return true;
                    }

                    $sandboxExtenders = $sandboxContainer->extenders[$sandboxAlias] ?? [];
                    $rootExtenders = $rootContainer->extenders[$rootAlias] ?? [];

                    return $sandboxExtenders !== $rootExtenders;
                },
                null,
                Container::class,
            );

            return (self::$bindingComparator)($sandbox, $root, $abstract);
        }

        return false;
    }
}
