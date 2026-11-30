<?php

use App\Enums\DocumentStatus;
use App\Jobs\ProcessDocument;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    // Library tests cover the upload flow; the processing job has its own tests.
    Queue::fake();
});

/**
 * An upload backed by a real temp file, so the MIME type is detected from the content
 * (UploadedFile::fake() reports a MIME type derived from the filename).
 */
function realUpload(string $name, string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

function pdfContent(string $text = 'Hello'): string
{
    return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$text}\ntrailer << /Root 1 0 R >>\n%%EOF\n";
}

function docxContent(string $text = 'Hello'): string
{
    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('word/document.xml', "<?xml version=\"1.0\"?><w:document><w:body><w:p><w:r><w:t>{$text}</w:t></w:r></w:p></w:body></w:document>");
    $zip->close();

    return (string) file_get_contents($path);
}

function storedFiles(): array
{
    return Storage::disk('local')->allFiles();
}

// Access matrix: guest 401, employee 403, admin allowed.

dataset('document endpoints', [
    'list' => ['getJson', fn (Document $d) => '/api/documents', fn () => []],
    'upload' => ['postJson', fn (Document $d) => '/api/documents', fn () => ['file' => realUpload('a.txt', 'new content')]],
    'delete' => ['deleteJson', fn (Document $d) => "/api/documents/{$d->id}", fn () => []],
]);

it('answers 401 to guests', function (string $method, Closure $url, Closure $payload) {
    $document = Document::factory()->create();

    $this->{$method}($url($document), $payload())->assertUnauthorized();

    expect(Document::count())->toBe(1)->and(storedFiles())->toBe([]);
})->with('document endpoints');

it('answers 403 to employees and changes nothing', function (string $method, Closure $url, Closure $payload) {
    $document = Document::factory()->create();
    $this->actingAs(User::factory()->create());

    $this->{$method}($url($document), $payload())->assertForbidden();

    expect(Document::count())->toBe(1)->and(storedFiles())->toBe([]);
})->with('document endpoints');

// Upload

it('stores an allowed file as processing and returns it', function (string $name, Closure $content, string $format) {
    $this->actingAs($admin = User::factory()->admin()->create(['name' => 'Ada']));

    $response = $this->postJson('/api/documents', ['file' => realUpload($name, $content())])
        ->assertCreated()
        ->assertJsonPath('data.original_name', $name)
        ->assertJsonPath('data.format', $format)
        ->assertJsonPath('data.status', 'processing')
        ->assertJsonPath('data.failure_reason', null)
        ->assertJsonPath('data.uploaded_by', ['id' => $admin->id, 'name' => 'Ada'])
        ->assertJsonPath('data.size_bytes', strlen($content()));

    $document = Document::findOrFail($response->json('data.id'));
    expect($document->status)->toBe(DocumentStatus::Processing)
        ->and($document->content_hash)->toBe(hash('sha256', $content()))
        // Stored under a generated name on the private disk, never the client filename.
        ->and($document->storage_path)->toStartWith('documents/')
        ->and($document->storage_path)->not->toContain($name)
        ->and(storedFiles())->toBe([$document->storage_path])
        ->and(Storage::disk('local')->get($document->storage_path))->toBe($content());
})->with([
    'pdf' => ['Policy.pdf', fn () => pdfContent(), 'pdf'],
    'docx' => ['Handbook.docx', fn () => docxContent(), 'docx'],
    'txt' => ['notes.txt', fn () => "Plain notes\n", 'txt'],
    'markdown' => ['README.md', fn () => "# Title\n\nSome *markdown*.\n", 'md'],
    'upper-case extension' => ['SCAN.PDF', fn () => pdfContent('upper'), 'pdf'],
]);

