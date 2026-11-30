<?php

namespace App\Jobs;

use App\Contracts\Embedder;
use App\Enums\DocumentStatus;
use App\Exceptions\DocumentProcessingFailed;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Services\Processing\Chunk;
use App\Services\Processing\Chunker;
use App\Services\Processing\ExtractedText;
use App\Services\Processing\TextExtractors;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Extract → chunk → embed → store, then mark the document ready (or failed with a reason for the admin).
 * Idempotent: a retry replaces the chunks of an earlier attempt. Logs every stage (FR-10); never logs content.
 */
class ProcessDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const EMBEDDING_UNAVAILABLE = 'The embedding service is unavailable or over its limit. Delete and upload again later.';

    public const UNEXPECTED = 'Processing failed unexpectedly. Delete and upload again, or ask the administrator to check the logs.';

    /** Longer than the longest plausible run, and shorter than the queue's retry_after (config/queue.php). */
    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $documentId) {}

    public function handle(TextExtractors $extractors, Embedder $embedder): void
    {
        $started = hrtime(true);

        $document = Document::find($this->documentId);
        if ($document === null) {
            Log::info('document.processing.skipped', $this->context() + ['reason' => 'document deleted']);

            return;
        }
        if ($document->status !== DocumentStatus::Processing) {
            Log::info('document.processing.skipped', $this->context() + ['reason' => 'status is '.$document->status->value]);

            return;
        }

        $context = $this->context($document);
        Log::info('document.processing.started', $context);

        try {
            $extracted = $this->extract($document, $extractors, $context);
            $chunks = $this->chunk($extracted, $context);
            $vectors = $this->embed($chunks, $embedder, $context);
            $stored = $this->store($document, $chunks, $vectors, $context);
        } catch (DocumentProcessingFailed $e) {
            $this->markFailed($e->getMessage());
            Log::warning('document.processing.rejected', $context + [
                'reason' => $e->getMessage(),
                'cause' => $e->getPrevious()?->getMessage(),
                'duration_ms' => $this->since($started),
            ]);

            return;
        } catch (Throwable $e) {
            if (! Document::whereKey($this->documentId)->exists()) {
                Log::info('document.processing.skipped', $context + ['reason' => 'document deleted while processing']);

                return;
            }

            Log::warning('document.processing.attempt_failed', $context + $this->failureContext($e));

            throw $e;
        }

        Log::info('document.processing.finished', $context + [
            'status' => $stored ? DocumentStatus::Ready->value : 'deleted',
            'chunks' => $stored ? count($chunks) : 0,
            'duration_ms' => $this->since($started),
        ]);
    }

    /**
     * Last attempt failed (or the job timed out): never leave the document processing.
     */
    public function failed(Throwable $exception): void
    {
        $reason = match (true) {
            $exception instanceof DocumentProcessingFailed => $exception->getMessage(),
            $exception instanceof RateLimitedException,
            $exception instanceof InsufficientCreditsException,
            $exception instanceof ProviderOverloadedException,
            $exception instanceof ProviderConnectionException => self::EMBEDDING_UNAVAILABLE,
            default => self::UNEXPECTED,
        };

        $this->markFailed($reason);

        Log::warning('document.processing.gave_up', $this->context() + $this->failureContext($exception) + ['reason' => $reason]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function extract(Document $document, TextExtractors $extractors, array $context): ExtractedText
    {
        $started = hrtime(true);
        $extractor = $extractors->for($document->format);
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
    private function embed(array $chunks, Embedder $embedder, array $context): array
    {
        $started = hrtime(true);
        $batches = array_chunk($chunks, max(1, (int) config('documents.embedding_batch_size')));
        $total = count($batches);
        Log::info('document.embed.started', $context + ['batches' => $total]);

        $vectors = [];
        foreach ($batches as $index => $batch) {
            $batchStarted = hrtime(true);
            $embedded = $embedder->embedDocuments(array_map(fn (Chunk $c) => $c->content, $batch));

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
     * Replace the chunks and mark the document ready in one transaction.
     *
     * @param  list<Chunk>  $chunks
     * @param  list<list<float>>  $vectors
     * @param  array<string, mixed>  $context
     * @return bool false when the document was deleted meanwhile (nothing is written)
     */
    private function store(Document $document, array $chunks, array $vectors, array $context): bool
    {
        $stored = DB::transaction(function () use ($chunks, $vectors): bool {
            // Locks the row, so a concurrent delete waits for this commit (and cascades the chunks away).
            $document = Document::query()->lockForUpdate()->find($this->documentId);
            if ($document === null) {
                return false;
            }

            $document->chunks()->delete();

            $now = now();
            $rows = [];
            foreach ($chunks as $i => $chunk) {
                $rows[] = [
                    'document_id' => $document->id,
                    'position' => $chunk->position,
                    'page' => $chunk->page,
                    'content' => $chunk->content,
                    'embedding' => json_encode($vectors[$i]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($rows, max(1, (int) config('documents.insert_batch_size'))) as $part) {
                DocumentChunk::query()->insert($part);
            }

            $document->forceFill([
                'status' => DocumentStatus::Ready,
                'failure_reason' => null,
                'processed_at' => now(),
            ])->save();

            return true;
        });

        Log::info($stored ? 'document.persist.finished' : 'document.persist.skipped', $context + [
            'chunks' => $stored ? count($chunks) : 0,
            'reason' => $stored ? null : 'document deleted while processing',
        ]);

        return $stored;
    }

    private function markFailed(string $reason): void
    {
        Document::query()
            ->whereKey($this->documentId)
            ->where('status', DocumentStatus::Processing->value)
            ->update([
                'status' => DocumentStatus::Failed->value,
                'failure_reason' => $reason,
                'processed_at' => now(),
            ]);

        // A failed attempt of an earlier run must not leave chunks behind.
        DocumentChunk::query()->where('document_id', $this->documentId)->delete();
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
    private function context(?Document $document = null): array
    {
        return [
            'document_id' => $this->documentId,
            'format' => $document?->format->value,
            'attempt' => $this->attempts(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failureContext(Throwable $e): array
    {
        $maxTries = $this->job?->maxTries();

        return [
            'exception' => $e::class,
            'error' => $e->getMessage(),
            'code' => $e->getCode(),
            'tries_left' => $maxTries === null ? null : max(0, $maxTries - $this->attempts()),
        ];
    }

    private function since(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
