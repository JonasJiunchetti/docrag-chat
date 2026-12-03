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
    public static function because(\Throwable $cause): self
    {
        return new self('The AI service is temporarily unavailable. Please try again in a minute.', previous: $cause);
    }
}
