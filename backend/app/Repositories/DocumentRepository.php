<?php

namespace App\Repositories;

use App\Models\Document;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The only place that queries the documents table.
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
}
