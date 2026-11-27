<?php

namespace App\Services;

use App\Enums\DocumentFormat;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

    /**
     * Store an already validated upload and create its document in the `processing` state.
     *
     * @throws ValidationException when the same content is already in the library
     */
    public function add(UploadedFile $file, User $uploader): Document
    {
        $hash = hash_file('sha256', $file->getRealPath());
        if ($hash === false) {
            throw new \RuntimeException('Could not read the uploaded file.');
        }

        $existing = Document::query()->where('content_hash', $hash)->first();
        if ($existing !== null) {
            throw $this->duplicate($existing);
        }

        /** @var DocumentFormat $format */
        $format = DocumentFormat::fromExtension($file->getClientOriginalExtension());
        $path = $file->storeAs(self::DIRECTORY, Str::uuid()->toString().'.'.$format->value, self::DISK);
        if ($path === false) {
            throw new \RuntimeException('Could not store the uploaded file.');
        }

        try {
            $document = new Document;
            $document->forceFill([
                'original_name' => $file->getClientOriginalName(),
                'format' => $format,
                'mime_type' => (string) $file->getMimeType(),
                'size_bytes' => (int) $file->getSize(),
                'content_hash' => $hash,
                'storage_path' => $path,
                'uploaded_by' => $uploader->id,
            ]);
            // Own transaction (a savepoint when nested), so a unique violation leaves the connection usable.
            DB::transaction(fn () => $document->save());
        } catch (Throwable $e) {
            // Never leave a stored file without a row.
            Storage::disk(self::DISK)->delete($path);

            // Two identical uploads raced past the check above: the unique index settles it.
            if ($e instanceof UniqueConstraintViolationException) {
                $winner = Document::query()->where('content_hash', $hash)->first();
                if ($winner !== null) {
                    throw $this->duplicate($winner);
                }
            }

            throw $e;
        }

        // F004 dispatches the processing job for the new document here.

        return $document;
    }

    /**
     * Permanently delete a document, everything derived from it (via FK cascade) and its stored file.
     */
    public function remove(Document $document): void
    {
        DB::transaction(fn () => $document->delete());

        // A file that is already missing is not an error.
        Storage::disk(self::DISK)->delete($document->storage_path);
    }

    private function duplicate(Document $existing): ValidationException
    {
        return ValidationException::withMessages([
            'file' => "This file is already in the library: {$existing->original_name}",
        ]);
    }
}
