<?php

use App\Contracts\AnswerGenerator;
use App\Contracts\Embedder;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Http\Controllers\MessageController;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\Message;
use App\Models\MessageCitation;
use App\Models\User;
use App\Services\DocumentLibrary;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeAnswerGenerator;
use Tests\Support\FakeEmbedder;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/**
 * A normalized 768-dimension vector pointing mostly along the first axis; a bigger tilt means a lower score.
 *
 * @return list<float>
 */
function chatVector(float $tilt = 0.0): array
{
    $vector = array_pad([1.0, $tilt], (int) config('documents.embedding_dimensions'), 0.0);
    $norm = sqrt(1 + $tilt * $tilt);

    return array_map(fn (float $v) => $v / $norm, $vector);
}

/** Store a ready document with one chunk per passage text; the first passage scores highest for any question. */
function documentWithPassages(string $name, string ...$passages): Document
{
    $document = Document::factory()->ready()->create(['original_name' => $name]);
    foreach (array_values($passages) as $i => $content) {
        DocumentChunk::query()->insert([
            'document_id' => $document->id,
            'position' => $i,
            'page' => $i + 1,
            'content' => $content,
            'embedding' => json_encode(chatVector($i * 0.1)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $document;
}

function askedEmbedder(): FakeEmbedder
{
    $fake = app()->get(Embedder::class);
    assert($fake instanceof FakeEmbedder);

    return $fake;
}

function generator(): FakeAnswerGenerator
{
    $fake = app()->get(AnswerGenerator::class);
    assert($fake instanceof FakeAnswerGenerator);

    return $fake;
}

/** Every question embeds along the first axis, so stored passages are retrieved in order. */
function questionsFindPassages(string ...$questions): void
{
    foreach ($questions as $question) {
        askedEmbedder()->withQueryVector($question, chatVector());
    }
}

/**
 * Parse a server-sent event stream into [event, data] pairs.
 *
 * @param  TestResponse<Response>  $response
 * @return list<array{event: string, data: mixed}>
 */
function sseEvents(TestResponse $response): array
{
    $events = [];
    foreach (preg_split('/\n\n/', trim($response->streamedContent())) as $block) {
        preg_match('/^event: (.*)$/m', $block, $event);
        preg_match('/^data: (.*)$/m', $block, $data);
        $events[] = ['event' => $event[1], 'data' => json_decode($data[1], true)];
    }

    return $events;
}

/** @return TestResponse<Response> */
function ask(Conversation $conversation, ?string $question): TestResponse
{
    return postJson("/api/conversations/{$conversation->id}/messages", ['question' => $question]);
}

/**
 * Start recording log lines; call the returned closure to read them.
 *
 * @return Closure(): list<MessageLogged>
 */
function captureLogs(): Closure
{
    /** @var ArrayObject<int, MessageLogged> $logged */
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, fn (MessageLogged $event) => $logged->append($event));

    return fn () => array_values($logged->getArrayCopy());
}

/**
 * The single log line with this message.
 *
 * @param  list<MessageLogged>  $logged
 */
function logLine(array $logged, string $message): MessageLogged
{
    $lines = array_values(array_filter($logged, fn (MessageLogged $e) => $e->message === $message));
    expect($lines)->toHaveCount(1);

    return $lines[0];
}

/**
 * The last event of an answer stream.
 *
 * @param  TestResponse<Response>  $response
 * @return array{event: string, data: mixed}
 */
function lastEvent(TestResponse $response): array
{
    $events = sseEvents($response);

    return $events[count($events) - 1];
}

it('starts a conversation owned by the user, titled from the question', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->postJson('/api/conversations', ['question' => "  How many   holidays\ndo I get per year, and how do I ask for them when my manager is away for a long time?"])
        ->assertCreated()
        ->assertJsonPath('data.title', 'How many holidays do I get per year, and how do I ask for them when my manager…');

    $conversation = Conversation::query()->sole();
    expect($conversation->user_id)->toBe($user->id)
        ->and(mb_strlen($conversation->title))->toBeLessThanOrEqual(80)
        ->and(Message::query()->count())->toBe(0)
        ->and(generator()->prompts)->toBe([]);
});

it('streams the answer as delta events, then saves both messages with the citation', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $document = documentWithPassages('Holidays.pdf', 'Employees get 25 days of paid holiday a year.');
    questionsFindPassages('How many holidays do I get?');
    generator()->answersWith('You get ', '25 days ', 'a year [1].');

    $response = actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'How many holidays do I get?']);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('text/event-stream')
        ->and($response->headers->get('X-Accel-Buffering'))->toBe('no');

    $events = sseEvents($response);
    $deltas = array_filter($events, fn (array $e) => $e['event'] === 'delta');
    expect(array_column($deltas, 'data'))->toBe([['text' => 'You get '], ['text' => '25 days '], ['text' => 'a year [1].']])
        ->and(end($events)['event'])->toBe('done');

    $message = end($events)['data']['message'];
    expect($message['role'])->toBe('assistant')
        ->and($message['content'])->toBe('You get 25 days a year [1].')
        ->and($message['not_found'])->toBeFalse()
        ->and($message['citations'])->toBe([[
            'number' => 1,
            'document_id' => $document->id,
            'document_name' => 'Holidays.pdf',
            'page' => 1,
            'content' => 'Employees get 25 days of paid holiday a year.',
        ]]);

    expect(Message::query()->orderBy('id')->get(['role', 'content'])->map(fn (Message $m) => [$m->role->value, $m->content])->all())
        ->toBe([['user', 'How many holidays do I get?'], ['assistant', 'You get 25 days a year [1].']]);
    expect(generator()->prompts[0]->passages)->toHaveCount(1)
        ->and(generator()->prompts[0]->input)->toContain('[1] (Holidays.pdf, page 1)')
        ->and($conversation->fresh()->last_message_at->isToday())->toBeTrue();
});

