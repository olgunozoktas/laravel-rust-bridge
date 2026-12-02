<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Enums;

use Olgun\RustBridge\Exceptions\NativeExtensionException;

enum BackendMode: string
{
    case Auto = 'auto';
    case Native = 'native';
    case Php = 'php';

    public static function fromConfig(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_string($value)) {
            $mode = self::tryFrom(strtolower(trim($value)));
            if ($mode !== null) {
                return $mode;
            }
        }

        throw NativeExtensionException::invalidMode(is_scalar($value) ? (string) $value : get_debug_type($value));
    }
}
