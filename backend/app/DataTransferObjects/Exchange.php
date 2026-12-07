<?php

namespace App\DataTransferObjects;

/**
 * One earlier question of a conversation and the answer it got.
 */
final readonly class Exchange
{
    public function __construct(public string $question, public string $answer) {}
}
