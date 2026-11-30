<?php

namespace App\Services\Processing;

use App\Exceptions\DocumentProcessingFailed;
use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\Element\Title;
use PhpOffice\PhpWord\IOFactory;
use Throwable;

/**
 * Paragraph text plus the text of tables, in reading order. Headers, footers, images and comments are skipped.
 */
class DocxExtractor implements TextExtractor
{
    public function extract(string $path): ExtractedText
    {
        try {
            $document = IOFactory::load($path, 'Word2007');

            $blocks = [];
            foreach ($document->getSections() as $section) {
                foreach ($section->getElements() as $element) {
                    $this->collect($element, $blocks);
                }
            }
        } catch (Throwable $e) {
            throw new DocumentProcessingFailed(
                'This Word document could not be read. It may be corrupt or not a valid .docx file.',
                previous: $e,
            );
        }

        return new ExtractedText(implode("\n\n", $blocks));
    }

    /**
     * @param  list<string>  $blocks
     */
    private function collect(AbstractElement $element, array &$blocks): void
    {
        if ($element instanceof Table) {
            foreach ($element->getRows() as $row) {
                $cells = [];
                foreach ($row->getCells() as $cell) {
                    $cellText = trim(implode(' ', array_filter($this->textOfChildren($cell))));
                    if ($cellText !== '') {
                        $cells[] = $cellText;
                    }
                }
                if ($cells !== []) {
                    $blocks[] = implode(' | ', $cells);
                }
            }

            return;
        }

        $text = $this->textOf($element);
        if (trim($text) !== '') {
            $blocks[] = trim($text);
        }
    }

    /**
     * @return list<string>
     */
    private function textOfChildren(AbstractContainer $container): array
    {
        $texts = [];
        foreach ($container->getElements() as $child) {
            $texts[] = $child instanceof Table
                ? implode(' ', array_filter($this->tableTexts($child)))
                : $this->textOf($child);
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private function tableTexts(Table $table): array
    {
        $texts = [];
        foreach ($table->getRows() as $row) {
            foreach ($row->getCells() as $cell) {
                array_push($texts, ...$this->textOfChildren($cell));
            }
        }

        return $texts;
    }

    private function textOf(AbstractElement $element): string
    {
        if ($element instanceof Title) {
            /** @var string|TextRun $title */
            $title = $element->getText();

            return is_string($title) ? $title : $this->textOf($title);
        }

        if ($element instanceof AbstractContainer) {
            // A text run or list item: its pieces belong to one paragraph.
            return implode('', $this->textOfChildren($element));
        }

        if (method_exists($element, 'getText')) {
            $text = $element->getText();

            return is_string($text) ? $text : '';
        }

        return '';
    }
}
