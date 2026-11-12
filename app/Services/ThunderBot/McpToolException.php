<?php

namespace App\Services\ThunderBot;

/**
 * An error inside MCP tool dispatch, carrying both the JSON-RPC error code
 * and the underlying REST status so clients can switch on either.
 */
class McpToolException extends \RuntimeException
{
    public function __construct(
        public readonly int $jsonRpcCode,
        string $message,
        public readonly int $restCode = 500,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }
}
