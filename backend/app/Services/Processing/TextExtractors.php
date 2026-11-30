<?php

namespace App\Services\Processing;

use App\Enums\DocumentFormat;

class TextExtractors
{
    public function for(DocumentFormat $format): TextExtractor
    {
        return match ($format) {
            DocumentFormat::Pdf => new PdfExtractor,
            DocumentFormat::Docx => new DocxExtractor,
            DocumentFormat::Txt, DocumentFormat::Md => new PlainTextExtractor,
        };
    }
}
