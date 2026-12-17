<?php

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use Illuminate\Support\Facades\Http;

function fakeOllamaStreamBody(array $deltas, int $promptTokens = 10, int $evalTokens = 5): string
{
    $lines = [];

    foreach ($deltas as $delta) {
        $lines[] = json_encode(['message' => ['content' => $delta], 'done' => false]);
    }

    $lines[] = json_encode([
        'message' => ['content' => ''],
        'done' => true,
        'prompt_eval_count' => $promptTokens,
        'eval_count' => $evalTokens,
    ]);

    return implode("\n", $lines)."\n";
}

function authHeaders(User $user): array
{
    return ['Authorization' => 'Bearer '.$user->createToken('api')->plainTextToken];
}

it('streams a chat response over SSE and persists both turns with token usage', function () {
    Http::fake([
        '*/api/chat' => Http::response(fakeOllamaStreamBody(['Hel', 'lo'], promptTokens: 12, evalTokens: 7)),
    ]);

    $user = User::factory()->create();

    $response = $this->withHeaders(authHeaders($user))
        ->post('/backend/api/chat', ['model' => 'llama3.1:8b', 'message' => 'Hi there']);

    $response->assertOk();
    $response->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');

    $streamed = $response->streamedContent();

    expect($streamed)->toContain('data: ')
        ->and($streamed)->toContain('"delta":"Hel"')
        ->and($streamed)->toContain('"done":true');

    $session = ChatSession::sole();
    expect($session->user_id)->toBe($user->id);

    $messages = ChatMessage::where('chat_session_id', $session->id)->orderBy('id')->get();
    expect($messages)->toHaveCount(2);
    expect($messages[0]->role)->toBe('user')->and($messages[0]->content)->toBe('Hi there');
    expect($messages[1]->role)->toBe('assistant')
        ->and($messages[1]->content)->toBe('Hello')
        ->and($messages[1]->tokens_used)->toBe(19);
});

it('continues an existing session with full prior history sent to Ollama', function () {
    // A closure fake (rather than a single static Http::response(...)) builds a
    // fresh response/body stream per matching request; a static fake reuses the
    // same stream object, which would already be exhausted by the second call.
    Http::fake(['*/api/chat' => fn () => Http::response(fakeOllamaStreamBody(['Sure!']))]);

    $user = User::factory()->create();
    $headers = authHeaders($user);

    $first = $this->withHeaders($headers)
        ->post('/backend/api/chat', ['model' => 'llama3.1:8b', 'message' => 'What is 2+2?']);
    $first->streamedContent(); // drive the stream callback so its DB writes actually happen

    $sessionId = ChatSession::sole()->id;

    $second = $this->withHeaders($headers)->post('/backend/api/chat', [
        'model' => 'llama3.1:8b',
        'sessionId' => $sessionId,
        'message' => 'And times 2?',
    ]);
    $second->assertOk();
    $second->streamedContent();

    expect(ChatSession::count())->toBe(1);
    expect(ChatMessage::where('chat_session_id', $sessionId)->count())->toBe(4);

    Http::assertSent(function ($request) {
        $contents = collect($request->data()['messages'] ?? [])->pluck('content')->all();

        return in_array('What is 2+2?', $contents, true) && in_array('And times 2?', $contents, true);
    });
});

it('prevents one user from reading, continuing, or deleting another user\'s session', function () {
    Http::fake(['*/api/chat' => Http::response(fakeOllamaStreamBody(['hi']))]);

    $owner = User::factory()->create();
    $intruder = User::factory()->create();

    $session = ChatSession::factory()->for($owner)->create();

    $this->withHeaders(authHeaders($intruder))
        ->getJson("/backend/api/sessions/{$session->id}")
        ->assertStatus(404);

    $this->withHeaders(authHeaders($intruder))
        ->post('/backend/api/chat', [
            'model' => 'llama3.1:8b',
            'sessionId' => $session->id,
            'message' => 'gimme the history',
        ])->assertStatus(404);

    $this->withHeaders(authHeaders($intruder))
        ->deleteJson("/backend/api/sessions/{$session->id}")
        ->assertStatus(404);

    expect(ChatSession::find($session->id))->not->toBeNull();
});

it('lists only the authenticated user\'s own sessions', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();

    ChatSession::factory()->for($user)->count(2)->create();
    ChatSession::factory()->for($otherUser)->create();

    $response = $this->withHeaders(authHeaders($user))->getJson('/backend/api/sessions');

    $response->assertOk()->assertJsonCount(2, 'data');
});

it('retries the Ollama request on a transient connection failure', function () {
    Http::fakeSequence('*/api/chat')
        ->pushStatus(500)
        ->push(fakeOllamaStreamBody(['recovered']));

    $user = User::factory()->create();

    $response = $this->withHeaders(authHeaders($user))
        ->post('/backend/api/chat', ['model' => 'llama3.1:8b', 'message' => 'retry please']);

    $response->assertOk();
    expect($response->streamedContent())->toContain('recovered');

    Http::assertSentCount(2);
});
