<?php

namespace App\Services\Processing;

use App\DataTransferObjects\Chunk;

/**
 * Splits text into overlapping passages, preferring paragraph, then sentence, then word boundaries.
 *
 * Works on UTF-8 bytes so cutting a long text stays linear. Splits happen only at ASCII whitespace or after
 * sentence punctuation, and the last-resort hard cut backs up to a character boundary, so no passage ever
 * holds half a character. Sizes are therefore in bytes, close to characters for English and Portuguese.
 */
class Chunker
{
    public function __construct(private readonly int $size = 1200, private readonly int $overlap = 200) {}

    public static function fromConfig(): self
    {
        return new self((int) config('documents.chunk_size'), (int) config('documents.chunk_overlap'));
    }

    /**
     * @param  bool  $paginated  form feeds mark page boundaries (PDF); each chunk then records its starting page
     * @return list<Chunk>
     */
    public function chunk(string $text, bool $paginated = false): array
    {
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);

        // Page starts, as byte offsets into the text (each form feed becomes a newline of the same length).
        $pageStarts = [0];
        if ($paginated) {
            $offset = 0;
            while (($found = strpos($text, "\f", $offset)) !== false) {
                $pageStarts[] = $found + 1;
                $offset = $found + 1;
            }
        }
        $text = str_replace("\f", "\n", $text);

        $length = strlen($text);
        $chunks = [];
        $start = 0;
        $page = 0; // index into $pageStarts

        while ($start < $length) {
            // Skip leading whitespace so a chunk starts on content (and its page is the page of that content).
            $start += strspn($text, " \t\n", $start);
            if ($start >= $length) {
                break;
            }

            $end = $this->end($text, $start, $length);

            $content = trim(substr($text, $start, $end - $start));
            if ($content !== '') {
                while (isset($pageStarts[$page + 1]) && $pageStarts[$page + 1] <= $start) {
                    $page++;
                }
                $chunks[] = new Chunk(count($chunks), $content, $paginated ? $page + 1 : null);
            }

            if ($end >= $length) {
                break;
            }

            $start = $this->nextStart($text, $start, $end);
        }

        return $chunks;
    }

    private function end(string $text, int $start, int $length): int
    {
        $limit = $start + $this->size;
        if ($limit >= $length) {
            return $length;
        }

        // Only look for a boundary in the second half, so chunks don't shrink to a few words.
        $window = substr($text, $start, $this->size);
        $minimum = intdiv($this->size, 2);

        $cut = strrpos($window, "\n\n");
        if ($cut !== false && $cut >= $minimum) {
            return $start + $cut;
        }

        $cut = $this->lastSentenceEnd($window);
        if ($cut !== null && $cut >= $minimum) {
            return $start + $cut;
        }

        if (preg_match('/.*[ \t\n]/s', $window, $m) === 1 && strlen($m[0]) - 1 >= $minimum) {
            return $start + strlen($m[0]) - 1;
        }

        // One word longer than the target: hard cut, backing up to a character boundary.
        $end = $limit;
        while ($end > $start + 1 && (ord($text[$end]) & 0xC0) === 0x80) {
            $end--;
        }

        return $end;
    }

    private function lastSentenceEnd(string $window): ?int
    {
        if (preg_match_all('/(?:[.!?]|\xE2\x80\xA6)["\')\]]*(?=\s)/', $window, $m, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }

        $last = end($m[0]);

        return $last[1] + strlen($last[0]);
    }

    private function nextStart(string $text, int $start, int $end): int
    {
        $next = max($start + 1, $end - $this->overlap);

        // Never start inside a word: move on to the next whitespace.
        while ($next < $end && ! ctype_space($text[$next])) {
            $next++;
        }

        return max($next, $start + 1);
    }
}