it('rejects a file that is not an allowed format, too large, or whose content does not match', function (Closure $file, string $message) {
    $this->actingAs(User::factory()->admin()->create());

    $this->postJson('/api/documents', ['file' => $file()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file' => $message]);

    expect(Document::count())->toBe(0)->and(storedFiles())->toBe([]);
})->with([
    'exe' => [fn () => realUpload('setup.exe', "MZ\x90\x00binary"), 'Only PDF, DOCX, TXT and Markdown'],
    'no extension' => [fn () => realUpload('notes', 'text'), 'Only PDF, DOCX, TXT and Markdown'],
    'over 20 MB' => [fn () => UploadedFile::fake()->create('big.pdf', 20 * 1024 + 1, 'application/pdf'), 'must not be larger than 20 MB'],
    'pdf that is text' => [fn () => realUpload('fake.pdf', 'just some text'), 'does not match its extension'],
    'txt that is a pdf' => [fn () => realUpload('fake.txt', pdfContent()), 'does not match its extension'],
    'docx that is text' => [fn () => realUpload('fake.docx', 'just some text'), 'does not match its extension'],
    'missing file' => [fn () => null, 'required'],
]);

it('accepts a file of exactly 20 MB', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->postJson('/api/documents', ['file' => UploadedFile::fake()->create('limit.pdf', 20 * 1024, 'application/pdf')])
        ->assertCreated();
});

it('rejects byte-identical content under any name and names the existing document', function () {
    $this->actingAs(User::factory()->admin()->create());
    $this->postJson('/api/documents', ['file' => realUpload('Original.txt', 'same bytes')])->assertCreated();

    $this->postJson('/api/documents', ['file' => realUpload('renamed.md', 'same bytes')])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file' => 'This file is already in the library: Original.txt']);

    expect(Document::count())->toBe(1)->and(storedFiles())->toHaveCount(1);
});

it('maps a concurrent identical upload to the same 422 and keeps no orphan file', function () {
    $this->actingAs($admin = User::factory()->admin()->create());
    // Another request inserts the same content right after this one's duplicate check ran.
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced, $admin) {
        if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'content_hash')) {
            return;
        }
        $raced = true;
        Document::factory()->create([
            'original_name' => 'winner.txt',
            'content_hash' => $query->bindings[0],
            'uploaded_by' => $admin->id,
        ]);
    });

    $this->postJson('/api/documents', ['file' => realUpload('loser.txt', 'raced bytes')])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file' => 'This file is already in the library: winner.txt']);

    expect(Document::pluck('original_name')->all())->toBe(['winner.txt'])
        ->and(storedFiles())->toBe([]);
});

it('blocks a duplicate of a failed document until it is deleted', function () {
    $this->actingAs(User::factory()->admin()->create());
    Document::factory()->failed()->create(['original_name' => 'broken.txt', 'content_hash' => hash('sha256', 'broken')]);

    $this->postJson('/api/documents', ['file' => realUpload('again.txt', 'broken')])
        ->assertJsonValidationErrors(['file' => 'This file is already in the library: broken.txt']);
});

// List

it('lists every document newest first with status, reason and uploader', function () {
    $this->actingAs($admin = User::factory()->admin()->create(['name' => 'Ada']));
    $old = Document::factory()->ready()->create(['created_at' => now()->subDays(2)]);
    $failed = Document::factory()->failed('No text found.')->create(['created_at' => now()->subDay(), 'uploaded_by' => $admin->id]);
    $new = Document::factory()->create(['created_at' => now()]);

    $this->getJson('/api/documents')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $new->id)
        ->assertJsonPath('data.0.status', 'processing')
        ->assertJsonPath('data.1.id', $failed->id)
        ->assertJsonPath('data.1.status', 'failed')
        ->assertJsonPath('data.1.failure_reason', 'No text found.')
        ->assertJsonPath('data.1.uploaded_by', ['id' => $admin->id, 'name' => 'Ada'])
        ->assertJsonPath('data.2.id', $old->id)
        ->assertJsonPath('data.2.status', 'ready')
        ->assertJsonStructure(['data' => [['id', 'original_name', 'format', 'size_bytes', 'status', 'failure_reason', 'uploaded_by' => ['id', 'name'], 'uploaded_at']]])
        ->assertJsonMissingPath('data.0.storage_path')
        ->assertJsonMissingPath('data.0.content_hash');
});

// Delete

it('deletes a document and its stored file, and the same file can be uploaded again', function (string $status) {
    $this->actingAs(User::factory()->admin()->create());
    $id = $this->postJson('/api/documents', ['file' => realUpload('doc.txt', 'reusable')])->json('data.id');
    $document = Document::findOrFail($id);
    $document->forceFill(['status' => $status])->save();

    $this->deleteJson("/api/documents/{$id}")->assertNoContent();

    expect(Document::find($id))->toBeNull()
        ->and(Storage::disk('local')->exists($document->storage_path))->toBeFalse();
    $this->getJson('/api/documents')->assertJsonCount(0, 'data');

    $this->postJson('/api/documents', ['file' => realUpload('doc again.txt', 'reusable')])->assertCreated();
})->with(['processing', 'ready', 'failed']);

it('deletes a document whose file is already missing', function () {
    $this->actingAs(User::factory()->admin()->create());
    $document = Document::factory()->create();

    $this->deleteJson("/api/documents/{$document->id}")->assertNoContent();

    expect(Document::count())->toBe(0);
});

it('answers 404 for an unknown document', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->deleteJson('/api/documents/999')->assertNotFound();
});

it('dispatches one processing job for the new document, after the commit', function () {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin)->postJson('/api/documents', ['file' => realUpload('a.txt', 'new content')])->assertCreated();

    Queue::assertPushed(ProcessDocument::class, 1);
    Queue::assertPushed(ProcessDocument::class, fn (ProcessDocument $job) => $job->documentId === $response->json('data.id') && $job->afterCommit === true);
});

it('does not dispatch a job for a rejected duplicate', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->postJson('/api/documents', ['file' => realUpload('a.txt', 'same content')])->assertCreated();

    $this->postJson('/api/documents', ['file' => realUpload('b.txt', 'same content')])->assertUnprocessable();

    Queue::assertPushed(ProcessDocument::class, 1);
});
