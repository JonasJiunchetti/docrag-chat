<?php

use App\Contracts\Embedder;
use App\Enums\DocumentFormat;
use App\Enums\DocumentStatus;
use App\Exceptions\DocumentProcessingFailed;
use App\Jobs\ProcessDocument;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Services\Processing\PdfExtractor;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Exceptions\RateLimitedException;
use Tests\Support\FakeEmbedder;

beforeEach(function () {
    Storage::fake('local');
});

/**
 * A stored document backed by one of the committed fixture files, still in the `processing` state.
 */
function storedDocument(string $fixture, ?DocumentFormat $format = null): Document
{
    $format ??= DocumentFormat::from(pathinfo($fixture, PATHINFO_EXTENSION));
    $path = 'documents/'.uniqid().'.'.$format->value;
    Storage::disk('local')->put($path, file_get_contents(__DIR__.'/../../Fixtures/documents/'.$fixture));

    return Document::factory()->create(['format' => $format, 'storage_path' => $path]);
}

/** Runs the job the way the worker does, so a failure triggers `failed()`; rethrows what the job throws. */
function runQueued(Document|int $document): void
{
    app(Dispatcher::class)->dispatch(new ProcessDocument($document instanceof Document ? $document->id : $document));
}

function runOnce(Document $document): void
{
    app()->call([new ProcessDocument($document->id), 'handle']);
}

/** @return list<string> */
function chunkTexts(Document $document): array
{
    return $document->chunks()->orderBy('position')->pluck('content')->all();
}

it('turns each supported format into ready, embedded chunks', function (string $fixture, string $phrase) {
    $document = storedDocument($fixture);

    runQueued($document);

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Ready)
        ->and($document->failure_reason)->toBeNull()
        ->and($document->processed_at)->not->toBeNull();

    $texts = chunkTexts($document);
    expect($texts)->not->toBeEmpty()
        ->and(implode(' ', $texts))->toContain($phrase);

    expect(DB::selectOne('select min(vector_dims(embedding)) as d, max(vector_dims(embedding)) as m from document_chunks'))
        ->d->toBe(768)->m->toBe(768);
})->with([
    'text PDF' => ['text.pdf', 'Quarterly report: revenue grew by twelve percent.'],
    'DOCX with a table' => ['table.docx', 'Thirty reais per day'],
    'TXT with accents' => ['accents.txt', 'Os colaboradores têm direito a trinta dias de férias por ano.'],
    'Markdown' => ['notes.md', '- Meet the team.'],
]);

it('stores unit-length vectors', function () {
    $document = storedDocument('accents.txt');

    runQueued($document);

    $vector = DocumentChunk::query()->where('document_id', $document->id)->firstOrFail()->embedding;
    expect(sqrt(array_sum(array_map(fn ($v) => $v ** 2, $vector))))->toEqualWithDelta(1.0, 0.0001);
});

it('covers the source text in order across the chunks', function () {
    config(['documents.chunk_size' => 150, 'documents.chunk_overlap' => 30]);
    $document = storedDocument('multipage.pdf');

    runQueued($document);

    $source = implode(' ', array_map('trim', explode("\f", (new PdfExtractor)->extract(Storage::disk('local')->path($document->storage_path))->text)));
    $texts = chunkTexts($document);
    expect(count($texts))->toBeGreaterThan(3);

    $words = [];
    foreach ($texts as $text) {
        foreach (preg_split('/\s+/', $text) as $word) {
            $words[] = $word;
        }
    }
    // Every source word shows up, and the first and last chunks hold the first and last words.
    foreach (array_unique(preg_split('/\s+/', trim($source))) as $word) {
        expect($words)->toContain($word);
    }
    expect($texts[0])->toStartWith('Page one opens the handbook.')
        ->and(end($texts))->toEndWith('Charlie paragraph sentence number 23 is here.');
});

it('sets the page of every chunk and never goes back to an earlier page', function () {
    config(['documents.chunk_size' => 150, 'documents.chunk_overlap' => 30]);
    $document = storedDocument('multipage.pdf');

    runQueued($document);

    $pages = $document->chunks()->orderBy('position')->pluck('page')->all();
    expect($pages)->not->toContain(null)
        ->and(array_values(array_unique($pages)))->toBe([1, 2, 3]);
    expect($pages)->toBe(collect($pages)->sort()->values()->all());

    // A chunk is numbered by the page its first word is on.
    foreach ($document->chunks()->orderBy('position')->get() as $chunk) {
        $starts = fn (string ...$prefixes) => collect($prefixes)->contains(fn ($p) => str_starts_with($chunk->content, $p));
        $expected = match (true) {
            $starts('Page one', 'Alpha') => 1,
            $starts('Page two', 'Bravo') => 2,
            $starts('Page three', 'Charlie') => 3,
            default => null,
        };
        if ($expected !== null) {
            expect($chunk->page)->toBe($expected);
        }
    }
});

