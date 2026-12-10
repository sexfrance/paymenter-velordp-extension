<?php

namespace Paymenter\Extensions\Servers\VeloRDP\Support;

/**
 * A refused or failed call to the VeloRDP API.
 *
 * The message is the API's own plain-English message (safe to show to an
 * admin, and worded so it can be shown to a client), or a short description
 * of a network failure. getErrorCode() is the API's stable error code, such
 * as "insufficient_balance"; branch on that, never on the message.
 */
final class ApiException extends \RuntimeException
{
    /** @var int HTTP status, 0 when no answer came back */
    private $status;

    /** @var string */
    private $errorCode;

    /** @var int|null seconds, from a Retry-After header */
    private $retryAfter;

    public function __construct(string $message, int $status = 0, string $errorCode = 'network_error', ?int $retryAfter = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->retryAfter = $retryAfter;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    /** True when nothing reached VeloRDP or no answer came back. */
    public function isNetworkError(): bool
    {
        return $this->status === 0;
    }
}
