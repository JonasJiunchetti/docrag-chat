<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The AI provider rejected the API key while serving a user request. Retrying can't fix it;
 * the message is safe to show to the user (specs/architecture.md "Retrieval").
 */
class AiProviderMisconfigured extends RuntimeException
{
    /** The provider's HTTP status, when it answered with one (for the log). */
    public ?int $status = null;

    public static function because(\Throwable $cause, ?int $status = null): self
    {
        $exception = new self('The AI service is not configured correctly. Ask the administrator to check it.', previous: $cause);
        $exception->status = $status;

        return $exception;
    }
}
