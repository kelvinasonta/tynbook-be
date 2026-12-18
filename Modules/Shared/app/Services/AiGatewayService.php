<?php

namespace Modules\Shared\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Shared\Support\SecurityHelpers;
use RuntimeException;
use Throwable;

class AiGatewayService
{
    public function configuredProvider(): string
    {
        $preferred = strtolower(trim((string) config('services.ai.provider', 'gemini')));

        if ($preferred === 'local') {
            return 'local';
        }

        if ($preferred === 'gemini' && $this->hasGeminiKey()) {
            return 'gemini';
        }

        if ($preferred === 'openai' && $this->hasOpenAiKey()) {
            return 'openai';
        }

        // Cross-fallback if the preferred key is absent but the alternate provider is configured
        if ($this->hasGeminiKey()) {
            return 'gemini';
        }

        if ($this->hasOpenAiKey()) {
            return 'openai';
        }

        return 'local';
    }

    public function hasExternalProvider(): bool
    {
        return $this->configuredProvider() !== 'local';
    }

    /**
     * Request a structured JSON object from the configured LLM provider.
     *
     * @param  array<string, mixed>  $options
     * @return array{data: array<string, mixed>, provider: string, model: string, latency_ms: int}|null
     */
    public function generateJson(string $systemPrompt, string $userPrompt, array $options = []): ?array
    {
        $provider = $this->configuredProvider();
        if ($provider === 'local') {
            return null;
        }

        $timeout = max(5, min(60, (int) ($options['timeout'] ?? config('services.ai.timeout', 20))));
        $temperature = (float) ($options['temperature'] ?? 0.1);
        $startedAt = microtime(true);

        try {
            $result = match ($provider) {
                'gemini' => $this->callGemini($systemPrompt, $userPrompt, $timeout, $temperature),
                'openai' => $this->callOpenAi($systemPrompt, $userPrompt, $timeout, $temperature),
                default => null,
            };

            if ($result === null) {
                return null;
            }

            return [
                'data' => $result['data'],
                'provider' => $provider,
                'model' => $result['model'],
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ];
        } catch (Throwable $e) {
            $safeErr = SecurityHelpers::redactSecrets($e->getMessage(), [
                (string) config('services.ai.gemini.api_key'),
                (string) config('services.ai.openai.api_key'),
            ]);
            Log::warning('TynBook AI gateway call failed; falling back to local parser.', [
                'provider' => $provider,
                'error' => Str::limit($safeErr, 300),
            ]);

            return null;
        }
    }

    /**
     * @return array{data: array<string, mixed>, model: string}
     */
    private function callGemini(string $systemPrompt, string $userPrompt, int $timeout, float $temperature): array
    {
        $apiKey = trim((string) config('services.ai.gemini.api_key'));
        $model = trim((string) config('services.ai.gemini.model', 'gemini-2.5-flash')) ?: 'gemini-2.5-flash';
        $baseUrl = rtrim((string) config('services.ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');

        $endpoint = "{$baseUrl}/models/{$model}:generateContent";

        $response = Http::acceptJson()
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->timeout($timeout)
            ->post($endpoint, [
                'systemInstruction' => [
                    'parts' => [
                        ['text' => $systemPrompt],
                    ],
                ],
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $userPrompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => $temperature,
                    'responseMimeType' => 'application/json',
                ],
            ]);

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException('Gemini error ('.$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = (string) ($response->json('candidates.0.content.parts.0.text') ?? '');
        $decoded = $this->decodeJsonPayload($text);

        return [
            'data' => $decoded,
            'model' => $model,
        ];
    }

    /**
     * @return array{data: array<string, mixed>, model: string}
     */
    private function callOpenAi(string $systemPrompt, string $userPrompt, int $timeout, float $temperature): array
    {
        $apiKey = trim((string) config('services.ai.openai.api_key'));
        $model = trim((string) config('services.ai.openai.model', 'gpt-4o-mini')) ?: 'gpt-4o-mini';
        $baseUrl = rtrim((string) config('services.ai.openai.base_url', 'https://api.openai.com/v1'), '/');

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout($timeout)
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'temperature' => $temperature,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException('OpenAI error ('.$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = (string) ($response->json('choices.0.message.content') ?? '');
        $decoded = $this->decodeJsonPayload($text);

        return [
            'data' => $decoded,
            'model' => $model,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonPayload(string $raw): array
    {
        $trimmed = trim($raw);
        // Strip markdown code fences if a model wraps JSON despite mime type
        if (str_starts_with($trimmed, '```')) {
            $trimmed = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $trimmed) ?? $trimmed;
        }

        $decoded = json_decode(trim($trimmed), true);
        if (! is_array($decoded)) {
            throw new RuntimeException('AI provider returned non-JSON payload.');
        }

        return $decoded;
    }

    private function hasGeminiKey(): bool
    {
        return trim((string) config('services.ai.gemini.api_key', '')) !== '';
    }

    private function hasOpenAiKey(): bool
    {
        return trim((string) config('services.ai.openai.api_key', '')) !== '';
    }
}
