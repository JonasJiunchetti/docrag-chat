<?php

use App\Clients\GeminiEmbedder;
use App\Contracts\Embedder;
use App\DataTransferObjects\Passage;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Services\PassageRetriever;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeEmbedder;

/** A 768-dimension vector with the given leading components, normalized like stored chunks. */
function unitVector(float ...$components): array
{
    $vector = array_pad(array_values($components), (int) config('documents.embedding_dimensions'), 0.0);
    $norm = sqrt(array_sum(array_map(fn (float $v) => $v * $v, $vector)));

    return array_map(fn (float $v) => $v / $norm, $vector);
}

/** Store one chunk of the document with a chosen vector. */
function chunkWithVector(Document $document, array $vector, int $position = 0, ?int $page = null, ?string $content = null): void
{
    DocumentChunk::query()->insert([
        'document_id' => $document->id,
        'position' => $position,
        'page' => $page,
        'content' => $content ?? "Chunk {$position} of {$document->original_name}",
        'embedding' => json_encode($vector),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function fakeEmbedder(): FakeEmbedder
{
    return app(Embedder::class);
}

/** @return list<Passage> */
function retrieve(string $question): array
{
    return app(PassageRetriever::class)->retrieve($question);
}

it('returns the chunk nearest to the question first, with its document name and page', function () {
    $a = Document::factory()->ready()->create(['original_name' => 'Holidays.pdf']);
    $b = Document::factory()->ready()->create(['original_name' => 'Expenses.pdf']);
    $c = Document::factory()->ready()->create(['original_name' => 'Onboarding.docx']);
    chunkWithVector($a, unitVector(1, 0, 0), page: 1);
    chunkWithVector($b, unitVector(0, 1, 0), position: 0, page: 2);
    chunkWithVector($b, unitVector(0, 1, 0.3), position: 1, page: 4, content: 'Meals are refunded up to 30 euros.');
    chunkWithVector($c, unitVector(0, 0, 1));
    fakeEmbedder()->withQueryVector('How much is refunded for a meal?', unitVector(0, 1, 0.35));

    $passages = retrieve('How much is refunded for a meal?');

    expect($passages)->not->toBeEmpty()
        ->and($passages[0]->documentId)->toBe($b->id)
        ->and($passages[0]->documentName)->toBe('Expenses.pdf')
        ->and($passages[0]->page)->toBe(4)
        ->and($passages[0]->position)->toBe(1)
        ->and($passages[0]->content)->toBe('Meals are refunded up to 30 euros.')
        ->and($passages[0]->score)->toBeGreaterThan(0.99)->toBeLessThanOrEqual(1.0)
        ->and(collect($passages)->pluck('documentId')->unique()->all())->toBe([$b->id]);

    expect(fakeEmbedder()->queries)->toBe(['How much is refunded for a meal?']);
});

it('returns exactly top_k passages, highest score first, when more chunks match', function () {
    config(['chat.retrieval_top_k' => 3, 'chat.retrieval_min_similarity' => 0.5]);
    $document = Document::factory()->ready()->create();
    foreach ([0.1, 0.5, 0.2, 0.4, 0.3] as $position => $offset) {
        chunkWithVector($document, unitVector(1, $offset), $position);
    }
    fakeEmbedder()->withQueryVector('question', unitVector(1, 0));

    $passages = retrieve('question');

    expect($passages)->toHaveCount(3)
        ->and(array_map(fn (Passage $p) => $p->position, $passages))->toBe([0, 2, 4]);
    $scores = array_map(fn (Passage $p) => $p->score, $passages);
    expect($scores)->toBe(collect($scores)->sortDesc()->values()->all())
        ->and($scores[0])->toBeGreaterThan($scores[2]);
});

it('drops passages below min_similarity', function () {
    config(['chat.retrieval_min_similarity' => 0.55]);
    $document = Document::factory()->ready()->create();
    chunkWithVector($document, unitVector(1, 0.2), 0); // similarity ≈ 0.981, kept
    chunkWithVector($document, unitVector(1, 1.5), 1); // ≈ 0.555, just above the threshold, kept
    chunkWithVector($document, unitVector(1, 2), 2); // ≈ 0.447, dropped
    chunkWithVector($document, unitVector(0, 1), 3); // 0, dropped
    fakeEmbedder()->withQueryVector('question', unitVector(1, 0));

    $passages = retrieve('question');

    expect(array_map(fn (Passage $p) => $p->position, $passages))->toBe([0, 1])
        ->and($passages[1]->score)->toBeGreaterThanOrEqual(0.55);
});

it('returns an empty result, not an error, when nothing is similar enough', function () {
    $document = Document::factory()->ready()->create();
    chunkWithVector($document, unitVector(0, 1));
    chunkWithVector($document, unitVector(0, 0, 1), 1);
    fakeEmbedder()->withQueryVector('unrelated question', unitVector(1, 0));

    expect(retrieve('unrelated question'))->toBe([]);
});

it('returns an empty result when the library has no chunks', function () {
    expect(retrieve('anything'))->toBe([]);
});

it('never returns chunks of documents that are processing or failed', function () {
    $processing = Document::factory()->create();
    $failed = Document::factory()->failed()->create();
    $ready = Document::factory()->ready()->create();
    chunkWithVector($processing, unitVector(1, 0));
    chunkWithVector($failed, unitVector(1, 0));
    chunkWithVector($ready, unitVector(1, 0.3));
    fakeEmbedder()->withQueryVector('question', unitVector(1, 0));

    $passages = retrieve('question');

    expect($passages)->toHaveCount(1)
        ->and($passages[0]->documentId)->toBe($ready->id);
});

it('logs one line with the count, top score and duration, never the question or the passages', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });
    $document = Document::factory()->ready()->create();
    chunkWithVector($document, unitVector(1, 0.1), content: 'Secret passage text');
    fakeEmbedder()->withQueryVector('my private question', unitVector(1, 0));

    retrieve('my private question');

    $lines = array_values(array_filter($logged, fn (MessageLogged $e) => str_starts_with($e->message, 'chat.retrieval')));
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->level)->toBe('info')
        ->and($lines[0]->message)->toBe('chat.retrieval.finished')
        ->and(array_keys($lines[0]->context))->toBe(['passages', 'top_score', 'duration_ms'])
        ->and($lines[0]->context['passages'])->toBe(1)
        ->and($lines[0]->context['top_score'])->toBeGreaterThan(0.99);

    $everything = json_encode(array_map(fn (MessageLogged $e) => [$e->message, $e->context], $logged));
    expect($everything)->not->toContain('my private question')->not->toContain('Secret passage text');
});

