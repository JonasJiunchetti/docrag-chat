<?php

namespace Tests\Support;

use App\Contracts\Embedder;
use Throwable;

/**
 * Deterministic stand-in for the Gemini embedder; tests never call the real API.
 */
class FakeEmbedder implements Embedder
{
    /** @var list<list<string>> the texts of every call, in order */
    public array $calls = [];

    /** @var list<Throwable> thrown one per call, before any call succeeds */
    private array $failures = [];

    private ?Throwable $alwaysFail = null;

    /** @var list<string> the question of every query call, in order */
    public array $queries = [];

    /** @var array<string, list<float>> */
    private array $queryVectors = [];

    /**
     * Make a question embed to a chosen vector (padded with zeros to the configured dimensions),
     * so a test knows which stored chunks are nearest.
     *
     * @param  list<float>  $vector
     */
    public function withQueryVector(string $text, array $vector): static
    {
        $this->queryVectors[$text] = array_pad($vector, (int) config('documents.embedding_dimensions'), 0.0);

        return $this;
    }

    public function failNext(Throwable ...$exceptions): static
    {
        $this->failures = array_values($exceptions);

        return $this;
    }

    public function alwaysFailWith(Throwable $exception): static
    {
        $this->alwaysFail = $exception;

        return $this;
    }

    public function embedDocuments(array $texts): array
    {
        $this->calls[] = $texts;

        if ($this->alwaysFail !== null) {
            throw $this->alwaysFail;
        }
        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }

        return array_map(fn (string $text) => $this->vector($text), $texts);
    }

    public function embedQuery(string $text): array
    {
        $this->queries[] = $text;

        if ($this->alwaysFail !== null) {
            throw $this->alwaysFail;
        }
        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }

        return $this->queryVectors[$text] ?? $this->vector($text);
    }

    /**
     * @return list<float>
     */
    private function vector(string $text): array
    {
        $vector = [];
        for ($i = 0; $i < (int) config('documents.embedding_dimensions'); $i++) {
            $vector[] = ((crc32($text.$i) % 2000) - 1000) / 1000 + 0.0005;
        }

        return $vector;
    }
}