it('renumbers citations by first appearance and rewrites the markers', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    documentWithPassages('Policy.pdf', 'First passage.', 'Second passage.', 'Third passage.');
    questionsFindPassages('What does the policy say?');
    generator()->answersWith('See [3] and [1].');

    $done = lastEvent(actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'What does the policy say?']));

    expect($done['data']['message']['content'])->toBe('See [1] and [2].')
        ->and(array_map(fn (array $c) => [$c['number'], $c['content']], $done['data']['message']['citations']))
        ->toBe([[1, 'Third passage.'], [2, 'First passage.']]);
    expect(MessageCitation::query()->orderBy('number')->pluck('content')->all())->toBe(['Third passage.', 'First passage.']);
});

it('saves an answer citing only passages that were not sent as not found', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    documentWithPassages('Policy.pdf', 'One.', 'Two.', 'Three.', 'Four.', 'Five.');
    questionsFindPassages('What does the policy say?');
    generator()->answersWith('It says so [7].');

    $done = lastEvent(actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'What does the policy say?']));

    expect(generator()->prompts[0]->passages)->toHaveCount(5)
        ->and($done['data']['message']['content'])->toBe('It says so.')
        ->and($done['data']['message']['citations'])->toBe([])
        ->and($done['data']['message']['not_found'])->toBeTrue()
        ->and(Message::query()->where('role', 'assistant')->sole()->not_found)->toBeTrue()
        ->and(MessageCitation::query()->count())->toBe(0);
});

it('still asks the model when nothing relevant is found, and saves the reply as not found', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    generator()->answersWith("The documents don't contain the answer.");

    $done = lastEvent(actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'Who won the 1998 World Cup?']));

    expect(generator()->prompts)->toHaveCount(1)
        ->and(generator()->prompts[0]->passages)->toBe([])
        ->and(generator()->prompts[0]->input)->toContain('Passages: none.')
        ->and($done['data']['message']['not_found'])->toBeTrue();
});

it('sends a follow-up with the previous question in the search and the last 3 exchanges in the prompt', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    foreach (range(1, 4) as $turn) {
        $conversation->messages()->forceCreate(['role' => 'user', 'content' => "Question {$turn}?"]);
        $conversation->messages()->forceCreate(['role' => 'assistant', 'content' => "Answer {$turn} [1]."]);
    }
    documentWithPassages('Expenses.pdf', 'Meals are refunded up to 30 euros.');
    questionsFindPassages("Question 4?\nAnd for contractors?");
    generator()->answersWith('The same [1].');

    actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'And for contractors?'])->streamedContent();

    expect(askedEmbedder()->queries)->toBe(["Question 4?\nAnd for contractors?"]);
    $prompt = generator()->prompts[0];
    expect(array_map(fn ($exchange) => [$exchange->question, $exchange->answer], $prompt->history))
        ->toBe([['Question 2?', 'Answer 2.'], ['Question 3?', 'Answer 3.'], ['Question 4?', 'Answer 4.']])
        ->and($prompt->input)->toEndWith('Question: And for contractors?')
        ->and($prompt->passages)->toHaveCount(1);

    $estimated = (int) ceil((mb_strlen($prompt->instructions) + mb_strlen($prompt->input)
        + array_sum(array_map(fn ($e) => mb_strlen($e->question) + mb_strlen($e->answer), $prompt->history))) / (int) config('chat.chars_per_token'));
    expect($estimated)->toBeLessThanOrEqual((int) config('chat.prompt_token_budget'));
});

