<?php

namespace Pterodactyl\Services\Ai;

class AiProviderException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
