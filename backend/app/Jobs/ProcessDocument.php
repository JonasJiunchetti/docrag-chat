<?php

namespace App\Jobs;

use App\Exceptions\DocumentProcessingFailed;
use App\Services\DocumentProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Queue entry point for DocumentProcessor: runs one attempt, logs retryable failures,
 * and marks the document failed once the queue gives up (never leaves it processing).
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

    public function handle(DocumentProcessor $processor): void
    {
        try {
            $processor->process($this->documentId, $this->attempts());
        } catch (Throwable $e) {
            Log::warning('document.processing.attempt_failed', $this->context() + $this->failureContext($e));

            throw $e;
        }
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

        app(DocumentProcessor::class)->markFailed($this->documentId, $reason);

        Log::warning('document.processing.gave_up', $this->context() + $this->failureContext($exception) + ['reason' => $reason]);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'document_id' => $this->documentId,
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
}
