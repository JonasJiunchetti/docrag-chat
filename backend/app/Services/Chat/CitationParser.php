<?php

namespace App\Services\Chat;

use App\DataTransferObjects\Citation;
use App\DataTransferObjects\ParsedAnswer;
use App\DataTransferObjects\Passage;

/**
 * Turns the model's [n] markers into citations (specs/architecture.md "Chat and conversations"). Some models
 * cite with full-width brackets instead, such as 【3】 or 【3†source】; those count the same.
 * Only markers that point at a passage that was sent count. They are renumbered 1..m in order of
 * first appearance and the text is rewritten to ASCII [n] to match; markers that point nowhere are removed.
 * An answer with no valid marker is "not found".
 */
class CitationParser
{
    /** [3], [1, 2] or [1,2]; not a Markdown link such as [1](url). Also 【3】, 【1, 2】 and 【3†source】. */
    private const MARKER = '/[ \t]*(?|\[(\d+(?:\s*,\s*\d+)*)\](?!\()|【(\d+(?:\s*,\s*\d+)*)(?:†[^】]*)?】)/u';

    /**
     * @param  list<Passage>  $sent  passage n is $sent[n - 1]
     */
    public function parse(string $text, array $sent): ParsedAnswer
    {
        /** @var array<int, int> $renumbered old number => new number */
        $renumbered = [];

        $rewritten = preg_replace_callback(self::MARKER, function (array $match) use ($sent, &$renumbered): string {
            $markers = '';
            foreach (preg_split('/\s*,\s*/', $match[1]) ?: [] as $number) {
                $old = (int) $number;
                if ($old < 1 || $old > count($sent)) {
                    continue;
                }
                $new = $renumbered[$old] ??= count($renumbered) + 1;
                $marker = "[{$new}]";
                if (! str_contains($markers, $marker)) {
                    $markers .= $marker;
                }
            }

            if ($markers === '') {
                return '';
            }

            $leading = substr($match[0], 0, strspn($match[0], " \t"));

            return $leading.$markers;
        }, $text);

        $citations = [];
        foreach ($renumbered as $old => $new) {
            $passage = $sent[$old - 1];
            $citations[] = new Citation($new, $passage->documentId, $passage->documentName, $passage->page, $passage->content);
        }

        return new ParsedAnswer(trim($rewritten ?? $text), $citations, $citations === []);
    }
}
