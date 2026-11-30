<?php

namespace App\Services\Processing;

use App\Exceptions\DocumentProcessingFailed;
use Spatie\PdfToText\Pdf;
use Throwable;

/**
 * pdftotext (poppler-utils) emits a form feed after every page, which the chunker uses to record pages.
 * Spatie's wrapper trims the output, which also drops the form feeds of leading blank pages (a cover that is
 * only an image); those are put back so page numbers stay true.
 */
class PdfExtractor implements TextExtractor
{
    private const OPTIONS = ['-enc UTF-8'];

    public function extract(string $path): ExtractedText
    {
        try {
            $text = Pdf::getText($path, options: self::OPTIONS);

            if ($text !== '') {
                $text = str_repeat("\f", $this->leadingBlankPages($path)).$text;
            }
        } catch (Throwable $e) {
            throw new DocumentProcessingFailed(
                'This PDF could not be read. It may be corrupt or protected by a password.',
                previous: $e,
            );
        }

        return new ExtractedText($text, paginated: true, pages: $text === '' ? 0 : substr_count($text, "\f") + 1);
    }

    private function leadingBlankPages(string $path): int
    {
        for ($page = 1; ; $page++) {
            if (Pdf::getText($path, options: [...self::OPTIONS, "-f {$page}", "-l {$page}"]) !== '') {
                return $page - 1;
            }
        }
    }
}
