<?php

namespace App\Repositories\Fixtures;

use App\Models\Document;

class RepositoryQueries
{
    public function find(int $id): ?Document
    {
        $document = Document::query()->where('id', $id)->first();
        $document?->save();

        return $document;
    }
}
