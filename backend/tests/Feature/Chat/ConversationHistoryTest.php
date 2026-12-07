<?php

use App\Enums\MessageRole;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\Message;
use App\Models\MessageCitation;
use App\Models\User;
use App\Services\DocumentLibrary;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\json;

/**
 * Add a question and its answer to the conversation; the answer cites each document in order.
 */
function historyExchange(Conversation $conversation, string $question, string $answer, Document ...$cited): Message
{
    $asked = new Message;
    $asked->forceFill(['conversation_id' => $conversation->id, 'role' => MessageRole::User, 'content' => $question])->save();

    $reply = new Message;
    $reply->forceFill([
        'conversation_id' => $conversation->id,
        'role' => MessageRole::Assistant,
        'content' => $answer,
        'not_found' => $cited === [],
    ])->save();

    foreach (array_values($cited) as $i => $document) {
        $citation = new MessageCitation;
        $citation->forceFill([
            'message_id' => $reply->id,
            'number' => $i + 1,
            'document_id' => $document->id,
            'document_name' => $document->original_name,
            'page' => $i + 2,
            'content' => "Passage from {$document->original_name}.",
        ])->save();
    }

    return $reply;
}

/** Count the queries a callback runs. */
function queriesRunBy(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('lists only the user\'s conversations, most recent activity first', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $old = Conversation::factory()->for($alice)->create(['title' => 'Old', 'last_message_at' => now()->subDays(3)]);
    $recent = Conversation::factory()->for($alice)->create(['title' => 'Recent', 'last_message_at' => now()->subHour()]);
    $tieFirst = Conversation::factory()->for($alice)->create(['title' => 'Tie A', 'last_message_at' => now()->subDay()]);
    $tieSecond = Conversation::factory()->for($alice)->create(['title' => 'Tie B', 'last_message_at' => $tieFirst->last_message_at]);
    Conversation::factory()->for($bob)->create(['title' => 'Bob\'s']);

    $response = actingAs($alice)->getJson('/api/conversations')->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe([$recent->id, $tieSecond->id, $tieFirst->id, $old->id])
        ->and(array_keys($response->json('data.0')))->toContain('id', 'title', 'last_message_at');
});

it('pages the list at 50 and links to the next page', function () {
    $user = User::factory()->create();
    Conversation::factory()->for($user)->count(51)->sequence(fn ($s) => ['last_message_at' => now()->subMinutes($s->index)])->create();

    $first = actingAs($user)->getJson('/api/conversations')->assertOk();
    expect($first->json('data'))->toHaveCount(50)
        ->and($first->json('links.next'))->toEndWith('/api/conversations?page=2')
        ->and($first->json('meta.total'))->toBe(51);

    $second = getJson('/api/conversations?page=2')->assertOk();
    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('links.next'))->toBeNull();
});

it('opens a conversation with its messages in order, their citations and not_found flags', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create(['title' => 'Holidays']);
    $handbook = Document::factory()->ready()->create(['original_name' => 'Handbook.pdf']);
    $policy = Document::factory()->ready()->create(['original_name' => 'Policy.pdf']);
    historyExchange($conversation, 'How many holidays?', '25 days [1].', $handbook);
    historyExchange($conversation, 'And parking?', 'The documents don\'t say.');
    historyExchange($conversation, 'Remote work?', 'Two days [1], approved [2].', $policy, $handbook);

    $response = actingAs($user)->getJson("/api/conversations/{$conversation->id}")->assertOk();

    $response->assertJsonPath('data.id', $conversation->id)->assertJsonPath('data.title', 'Holidays');
    $messages = $response->json('data.messages');
    expect(array_map(fn (array $m) => [$m['role'], $m['content'], $m['not_found']], $messages))->toBe([
        ['user', 'How many holidays?', false],
        ['assistant', '25 days [1].', false],
        ['user', 'And parking?', false],
        ['assistant', 'The documents don\'t say.', true],
        ['user', 'Remote work?', false],
        ['assistant', 'Two days [1], approved [2].', false],
    ])
        ->and($messages[1]['citations'])->toBe([[
            'number' => 1,
            'document_id' => $handbook->id,
            'document_name' => 'Handbook.pdf',
            'page' => 2,
            'content' => 'Passage from Handbook.pdf.',
        ]])
        ->and($messages[3]['citations'])->toBe([])
        ->and(array_column($messages[5]['citations'], 'document_name'))->toBe(['Policy.pdf', 'Handbook.pdf']);
});

