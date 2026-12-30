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
    private static ?Closure $bindingDefinitionComparator = null;

    /** @var (Closure(Container, Container, string): bool)|null */
    private static ?Closure $extenderComparator = null;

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
     * Returns `true` when `$sandbox` replaces the lazy binding (`bind()`, `singleton()`, `scoped()`)
     * or alias for `$abstract` relative to `$root`, ignoring extenders — without invoking any closure.
     */
    public static function hasDistinctBindingDefinition(Application $sandbox, Application $root, string $abstract): bool
    {
        if ($sandbox === $root) {
            return false;
        }

        if ($sandbox instanceof Container && $root instanceof Container) {
            self::$bindingDefinitionComparator ??= Closure::bind(
                static function (Container $sandboxContainer, Container $rootContainer, string $key): bool {
                    $sandboxAlias = $sandboxContainer->getAlias($key);
                    $rootAlias = $rootContainer->getAlias($key);
                    if ($sandboxAlias !== $rootAlias) {
                        return true;
                    }

                    $sandboxBinding = $sandboxContainer->bindings[$sandboxAlias] ?? $sandboxContainer->bindings[$key] ?? null;
                    $rootBinding = $rootContainer->bindings[$rootAlias] ?? $rootContainer->bindings[$key] ?? null;

                    return $sandboxBinding !== $rootBinding;
                },
                null,
                Container::class,
            );

            return (self::$bindingDefinitionComparator)($sandbox, $root, $abstract);
        }

        return false;
    }

    /**
     * Returns `true` when `$sandbox` registers container extenders (`extend()`) for `$abstract`
     * that differ from `$root`'s extenders — without invoking any closure.
     */
    public static function hasDistinctExtenders(Application $sandbox, Application $root, string $abstract): bool
    {
        if ($sandbox === $root) {
            return false;
        }

        if ($sandbox instanceof Container && $root instanceof Container) {
            self::$extenderComparator ??= Closure::bind(
                static function (Container $sandboxContainer, Container $rootContainer, string $key): bool {
                    $sandboxAlias = $sandboxContainer->getAlias($key);
                    $rootAlias = $rootContainer->getAlias($key);

                    $sandboxExtenders = $sandboxContainer->extenders[$sandboxAlias] ?? [];
                    $rootExtenders = $rootContainer->extenders[$rootAlias] ?? [];

                    return $sandboxExtenders !== $rootExtenders;
                },
                null,
                Container::class,
            );

            return (self::$extenderComparator)($sandbox, $root, $abstract);
        }

        return false;
    }

    /** @var (Closure(Container, string): bool)|null */
    private static ?Closure $extenderPresenceReader = null;

    /**
     * Returns `true` when `$container` has any container extenders (`extend()`) registered for `$abstract`
     * (including boot-time root extenders inherited by an Octane sandbox) — without invoking any closure.
     */
    public static function hasAnyExtenders(Application $container, string $abstract): bool
    {
        if ($container instanceof Container) {
            self::$extenderPresenceReader ??= Closure::bind(
                static function (Container $c, string $key): bool {
                    $alias = $c->getAlias($key);

                    return ! empty($c->extenders[$alias]);
                },
                null,
                Container::class,
            );

            return (self::$extenderPresenceReader)($container, $abstract);
        }

        return false;
    }

    /** @var (Closure(Container, string): ?Closure)|null */
    private static ?Closure $bindingClosureReader = null;

    /**
     * Returns the registered lazy binding concrete Closure for `$abstract` (if any) without
     * invoking it. Returns `null` when `$abstract` has no lazy binding (e.g., `instance()`).
     */
    public static function bindingClosure(Application $container, string $abstract): ?Closure
    {
        if ($container instanceof Container) {
            self::$bindingClosureReader ??= Closure::bind(
                static function (Container $c, string $key): ?Closure {
                    $alias = $c->getAlias($key);
                    $binding = $c->bindings[$alias] ?? $c->bindings[$key] ?? null;
                    $concrete = is_array($binding) ? ($binding['concrete'] ?? null) : null;

                    return $concrete instanceof Closure ? $concrete : null;
                },
                null,
                Container::class,
            );

            return (self::$bindingClosureReader)($container, $abstract);
        }

        return null;
    }

    /**
     * Returns `true` when `$sandbox` defines a lazy binding (`bind()`, `singleton()`, `scoped()`),
     * alias, or extender for `$abstract` that differs from `$root`'s binding — without ever invoking
     * any binding closure.
     */
    public static function hasDistinctBinding(Application $sandbox, Application $root, string $abstract): bool
    {
        return self::hasDistinctBindingDefinition($sandbox, $root, $abstract)
            || self::hasDistinctExtenders($sandbox, $root, $abstract);
    }
}
