<?php

namespace App\Services;

use App\Contracts\Embedder;
use App\DataTransferObjects\Chunk;
use App\DataTransferObjects\ExtractedText;
use App\Enums\DocumentStatus;
use App\Exceptions\DocumentProcessingFailed;
use App\Models\Document;
use App\Repositories\DocumentRepository;
use App\Services\Processing\Chunker;
use App\Services\Processing\TextExtractors;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Extract → chunk → embed → store, then mark the document ready (or failed with a reason for the admin).
 * Idempotent: a retry replaces the chunks of an earlier attempt. Logs every stage (FR-10); never logs content.
 */
class DocumentProcessor
{
    public function __construct(private readonly DocumentRepository $documents, private readonly TextExtractors $extractors, private readonly Embedder $embedder) {}

    /**
     * Expected failures (DocumentProcessingFailed) mark the document failed and return.
     * Anything else is rethrown so the queue retries, unless the document is gone.
     */
    public function process(int $documentId, int $attempt): void
    {
        $started = hrtime(true);

        $document = $this->documents->find($documentId);
        if ($document === null) {
            Log::info('document.processing.skipped', $this->context($documentId, $attempt) + ['reason' => 'document deleted']);

            return;
        }
        if ($document->status !== DocumentStatus::Processing) {
            Log::info('document.processing.skipped', $this->context($documentId, $attempt) + ['reason' => 'status is '.$document->status->value]);

            return;
        }

        $context = $this->context($documentId, $attempt, $document);
        Log::info('document.processing.started', $context);

        try {
            $extracted = $this->extract($document, $context);
            $chunks = $this->chunk($extracted, $context);
            $vectors = $this->embed($chunks, $context);
            $stored = $this->store($documentId, $chunks, $vectors, $context);
        } catch (DocumentProcessingFailed $e) {
            $this->documents->markFailed($documentId, $e->getMessage());
            Log::warning('document.processing.rejected', $context + [
                'reason' => $e->getMessage(),
                'cause' => $e->getPrevious()?->getMessage(),
                'duration_ms' => $this->since($started),
            ]);

            return;
        } catch (Throwable $e) {
            if (! $this->documents->exists($documentId)) {
                Log::info('document.processing.skipped', $context + ['reason' => 'document deleted while processing']);

                return;
            }

            throw $e;
        }

        Log::info('document.processing.finished', $context + [
            'status' => $stored ? DocumentStatus::Ready->value : 'deleted',
            'chunks' => $stored ? count($chunks) : 0,
            'duration_ms' => $this->since($started),
        ]);
    }

    /**
     * Never leave a document processing once the queue gives up on it.
     */
    public function markFailed(int $documentId, string $reason): void
    {
        $this->documents->markFailed($documentId, $reason);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function extract(Document $document, array $context): ExtractedText
    {
        $started = hrtime(true);
        $extractor = $this->extractors->for($document->format);
        Log::info('document.extract.started', $context + ['extractor' => class_basename($extractor)]);

        try {
            $path = Storage::disk('local')->path($document->storage_path);
            if (! is_file($path)) {
                throw new DocumentProcessingFailed('The stored file is missing. Delete and upload again.');
            }

            $extracted = $extractor->extract($path);

            if (trim(str_replace("\f", '', $extracted->text)) === '') {
                throw new DocumentProcessingFailed('No readable text found. Scanned PDFs are not supported.');
            }
        } catch (DocumentProcessingFailed $e) {
            Log::warning('document.extract.failed', $context + [
                'reason' => $e->getMessage(),
                'cause' => $e->getPrevious()?->getMessage(),
                'duration_ms' => $this->since($started),
            ]);

            throw $e;
        }

        Log::info('document.extract.finished', $context + [
            'characters' => mb_strlen($extracted->text),
            'pages' => $extracted->pages,
            'duration_ms' => $this->since($started),
        ]);

        return $extracted;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<Chunk>
     */
    private function chunk(ExtractedText $extracted, array $context): array
    {
        $started = hrtime(true);
        Log::info('document.chunk.started', $context);

        $chunks = Chunker::fromConfig()->chunk($extracted->text, $extracted->paginated);

        Log::info('document.chunk.finished', $context + [
            'chunks' => count($chunks),
            'average_size' => $chunks === [] ? 0 : (int) round(array_sum(array_map(fn (Chunk $c) => strlen($c->content), $chunks)) / count($chunks)),
            'duration_ms' => $this->since($started),
        ]);

        return $chunks;
    }

    /**
     * @param  list<Chunk>  $chunks
     * @param  array<string, mixed>  $context
     * @return list<list<float>>
     */
    private function embed(array $chunks, array $context): array
    {
        $started = hrtime(true);
        $batches = array_chunk($chunks, max(1, (int) config('documents.embedding_batch_size')));
        $total = count($batches);
        Log::info('document.embed.started', $context + ['batches' => $total]);

        $vectors = [];
        foreach ($batches as $index => $batch) {
            $batchStarted = hrtime(true);
            $embedded = $this->embedder->embedDocuments(array_map(fn (Chunk $c) => $c->content, $batch));

            foreach ($embedded as $vector) {
                $vectors[] = $this->normalize($vector);
            }

            Log::info('document.embed.batch', $context + [
                'batch' => $index + 1,
                'batches' => $total,
                'chunks' => count($batch),
                'duration_ms' => $this->since($batchStarted),
            ]);
        }

        Log::info('document.embed.finished', $context + ['batches' => $total, 'duration_ms' => $this->since($started)]);

        return $vectors;
    }

    /**
     * @param  list<Chunk>  $chunks
     * @param  list<list<float>>  $vectors
     * @param  array<string, mixed>  $context
     * @return bool false when the document was deleted meanwhile (nothing is written)
     */
    private function store(int $documentId, array $chunks, array $vectors, array $context): bool
    {
        $rows = [];
        foreach ($chunks as $i => $chunk) {
            $rows[] = [
                'position' => $chunk->position,
                'page' => $chunk->page,
                'content' => $chunk->content,
                'embedding' => $vectors[$i],
            ];
        }

        $stored = $this->documents->replaceChunksAndMarkReady($documentId, $rows, (int) config('documents.insert_batch_size'));

        Log::info($stored ? 'document.persist.finished' : 'document.persist.skipped', $context + [
            'chunks' => $stored ? count($chunks) : 0,
            'reason' => $stored ? null : 'document deleted while processing',
        ]);

        return $stored;
    }

    /**
     * @param  list<float>  $vector
     * @return list<float>
     */
    private function normalize(array $vector): array
    {
        $norm = sqrt(array_sum(array_map(fn (float $v) => $v * $v, $vector)));

        return $norm > 0.0 ? array_map(fn (float $v) => $v / $norm, $vector) : $vector;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(int $documentId, int $attempt, ?Document $document = null): array
    {
        return [
            'document_id' => $documentId,
            'format' => $document?->format->value,
            'attempt' => $attempt,
        ];
    }

    private function since(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