it('fails an image-only PDF with the no-text reason and no chunks', function () {
    $document = storedDocument('image-only.pdf');

    runQueued($document);

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Failed)
        ->and($document->failure_reason)->toBe('No readable text found. Scanned PDFs are not supported.')
        ->and($document->chunks()->count())->toBe(0);
});

it('fails whitespace-only text with the no-text reason', function () {
    $document = Document::factory()->create(['format' => DocumentFormat::Txt, 'storage_path' => 'documents/blank.txt']);
    Storage::disk('local')->put('documents/blank.txt', "  \n\t\n");

    runQueued($document);

    expect($document->refresh()->failure_reason)->toStartWith('No readable text found');
});

it('fails corrupt and unreadable files with a readable reason, never raw exception text', function (string $fixture, DocumentFormat $format, string $reason) {
    $document = storedDocument($fixture, $format);

    runQueued($document);

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Failed)
        ->and($document->failure_reason)->toStartWith($reason)
        ->and($document->failure_reason)->not->toContain('Exception', 'Syntax Error', 'Process')
        ->and($document->chunks()->count())->toBe(0);
})->with([
    'corrupt PDF' => ['corrupt.pdf', DocumentFormat::Pdf, 'This PDF could not be read'],
    'corrupt DOCX' => ['corrupt.docx', DocumentFormat::Docx, 'This Word document could not be read'],
    'invalid UTF-8' => ['invalid-utf8.txt', DocumentFormat::Txt, 'This file is not valid UTF-8 text'],
]);

it('fails a document whose stored file is missing', function () {
    $document = Document::factory()->create(['storage_path' => 'documents/gone.txt']);

    runQueued($document);

    expect($document->refresh()->status)->toBe(DocumentStatus::Failed)
        ->and($document->failure_reason)->toStartWith('The stored file is missing');
});

it('fails with the embedding-service reason after the provider keeps answering 429', function () {
    $embedder = (new FakeEmbedder)->alwaysFailWith(RateLimitedException::forProvider('gemini', 429));
    app()->instance(Embedder::class, $embedder);
    $document = storedDocument('accents.txt');

    // The queue retries; each attempt throws. The sync queue runs one attempt, then calls failed().
    expect(fn () => runQueued($document))->toThrow(RateLimitedException::class);

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Failed)
        ->and($document->failure_reason)->toBe(ProcessDocument::EMBEDDING_UNAVAILABLE)
        ->and($document->chunks()->count())->toBe(0);
});

