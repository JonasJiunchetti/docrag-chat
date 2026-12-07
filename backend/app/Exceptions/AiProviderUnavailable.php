<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The AI provider failed temporarily (rate limit, 5xx, network) while serving a user request.
 * Never retried inside the request; the message is safe to show to the user
 * (specs/architecture.md "Retrieval").
 */
class AiProviderUnavailable extends RuntimeException
{
    /** The provider's HTTP status, when it answered with one (for the log). */
    public ?int $status = null;

    public static function because(\Throwable $cause, ?int $status = null): self
    {
        $exception = new self('The AI service is temporarily unavailable. Please try again in a minute.', previous: $cause);
        $exception->status = $status;

        return $exception;
    }
}
