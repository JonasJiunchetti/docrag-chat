<?php

namespace App\DataTransferObjects;

/**
 * The outcome of one `ai:smoke` check. The detail is safe to print: it never holds a key or a stack trace.
 */
final readonly class SmokeCheckResult
{
    public function __construct(public string $name, public bool $passed, public string $detail) {}
}
