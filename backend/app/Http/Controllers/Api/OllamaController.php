<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\OllamaChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OllamaController extends Controller
{
    public function models(OllamaChatService $ollama)
    {
        $models = collect($ollama->models())->map(fn ($m) => [
            'id' => $m['name'],
            'name' => $m['name'],
            'description' => 'Local Ollama model — '.($m['details']['parameter_size'] ?? 'unknown size'),
            'enabled' => true,
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Models fetched successfully.',
            'data' => $models,
        ]);
    }

    public function chat(Request $request, OllamaChatService $ollama): StreamedResponse
    {
        $validated = $request->validate([
            'model' => 'required|string',
            'sessionId' => 'nullable|integer',
            'message' => 'required|string',
        ]);

        $user = $request->user();
        $session = $this->resolveSession($user->id, $validated);

        ChatMessage::create([
            'chat_session_id' => $session->id,
            'role' => ChatMessage::ROLE_USER,
            'content' => $validated['message'],
        ]);

        $history = $session->messages()
            ->get()
            ->map(fn (ChatMessage $m) => ['role' => $m->role, 'content' => $m->content])
            ->all();

        return response()->stream(function () use ($ollama, $session, $validated, $history) {
            $full = '';

            foreach ($ollama->streamChat($validated['model'], $history) as $chunk) {
                $delta = $chunk['message']['content'] ?? '';
                $done = (bool) ($chunk['done'] ?? false);
                $full .= $delta;

                echo 'data: '.json_encode([
                    'sessionId' => $session->id,
                    'delta' => $delta,
                    'done' => $done,
                ])."\n\n";

                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();

                if ($done) {
                    $tokens = ($chunk['eval_count'] ?? 0) + ($chunk['prompt_eval_count'] ?? 0);

                    ChatMessage::create([
                        'chat_session_id' => $session->id,
                        'role' => ChatMessage::ROLE_ASSISTANT,
                        'content' => $full,
                        'tokens_used' => $tokens,
                    ]);
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    public function sessions(Request $request)
    {
        $sessions = $request->user()->chatSessions()
            ->orderByDesc('updated_at')
            ->get(['id', 'title', 'model', 'created_at', 'updated_at']);

        return response()->json([
            'success' => true,
            'message' => 'Sessions fetched.',
            'data' => $sessions,
        ]);
    }

    public function sessionDetail(Request $request, int $id)
    {
        $session = $request->user()->chatSessions()->findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Session fetched.',
            'data' => [
                'id' => $session->id,
                'title' => $session->title,
                'model' => $session->model,
                'messages' => $session->messages()->get(['role', 'content', 'tokens_used', 'created_at']),
            ],
        ]);
    }

    public function deleteSession(Request $request, int $id)
    {
        $session = $request->user()->chatSessions()->findOrFail($id);
        $session->delete();

        return response()->json(['success' => true, 'message' => 'Session deleted.']);
    }

    /**
     * @param  array{model: string, sessionId: ?int, message: string}  $validated
     */
    private function resolveSession(int $userId, array $validated): ChatSession
    {
        if (! empty($validated['sessionId'])) {
            return ChatSession::where('user_id', $userId)->findOrFail($validated['sessionId']);
        }

        return ChatSession::create([
            'user_id' => $userId,
            'model' => $validated['model'],
            'title' => (string) Str::of($validated['message'])->limit(60),
        ]);
    }
}