it('raises the typed unavailable exception on a rate limit, without logging the question', function () {
    app()->instance(Embedder::class, new GeminiEmbedder);
    config(['ai.providers.gemini.key' => 'test-key']);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Quota exceeded']], 429)]);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });

    expect(fn () => retrieve('my private question'))->toThrow(AiProviderUnavailable::class, 'temporarily unavailable');

    expect(json_encode(array_map(fn (MessageLogged $e) => [$e->message, $e->context], $logged)))
        ->not->toContain('my private question');
});

it('raises the typed misconfigured exception when the key is rejected', function () {
    app()->instance(Embedder::class, new GeminiEmbedder);
    config(['ai.providers.gemini.key' => 'test-key']);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid.']], 400)]);

    expect(fn () => retrieve('question'))->toThrow(AiProviderMisconfigured::class);
});

it('prints one line per passage with document name, page and score', function () {
    $document = Document::factory()->ready()->create(['original_name' => 'Handbook.pdf']);
    chunkWithVector($document, unitVector(1, 0), 0, page: 3, content: "Remote work is allowed\n two days a week.");
    chunkWithVector($document, unitVector(1, 0.5), 1, page: null, content: 'Office hours are flexible.');
    fakeEmbedder()->withQueryVector('Can I work from home?', unitVector(1, 0));

    $this->artisan('chat:retrieve', ['question' => 'Can I work from home?'])
        ->expectsOutput('1. Handbook.pdf, page 3, score 1.000: Remote work is allowed two days a week.')
        ->expectsOutput('2. Handbook.pdf, page -, score 0.894: Office hours are flexible.')
        ->assertSuccessful();
});

it('says so when no passage is relevant', function () {
    $this->artisan('chat:retrieve', ['question' => 'anything'])
        ->expectsOutput('No passage is relevant enough.')
        ->assertSuccessful();
});

it('fails with a readable message when the embedding service is unavailable', function () {
    fakeEmbedder()->alwaysFailWith(new AiProviderUnavailable('The AI service is temporarily unavailable. Please try again in a minute.'));

    $this->artisan('chat:retrieve', ['question' => 'anything'])
        ->expectsOutput('The AI service is temporarily unavailable. Please try again in a minute.')
        ->assertFailed();
});
