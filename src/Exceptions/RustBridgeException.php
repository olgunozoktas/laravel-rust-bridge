<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Exceptions;

use RuntimeException;
use Throwable;

class RustBridgeException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $contextData
     */
    public function __construct(
        string $message,
        private readonly array $contextData = [],
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->contextData;
    }
}
