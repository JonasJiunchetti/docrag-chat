<?php

use App\Enums\DocumentFormat;
use App\Exceptions\DocumentProcessingFailed;
use App\Services\Processing\DocxExtractor;
use App\Services\Processing\PdfExtractor;
use App\Services\Processing\PlainTextExtractor;
use App\Services\Processing\TextExtractors;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

covers(DocxExtractor::class, PdfExtractor::class, PlainTextExtractor::class, TextExtractors::class);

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

it('returns empty text and no pages for an image-only PDF', function () {
    $result = (new PdfExtractor)->extract(documentFixture('image-only.pdf'));

    expect(trim(str_replace("\f", '', $result->text)))->toBe('')
        ->and($result->paginated)->toBeTrue()
        ->and($result->pages)->toBe(0);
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

it('drops a UTF-8 byte order mark and nothing else', function () {
    $path = tempnam(sys_get_temp_dir(), 'txt');
    file_put_contents($path, "\xEF\xBB\xBFHello \xEF\xBB\xBF world\n");

    try {
        expect((new PlainTextExtractor)->extract($path)->text)->toBe("Hello \xEF\xBB\xBF world\n");
    } finally {
        unlink($path);
    }
});

it('says so when the stored file is missing', function () {
    // The extractor silences file_get_contents on purpose; keep the runner from reporting that warning too.
    set_error_handler(fn () => true);

    try {
        expect(fn () => (new PlainTextExtractor)->extract(documentFixture('does-not-exist.txt')))
            ->toThrow(DocumentProcessingFailed::class, 'The stored file could not be read');
    } finally {
        restore_error_handler();
    }
});

/**
 * Builds a DOCX in memory-made temp file, extracts it and removes the file.
 *
 * @param  Closure(Section, PhpWord): void  $build
 */
function extractedDocx(Closure $build): string
{
    $word = new PhpWord;
    $build($word->addSection(), $word);

    $path = tempnam(sys_get_temp_dir(), 'docx');
    IOFactory::createWriter($word, 'Word2007')->save($path);

    try {
        return (new DocxExtractor)->extract($path)->text;
    } finally {
        unlink($path);
    }
}

it('puts one blank line between paragraphs, trims them and skips empty ones', function () {
    $text = extractedDocx(function (Section $section) {
        $section->addText('  First paragraph.  ');
        $section->addText('   ');
        $section->addText('');
        $section->addTextBreak();
        $section->addPageBreak();
        $section->addText('Second paragraph.');
    });

    expect($text)->toBe("First paragraph.\n\nSecond paragraph.");
});

it('skips elements that hold no plain text, such as a page number field', function () {
    $text = extractedDocx(function (Section $section) {
        $section->addText('Before.');
        $section->addPreserveText('Page {PAGE} of {NUMPAGES}');
        $section->addText('After.');
    });

    expect($text)->toBe("Before.\n\nAfter.");
});

it('joins the pieces of a text run without separators', function () {
    $text = extractedDocx(function (Section $section) {
        $run = $section->addTextRun();
        $run->addText('Hello ');
        $run->addText('wor');
        $run->addText('ld');
    });

    expect($text)->toBe('Hello world');
});

it('reads headings, whether they are plain text or a text run', function () {
    $text = extractedDocx(function (Section $section, PhpWord $word) {
        $word->addTitleStyle(1, ['bold' => true]);
        $section->addTitle('Plain heading', 1);
        $run = new TextRun;
        $run->addText('Run ');
        $run->addText('heading');
        $section->addTitle($run, 1);
        $section->addText('Body.');
    });

    expect($text)->toBe("Plain heading\n\nRun heading\n\nBody.");
});

it('writes a table row as cells joined by a bar, trimming cells and skipping empty cells and rows', function () {
    $text = extractedDocx(function (Section $section) {
        $table = $section->addTable();

        $row = $table->addRow();
        $row->addCell()->addText('  Padded  ');
        $row->addCell()->addText('');
        $row->addCell()->addText('Last');

        $row = $table->addRow();
        $row->addCell()->addText('');
        $row->addCell()->addText('   ');

        $cell = $table->addRow()->addCell();
        $cell->addText('One');
        $cell->addText('');
        $cell->addText('Two');
    });

    expect($text)->toBe("Padded | Last\n\nOne Two");
});

it('flattens a table nested in a cell into the cell text, skipping its empty cells', function () {
    $text = extractedDocx(function (Section $section) {
        $outer = $section->addTable()->addRow()->addCell();
        $outer->addText('Before');
        $inner = $outer->addTable();
        $row = $inner->addRow();
        $row->addCell()->addText('Inner A');
        $row->addCell()->addText('');
        $row->addCell()->addText('Inner B');
        $inner->addRow()->addCell()->addText('Inner C');
        $outer->addText('After');
    });

    expect($text)->toBe('Before Inner A Inner B Inner C After');
});
