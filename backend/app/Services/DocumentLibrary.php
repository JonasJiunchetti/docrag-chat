<?php

namespace App\Services;

use App\DataTransferObjects\IncomingDocument;
use App\Enums\DocumentFormat;
use App\Jobs\ProcessDocument;
use App\Models\Document;
use App\Models\User;
use App\Repositories\DocumentRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Adds and removes documents: the stored file and its database row go together.
 * Files live on the private local disk under a generated name (docs/foundations.md Part B "File storage").
 */
class DocumentLibrary
{
    private const DISK = 'local';

    private const DIRECTORY = 'documents';

    public function __construct(private readonly DocumentRepository $documents) {}

    /**
     * Every document, newest first, with its uploader.
     *
     * @return Collection<int, Document>
     */
    public function all(): Collection
    {
        return $this->documents->allWithUploader();
    }

    /**
     * Store an already validated upload and create its document in the `processing` state.
     *
     * @throws ValidationException when the same content is already in the library
     */
    public function add(IncomingDocument $file, User $uploader): Document
    {
        $hash = hash_file('sha256', $file->path);
        if ($hash === false) {
            throw new \RuntimeException('Could not read the uploaded file.');
        }

        $existing = $this->documents->findByContentHash($hash);
        if ($existing !== null) {
            throw $this->duplicate($existing);
        }

        /** @var DocumentFormat $format */
        $format = DocumentFormat::fromExtension($file->extension);
        $path = $this->store($file, $format);

        try {
            $document = new Document;
            $document->forceFill([
                'original_name' => $file->originalName,
                'format' => $format,
                'mime_type' => $file->mimeType,
                'size_bytes' => $file->size,
                'content_hash' => $hash,
                'storage_path' => $path,
                'uploaded_by' => $uploader->id,
            ]);
            $this->documents->save($document);
        } catch (Throwable $e) {
            // Never leave a stored file without a row.
            Storage::disk(self::DISK)->delete($path);

            // Two identical uploads raced past the check above: the unique index settles it.
            if ($e instanceof UniqueConstraintViolationException) {
                $winner = $this->documents->findByContentHash($hash);
                if ($winner !== null) {
                    throw $this->duplicate($winner);
                }
            }

            throw $e;
        }

        // After commit, so the worker never meets a row that isn't visible yet.
        ProcessDocument::dispatch($document->id)->afterCommit();

        return $this->documents->loadUploader($document);
    }

    /**
     * Permanently delete a document, everything derived from it (via FK cascade) and its stored file.
     */
    public function remove(Document $document): void
    {
        $this->documents->delete($document);

        // A file that is already missing is not an error.
        Storage::disk(self::DISK)->delete($document->storage_path);
    }

    private function store(IncomingDocument $file, DocumentFormat $format): string
    {
        $path = self::DIRECTORY.'/'.Str::uuid()->toString().'.'.$format->value;

        $stream = fopen($file->path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Could not read the uploaded file.');
        }

        try {
            $stored = Storage::disk(self::DISK)->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }

        if ($stored === false) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }

        return $path;
    }

    private function duplicate(Document $existing): ValidationException
    {
        return ValidationException::withMessages([
            'file' => "This file is already in the library: {$existing->original_name}",
        ]);
    }
}
