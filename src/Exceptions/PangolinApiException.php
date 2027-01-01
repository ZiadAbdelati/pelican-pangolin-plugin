<?php

namespace ZiadAbdelati\PangolinSync\Exceptions;

use RuntimeException;
use Throwable;

class PangolinApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $responseBody
     */
    public function __construct(
        string $message,
        private readonly int $statusCode = 0,
        private readonly ?array $responseBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getResponseBody(): ?array
    {
        return $this->responseBody;
    }

    public function isNotFound(): bool
    {
        return $this->statusCode === 404;
    }

    public function isConflict(): bool
    {
        return $this->statusCode === 409;
    }

    public function isForbidden(): bool
    {
        return $this->statusCode === 403;
    }
}