it('loads a conversation with the same number of queries however long it is', function () {
    $user = User::factory()->create();
    $document = Document::factory()->ready()->create();
    $short = Conversation::factory()->for($user)->create();
    historyExchange($short, 'Q', 'A [1].', $document);
    $long = Conversation::factory()->for($user)->create();
    foreach (range(1, 6) as $i) {
        historyExchange($long, "Q{$i}", "A{$i} [1] [2].", $document, $document);
    }
    actingAs($user);

    $shortQueries = queriesRunBy(fn () => getJson("/api/conversations/{$short->id}")->assertOk());
    $longQueries = queriesRunBy(fn () => getJson("/api/conversations/{$long->id}")->assertOk()->assertJsonCount(12, 'data.messages')->assertJsonCount(2, 'data.messages.11.citations'));

    expect($longQueries)->toBe($shortQueries);
});

it('keeps a citation whose document was deleted, marked by a null document_id', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $document = Document::factory()->ready()->create(['original_name' => 'Gone.pdf']);
    historyExchange($conversation, 'Q', 'A [1].', $document);
    app(DocumentLibrary::class)->remove($document);

    actingAs($user)->getJson("/api/conversations/{$conversation->id}")
        ->assertOk()
        ->assertJsonPath('data.messages.1.citations.0.document_id', null)
        ->assertJsonPath('data.messages.1.citations.0.document_name', 'Gone.pdf')
        ->assertJsonPath('data.messages.1.citations.0.content', 'Passage from Gone.pdf.');
});

it('answers 404 to an employee or an admin who opens or deletes someone else\'s conversation', function (string $role, string $method) {
    $owner = User::factory()->create();
    $conversation = Conversation::factory()->for($owner)->create();
    historyExchange($conversation, 'Q', 'A [1].', Document::factory()->ready()->create());
    $other = $role === 'admin' ? User::factory()->admin()->create() : User::factory()->create();

    actingAs($other)->json($method, "/api/conversations/{$conversation->id}")->assertNotFound();

    expect(Conversation::query()->count())->toBe(1)
        ->and(Message::query()->count())->toBe(2)
        ->and(MessageCitation::query()->count())->toBe(1);
})->with(['employee', 'admin'])->with(['GET', 'DELETE']);

it('answers 404 for a conversation that does not exist', function (string $method) {
    actingAs(User::factory()->create())->json($method, '/api/conversations/999999')->assertNotFound();
})->with(['GET', 'DELETE']);

it('deletes the owner\'s conversation with its messages and citations', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $kept = Conversation::factory()->for($user)->create();
    $document = Document::factory()->ready()->create();
    historyExchange($conversation, 'Q', 'A [1].', $document);
    historyExchange($kept, 'Q', 'A [1].', $document);

    actingAs($user)->deleteJson("/api/conversations/{$conversation->id}")->assertNoContent();

    expect(Conversation::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(Message::query()->where('conversation_id', $conversation->id)->exists())->toBeFalse()
        ->and(Message::query()->count())->toBe(2)
        ->and(MessageCitation::query()->count())->toBe(1)
        ->and(Document::query()->whereKey($document->id)->exists())->toBeTrue();
    getJson("/api/conversations/{$conversation->id}")->assertNotFound();
});

it('answers 401 to a guest', function (string $method, string $path) {
    $conversation = Conversation::factory()->create();

    json($method, str_replace('{id}', (string) $conversation->id, $path))->assertUnauthorized();

    expect(Conversation::query()->count())->toBe(1);
})->with([
    'list' => ['GET', '/api/conversations'],
    'open' => ['GET', '/api/conversations/{id}'],
    'delete' => ['DELETE', '/api/conversations/{id}'],
]);