it('stays processing between attempts, then ends ready with no duplicate chunks after a retry', function () {
    $clean = storedDocument('multipage.pdf');
    config(['documents.chunk_size' => 150, 'documents.chunk_overlap' => 30]);
    runOnce($clean);
    $expected = $clean->chunks()->count();

    $embedder = (new FakeEmbedder)->failNext(RateLimitedException::forProvider('gemini', 429));
    app()->instance(Embedder::class, $embedder);
    $document = storedDocument('multipage.pdf');
    // A leftover from an earlier attempt must be replaced, not added to.
    DocumentChunk::query()->insert(['document_id' => $document->id, 'position' => 0, 'content' => 'stale', 'embedding' => json_encode(array_fill(0, 768, 0.1)), 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => runOnce($document))->toThrow(RateLimitedException::class);
    expect($document->refresh()->status)->toBe(DocumentStatus::Processing);

    runOnce($document);

    expect($document->refresh()->status)->toBe(DocumentStatus::Ready)
        ->and($document->chunks()->count())->toBe($expected)
        ->and(chunkTexts($document))->not->toContain('stale');
});

it('marks an unexpected failure as failed so no document stays processing', function () {
    app()->instance(Embedder::class, (new FakeEmbedder)->alwaysFailWith(new RuntimeException('boom with secrets')));
    $document = storedDocument('accents.txt');

    expect(fn () => runQueued($document))->toThrow(RuntimeException::class);

    expect($document->refresh()->status)->toBe(DocumentStatus::Failed)
        ->and($document->failure_reason)->toBe(ProcessDocument::UNEXPECTED)
        ->and($document->failure_reason)->not->toContain('boom');
});

it('fails right away, with a clear reason, when the embedder rejects the API key', function () {
    app()->instance(Embedder::class, (new FakeEmbedder)->alwaysFailWith(
        new DocumentProcessingFailed('The embedding service rejected the API key. Ask the administrator to check it, then delete and upload again.')
    ));
    $document = storedDocument('accents.txt');

    runQueued($document); // expected failure: no exception, so the queue does not retry

    expect($document->refresh()->status)->toBe(DocumentStatus::Failed)
        ->and($document->failure_reason)->toContain('rejected the API key');
});

it('ends quietly when the document is deleted while the job runs', function () {
    $document = storedDocument('accents.txt');
    app()->instance(Embedder::class, new class($document) extends FakeEmbedder
    {
        public function __construct(private Document $document) {}

        public function embedDocuments(array $texts): array
        {
            Document::query()->whereKey($this->document->id)->delete();

            return parent::embedDocuments($texts);
        }
    });

    runQueued($document); // no exception

    expect(DocumentChunk::query()->count())->toBe(0)
        ->and(Document::query()->whereKey($document->id)->exists())->toBeFalse();
});

it('ends quietly when the document is already gone', function () {
    runQueued(987654);

    expect(DocumentChunk::query()->count())->toBe(0);
});

it('does not touch a document that is no longer processing', function () {
    $document = storedDocument('accents.txt');
    $document->forceFill(['status' => DocumentStatus::Ready])->save();

    runQueued($document);

    expect($document->chunks()->count())->toBe(0);
});

it('logs every stage with the document id and never logs content', function () {
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logs) {
        if (str_starts_with($log->message, 'document.')) {
            $logs[] = $log;
        }
    });
    $document = storedDocument('accents.txt');

    runQueued($document);

    $messages = array_map(fn ($l) => $l->message, $logs);
    expect($messages)->toBe([
        'document.processing.started',
        'document.extract.started',
        'document.extract.finished',
        'document.chunk.started',
        'document.chunk.finished',
        'document.embed.started',
        'document.embed.batch',
        'document.embed.finished',
        'document.persist.finished',
        'document.processing.finished',
    ]);
    foreach ($logs as $log) {
        expect($log->level)->toBe('info')
            ->and($log->context['document_id'])->toBe($document->id)
            ->and($log->context['format'])->toBe('txt')
            ->and($log->context)->toHaveKey('attempt');
    }

    $last = end($logs)->context;
    expect($last['status'])->toBe('ready')->and($last['chunks'])->toBe(1)->and($last)->toHaveKey('duration_ms');
    expect(collect($logs)->firstWhere('message', 'document.extract.finished')->context)->toHaveKeys(['characters', 'duration_ms']);
    expect(collect($logs)->firstWhere('message', 'document.chunk.finished')->context)->toHaveKeys(['chunks', 'average_size']);

    $everything = json_encode(array_map(fn ($l) => $l->context, $logs), JSON_UNESCAPED_UNICODE);
    expect($everything)->not->toContain('colaboradores')->not->toContain('Política');
});

it('logs warnings for an expected failure and for a failed embedding attempt', function () {
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logs) {
        if ($log->level === 'warning') {
            $logs[$log->message] = $log;
        }
    });

    runQueued(storedDocument('image-only.pdf'));
    expect($logs)->toHaveKeys(['document.extract.failed', 'document.processing.rejected']);

    app()->instance(Embedder::class, (new FakeEmbedder)->alwaysFailWith(RateLimitedException::forProvider('gemini', 429)));
    $document = storedDocument('accents.txt');
    expect(fn () => runQueued($document))->toThrow(RateLimitedException::class);

    expect($logs)->toHaveKeys(['document.processing.attempt_failed', 'document.processing.gave_up'])
        ->and($logs['document.processing.attempt_failed']->context)->toMatchArray([
            'document_id' => $document->id,
            'exception' => RateLimitedException::class,
        ])
        ->and($logs['document.processing.attempt_failed']->context)->toHaveKeys(['attempt', 'tries_left']);
});

it('never calls the real embedding API in tests', function () {
    runQueued(storedDocument('accents.txt'));

    Http::assertNothingSent();
});
