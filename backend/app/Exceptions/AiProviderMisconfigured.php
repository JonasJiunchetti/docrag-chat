<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The AI provider rejected the API key while serving a user request. Retrying can't fix it;
 * the message is safe to show to the user (specs/architecture.md "Retrieval").
 */
class AiProviderMisconfigured extends RuntimeException
{
    public static function because(\Throwable $cause): self
    {
        return new self('The AI service is not configured correctly. Ask the administrator to check it.', previous: $cause);
    }
}