it('answers 404 to anyone but the owner, admins included, and generates nothing', function (string $role) {
    $conversation = Conversation::factory()->create();
    $other = $role === 'admin' ? User::factory()->admin()->create() : User::factory()->create();

    actingAs($other)->postJson("/api/conversations/{$conversation->id}/messages", ['question' => 'Anything?'])->assertNotFound();
    actingAs($other)->postJson("/api/conversations/{$conversation->id}/messages", ['question' => ''])->assertNotFound();

    expect(generator()->prompts)->toBe([])
        ->and(askedEmbedder()->queries)->toBe([])
        ->and(Message::query()->count())->toBe(0);
})->with(['employee', 'admin']);

it('answers 404 for a conversation that does not exist', function () {
    actingAs(User::factory()->create())->postJson('/api/conversations/999/messages', ['question' => 'Anything?'])->assertNotFound();
});

it('answers 401 to a guest on both endpoints', function () {
    $conversation = Conversation::factory()->create();

    postJson('/api/conversations', ['question' => 'Anything?'])->assertUnauthorized();
    postJson("/api/conversations/{$conversation->id}/messages", ['question' => 'Anything?'])->assertUnauthorized();

    expect(Conversation::query()->count())->toBe(1)->and(generator()->prompts)->toBe([]);
});

it('answers 401 to a deactivated user', function () {
    $user = User::factory()->deactivated()->create();

    actingAs($user)->postJson('/api/conversations', ['question' => 'Anything?'])->assertUnauthorized();
});

it('rejects an empty or too long question with 422', function (mixed $question) {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();

    actingAs($user)->postJson('/api/conversations', ['question' => $question])->assertUnprocessable()->assertJsonValidationErrors('question');
    ask($conversation, $question)->assertUnprocessable()->assertJsonValidationErrors('question');

    expect(generator()->prompts)->toBe([])->and(Conversation::query()->count())->toBe(1);
})->with([
    'missing' => null,
    'empty' => '',
    'blank' => '   ',
    'over 2,000 characters' => str_repeat('a', 2001),
]);

it('accepts a question of exactly 2,000 characters', function () {
    $user = User::factory()->create();

    actingAs($user)->postJson('/api/conversations', ['question' => str_repeat('a', 2000)])->assertCreated();
});

it('limits each user to 6 questions a minute, before any provider is called', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    actingAs($user);

    foreach (range(1, 6) as $i) {
        ask($conversation, "Question {$i}?")->assertOk()->streamedContent();
    }

    ask($conversation, 'Question 7?')
        ->assertTooManyRequests()
        ->assertExactJson(['message' => "You're asking too fast. Wait a moment and try again."]);

    expect(generator()->prompts)->toHaveCount(6)
        ->and(askedEmbedder()->queries)->toHaveCount(6);

    // Another user has their own allowance.
    $other = User::factory()->create();
    actingAs($other);
    ask(Conversation::factory()->for($other)->create(), 'Question?')->assertOk();
});

it('ends with an error event and saves nothing when the provider fails mid-stream', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    generator()->answersWith('You get ', '25 days')->failsWith(AiProviderUnavailable::because(new RuntimeException('429 from Groq: org_abc tokens'), 429));

    $events = sseEvents(actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'How many holidays?']));

    expect(array_column($events, 'event'))->toBe(['delta', 'delta', 'error'])
        ->and(end($events)['data'])->toBe(['message' => MessageController::BUSY])
        ->and(Message::query()->count())->toBe(0)
        ->and(json_encode($events))->not->toContain('org_abc');
});

