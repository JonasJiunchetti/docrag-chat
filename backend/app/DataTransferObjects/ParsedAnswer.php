<?php

namespace App\DataTransferObjects;

/**
 * A generated answer after its [n] markers were checked and renumbered.
 */
final readonly class ParsedAnswer
{
    /**
     * @param  list<Citation>  $citations  numbered 1..m in order of first appearance
     */
    public function __construct(public string $text, public array $citations, public bool $notFound) {}
}
