<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Services\DocumentLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class DocumentController extends Controller
{
    public function __construct(private readonly DocumentLibrary $library) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()->can('viewAny', Document::class), 403);

        $documents = Document::query()
            ->with('uploader:id,name')
            ->latest()
            ->orderByDesc('id')
            ->get();

        return DocumentResource::collection($documents);
    }

    public function store(StoreDocumentRequest $request): JsonResponse
    {
        $document = $this->library->add($request->upload(), $request->user());
        $document->load('uploader:id,name');

        return (new DocumentResource($document))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, Document $document): Response
    {
        abort_unless($request->user()->can('delete', $document), 403);

        $this->library->remove($document);

        return response()->noContent();
    }
}
