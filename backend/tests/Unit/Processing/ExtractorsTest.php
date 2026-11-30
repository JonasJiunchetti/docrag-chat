<?php

use App\Enums\DocumentFormat;
use App\Exceptions\DocumentProcessingFailed;
use App\Services\Processing\DocxExtractor;
use App\Services\Processing\PdfExtractor;
use App\Services\Processing\PlainTextExtractor;
use App\Services\Processing\TextExtractors;

function documentFixture(string $name): string
{
    return __DIR__.'/../../Fixtures/documents/'.$name;
}

it('picks an extractor by format', function () {
    $extractors = new TextExtractors;

    expect($extractors->for(DocumentFormat::Pdf))->toBeInstanceOf(PdfExtractor::class)
        ->and($extractors->for(DocumentFormat::Docx))->toBeInstanceOf(DocxExtractor::class)
        ->and($extractors->for(DocumentFormat::Txt))->toBeInstanceOf(PlainTextExtractor::class)
        ->and($extractors->for(DocumentFormat::Md))->toBeInstanceOf(PlainTextExtractor::class);
});

it('extracts the text layer of a PDF and keeps page boundaries', function () {
    $result = (new PdfExtractor)->extract(documentFixture('text.pdf'));

    expect($result->text)->toContain('Quarterly report: revenue grew by twelve percent.')
        ->and($result->paginated)->toBeTrue()
        ->and($result->pages)->toBe(1);

    $multi = (new PdfExtractor)->extract(documentFixture('multipage.pdf'));
    expect($multi->pages)->toBe(3)
        ->and(explode("\f", $multi->text)[1])->toContain('Page two covers vacation policy.');
});

it('keeps page numbers true when the first page has no text', function () {
    $result = (new PdfExtractor)->extract(documentFixture('cover-then-text.pdf'));

    expect($result->text)->toStartWith("\f")
        ->and(explode("\f", $result->text)[1])->toContain('Body text starts on the second page.')
        ->and($result->pages)->toBe(2);
});

it('returns empty text for an image-only PDF', function () {
    expect(trim(str_replace("\f", '', (new PdfExtractor)->extract(documentFixture('image-only.pdf'))->text)))->toBe('');
});

it('rejects a corrupt PDF with a readable reason', function () {
    expect(fn () => (new PdfExtractor)->extract(documentFixture('corrupt.pdf')))
        ->toThrow(DocumentProcessingFailed::class, 'This PDF could not be read');
});

it('extracts paragraphs and table text from a DOCX in reading order', function () {
    $text = (new DocxExtractor)->extract(documentFixture('table.docx'))->text;

    expect($text)->toContain('Employee handbook')
        ->and($text)->toContain('Benefit | Allowance')
        ->and($text)->toContain('Meal voucher | Thirty reais per day');

    expect(strpos($text, 'Welcome to the company'))->toBeLessThan(strpos($text, 'Benefit'))
        ->and(strpos($text, 'Thirty reais'))->toBeLessThan(strpos($text, 'Closing paragraph'));
});

it('rejects a corrupt DOCX with a readable reason', function () {
    expect(fn () => (new DocxExtractor)->extract(documentFixture('corrupt.docx')))
        ->toThrow(DocumentProcessingFailed::class, 'This Word document could not be read');
});

it('reads UTF-8 text with accents and Markdown as-is', function () {
    $extractor = new PlainTextExtractor;

    expect($extractor->extract(documentFixture('accents.txt'))->text)->toContain('Política de férias', 'coração')
        ->and($extractor->extract(documentFixture('notes.md'))->text)->toContain('# Onboarding', '**handbook**');
});

it('rejects invalid UTF-8 text', function () {
    expect(fn () => (new PlainTextExtractor)->extract(documentFixture('invalid-utf8.txt')))
        ->toThrow(DocumentProcessingFailed::class, 'not valid UTF-8');
});
