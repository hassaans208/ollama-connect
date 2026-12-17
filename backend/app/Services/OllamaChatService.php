<?php

namespace App\Services;

use Generator;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin client around Ollama's /api/chat and /api/tags endpoints, with a
 * bounded timeout and automatic retry on transient connection failures
 * (before any streamed bytes have been consumed).
 */
class OllamaChatService
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeout = 120,
        private readonly int $retries = 2,
        private readonly int $retryDelayMs = 200,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function models(): array
    {
        $response = Http::timeout($this->timeout)
            ->retry($this->retries, $this->retryDelayMs)
            ->get($this->url('/api/tags'));

        if (! $response->ok()) {
            throw new RuntimeException('Failed to fetch models from Ollama.');
        }

        return $response->json('models', []);
    }

    /**
     * Streams a chat completion from Ollama, yielding each decoded NDJSON
     * chunk as it arrives (`{message: {content}, done, ...}`).
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return Generator<int, array<string, mixed>>
     */
    public function streamChat(string $model, array $messages): Generator
    {
        $response = Http::withOptions(['stream' => true])
            ->timeout($this->timeout)
            ->retry($this->retries, $this->retryDelayMs)
            ->post($this->url('/api/chat'), [
                'model' => $model,
                'messages' => $messages,
                'stream' => true,
            ]);

        if (! $response->ok()) {
            throw new RuntimeException('Ollama chat request failed: '.$response->body());
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        while (! $body->eof()) {
            $buffer .= $body->read(1024);

            while (($newlinePosition = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newlinePosition));
                $buffer = substr($buffer, $newlinePosition + 1);

                if ($line === '') {
                    continue;
                }

                $decoded = json_decode($line, true);

                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        }

        $remaining = trim($buffer);

        if ($remaining !== '') {
            $decoded = json_decode($remaining, true);

            if (is_array($decoded)) {
                yield $decoded;
            }
        }
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }
}
