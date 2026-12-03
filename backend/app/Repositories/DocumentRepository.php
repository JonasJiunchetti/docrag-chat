<?php

namespace App\Repositories;

use App\DataTransferObjects\Passage;
use App\Enums\DocumentStatus;
use App\Models\Document;
use App\Models\DocumentChunk;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only place that queries the documents and document_chunks tables.
 * Writes run in their own transaction (a savepoint when nested), so a failed write
 * such as a unique violation leaves the connection usable.
 */
class DocumentRepository
{
    /**
     * @return Collection<int, Document>
     */
    public function allWithUploader(): Collection
    {
        return Document::query()
            ->with('uploader:id,name')
            ->latest()
            ->orderByDesc('id')
            ->get();
    }

    public function findByContentHash(string $hash): ?Document
    {
        return Document::query()->where('content_hash', $hash)->first();
    }

    public function save(Document $document): Document
    {
        DB::transaction(fn () => $document->save());

        return $document;
    }

    public function delete(Document $document): void
    {
        DB::transaction(fn () => $document->delete());
    }

    public function loadUploader(Document $document): Document
    {
        return $document->load('uploader:id,name');
    }

    public function find(int $id): ?Document
    {
        return Document::query()->find($id);
    }

    public function exists(int $id): bool
    {
        return Document::query()->whereKey($id)->exists();
    }

    /**
     * Replace the document's chunks and mark it ready, in one transaction.
     *
     * @param  list<array{position: int, page: ?int, content: string, embedding: list<float>}>  $chunks
     * @return bool false when the document was deleted meanwhile (nothing is written)
     */
    public function replaceChunksAndMarkReady(int $id, array $chunks, int $insertBatchSize): bool
    {
        return DB::transaction(function () use ($id, $chunks, $insertBatchSize): bool {
            // Locks the row, so a concurrent delete waits for this commit (and cascades the chunks away).
            $document = Document::query()->lockForUpdate()->find($id);
            if ($document === null) {
                return false;
            }

            $document->chunks()->delete();

            $now = now();
            $rows = array_map(fn (array $chunk) => [
                'document_id' => $document->id,
                'position' => $chunk['position'],
                'page' => $chunk['page'],
                'content' => $chunk['content'],
                'embedding' => json_encode($chunk['embedding']),
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunks);
            foreach (array_chunk($rows, max(1, $insertBatchSize)) as $part) {
                DocumentChunk::query()->insert($part);
            }

            $document->forceFill([
                'status' => DocumentStatus::Ready,
                'failure_reason' => null,
                'processed_at' => $now,
            ])->save();

            return true;
        });
    }

    /**
     * The chunks of ready documents nearest to the vector by cosine distance, nearest first.
     * A plain ORDER BY distance LIMIT, so the HNSW index can serve it; the caller applies the
     * similarity threshold.
     *
     * @param  list<float>  $vector
     * @return list<Passage>
     */
    public function nearestReadyChunks(array $vector, int $limit): array
    {
        $rows = DocumentChunk::query()
            ->join('documents', 'documents.id', '=', 'document_chunks.document_id')
            ->where('documents.status', DocumentStatus::Ready->value)
            ->select([
                'document_chunks.document_id',
                'documents.original_name',
                'document_chunks.page',
                'document_chunks.position',
                'document_chunks.content',
            ])
            ->selectVectorDistance('document_chunks.embedding', $vector, 'distance')
            ->orderByVectorDistance('document_chunks.embedding', $vector)
            ->orderBy('document_chunks.document_id')
            ->orderBy('document_chunks.position')
            ->limit(max(1, $limit))
            ->toBase()
            ->get();

        return $rows->map(fn (object $row) => new Passage(documentId: (int) $row->document_id, documentName: (string) $row->original_name, page: $row->page === null ? null : (int) $row->page, position: (int) $row->position, content: (string) $row->content, score: Passage::similarityFromDistance((float) $row->distance)))->values()->all();
    }

    /**
     * Mark a still-processing document failed and drop any chunks an earlier attempt left behind.
     */
    public function markFailed(int $id, string $reason): void
    {
        DB::transaction(function () use ($id, $reason): void {
            Document::query()
                ->whereKey($id)
                ->where('status', DocumentStatus::Processing->value)
                ->update([
                    'status' => DocumentStatus::Failed->value,
                    'failure_reason' => $reason,
                    'processed_at' => now(),
                ]);

            DocumentChunk::query()->where('document_id', $id)->delete();
        });
    }
}
