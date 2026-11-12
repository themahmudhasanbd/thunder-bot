<?php

namespace App\Services\ThunderBot;

/** User-facing import failure with an HTTP status, machine code and context. */
class ProductImportException extends \RuntimeException
{
    public function __construct(
        string $message,
        int $status = 422,
        public readonly string $errorCode = 'import_failed',
        public readonly array $context = [],
    ) {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->getCode();
    }
}
