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
}