it('ends with the misconfigured message when the key is rejected mid-stream', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    generator()->answersWith('Hello')->failsWith(AiProviderMisconfigured::because(new RuntimeException('401'), 401));

    $events = sseEvents(actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'Hello?']));

    expect(end($events))->toBe(['event' => 'error', 'data' => ['message' => MessageController::MISCONFIGURED]])
        ->and(Message::query()->count())->toBe(0);
});

it('sends a generic error event for an unexpected failure, without its details', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    generator()->answersWith('Hello')->failsWith(new LogicException('secret internal detail'));

    $events = sseEvents(actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'Hello?']));

    expect(end($events))->toBe(['event' => 'error', 'data' => ['message' => MessageController::FAILED]])
        ->and(json_encode($events))->not->toContain('secret internal detail')
        ->and(Message::query()->count())->toBe(0);
});

it('answers JSON 503 when a provider fails before the stream starts', function (Throwable $failure, string $readable, string $where) {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    if ($where === 'embedding') {
        askedEmbedder()->alwaysFailWith($failure);
    } else {
        generator()->answersWith()->failsWith($failure);
    }

    actingAs($user)->postJson("/api/conversations/{$conversation->id}/messages", ['question' => 'Hello?'])
        ->assertStatus(503)
        ->assertExactJson(['message' => $readable]);

    expect(Message::query()->count())->toBe(0);
})->with([
    'embedding busy' => [fn () => AiProviderUnavailable::because(new RuntimeException('raw'), 429), MessageController::BUSY, 'embedding'],
    'embedding key rejected' => [fn () => AiProviderMisconfigured::because(new RuntimeException('raw'), 401), MessageController::MISCONFIGURED, 'embedding'],
    'generation busy' => [fn () => AiProviderUnavailable::because(new RuntimeException('raw'), 503), MessageController::BUSY, 'generation'],
    'generation key rejected' => [fn () => AiProviderMisconfigured::because(new RuntimeException('raw'), 401), MessageController::MISCONFIGURED, 'generation'],
]);

it('keeps a citation\'s name and passage when its document is deleted', function () {
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    $document = documentWithPassages('Holidays.pdf', 'Employees get 25 days of paid holiday a year.');
    questionsFindPassages('How many holidays?');
    generator()->answersWith('25 days [1].');
    actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'How many holidays?'])->streamedContent();

    app(DocumentLibrary::class)->remove($document);

    $citation = MessageCitation::query()->sole();
    expect(Document::query()->find($document->id))->toBeNull()
        ->and($citation->document_id)->toBeNull()
        ->and($citation->document_name)->toBe('Holidays.pdf')
        ->and($citation->page)->toBe(1)
        ->and($citation->content)->toBe('Employees get 25 days of paid holiday a year.');
});

it('logs counts, tokens and duration of each answer, never its text', function () {
    $logs = captureLogs();
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    documentWithPassages('Holidays.pdf', 'Secret passage about holidays.');
    questionsFindPassages('Secret question about holidays?');
    generator()->answersWith('Secret answer [1].');

    actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'Secret question about holidays?'])->streamedContent();

    $finished = logLine($logs(), 'chat.answer.finished');
    expect($finished->level)->toBe('info')
        ->and($finished->context)->toMatchArray([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'passages' => 1,
            'citations' => 1,
            'not_found' => false,
            'tokens' => 42,
        ])
        ->and($finished->context['duration_ms'])->toBeInt()
        ->and(json_encode(array_map(fn (MessageLogged $e) => [$e->message, $e->context], $logs())))->not->toContain('Secret');
});

it('logs a warning with the provider status when generation fails', function () {
    $logs = captureLogs();
    $user = User::factory()->create();
    $conversation = Conversation::factory()->for($user)->create();
    generator()->answersWith('Secret partial')->failsWith(AiProviderUnavailable::because(new RuntimeException('raw'), 429));

    actingAs($user)->post("/api/conversations/{$conversation->id}/messages", ['question' => 'Secret question?'])->streamedContent();

    $failed = logLine($logs(), 'chat.answer.failed');
    expect($failed->level)->toBe('warning')
        ->and($failed->context)->toMatchArray(['conversation_id' => $conversation->id, 'error' => 'AiProviderUnavailable', 'status' => 429])
        ->and(json_encode(array_map(fn (MessageLogged $e) => [$e->message, $e->context], $logs())))->not->toContain('Secret');
});
