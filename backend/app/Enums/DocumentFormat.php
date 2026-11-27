<?php

namespace App\Enums;

/**
 * Accepted upload formats (docs/foundations.md Part B "Document text extraction").
 * A file is accepted only when its extension and its detected MIME type agree.
 */
enum DocumentFormat: string
{
    case Pdf = 'pdf';
    case Docx = 'docx';
    case Txt = 'txt';
    case Md = 'md';

    public static function fromExtension(string $extension): ?self
    {
        return self::tryFrom(mb_strtolower($extension));
    }

    /**
     * @return list<string>
     */
    public function mimeTypes(): array
    {
        return match ($this) {
            self::Pdf => ['application/pdf'],
            // finfo reports a DOCX as Word or, depending on the zip layout, as a plain zip.
            self::Docx => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            // finfo reports Markdown as text/plain.
            self::Txt, self::Md => ['text/plain', 'text/markdown'],
        };
    }

    public function accepts(?string $mimeType): bool
    {
        return in_array($mimeType, $this->mimeTypes(), true);
    }
}
