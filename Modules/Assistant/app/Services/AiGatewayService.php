<?php

namespace Modules\Assistant\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Shared\Contracts\AiTranscriptionContract;
use Modules\Shared\Support\SecurityHelpers;
use RuntimeException;
use Throwable;

class AiGatewayService implements AiTranscriptionContract
{
    public const TIER_FREE = 'free';

    public const TIER_LOW = 'low';

    public const TIER_HIGH = 'high';

    private const OPENAI_COMPATIBLE_PROVIDERS = ['openai', 'deepseek', 'groq', 'openrouter'];

    /** @var array{tier: string, provider: string, model: string, latency_ms: int, usage: array{prompt_tokens: int, completion_tokens: int}}|null */
    private ?array $lastCallMeta = null;

    public function configuredProvider(): string
    {
        $preferred = strtolower(trim((string) config('services.ai.provider', 'gemini')));

        if ($preferred === 'local') {
            return 'local';
        }

        foreach (array_unique([$preferred, 'gemini', 'deepseek', 'openai', 'anthropic', 'groq', 'openrouter']) as $candidate) {
            if ($this->providerHasKey($candidate)) {
                return $candidate;
            }
        }

        return 'local';
    }

    public function hasExternalProvider(): bool
    {
        if ($this->configuredProvider() !== 'local') {
            return true;
        }

        foreach ([self::TIER_FREE, self::TIER_LOW, self::TIER_HIGH] as $tier) {
            if ($this->resolveExplicitTierTarget($tier) !== null) {
                return true;
            }
        }

        return false;
    }

    public function hasDistinctTier(string $tier): bool
    {
        $freeTarget = $this->resolveTierTarget(self::TIER_FREE);
        $target = $this->resolveTierTarget($tier);
        if ($target === null) {
            return false;
        }
        if ($freeTarget === null) {
            return true;
        }

        return $this->targetFingerprint($target) !== $this->targetFingerprint($freeTarget);
    }

    /**
     * @return array{tier: string, provider: string, model: string, latency_ms: int, usage: array{prompt_tokens: int, completion_tokens: int}}|null
     */
    public function lastCallMeta(): ?array
    {
        return $this->lastCallMeta;
    }

    /**
     * Extract structured JSON from an uploaded image (JPEG/PNG/WEBP) or PDF document using Gemini or Anthropic/OpenAI multimodal.
     *
     * @param  array<string, mixed>  $options
     * @return array{data: array<string, mixed>, provider: string, model: string, tier: string, usage: array{prompt_tokens: int, completion_tokens: int}, latency_ms: int}|null
     */
    public function generateJsonFromMedia(
        string $bytes,
        string $mimeType,
        string $systemPrompt,
        string $userPrompt,
        int $timeout = 30,
        array $options = [],
    ): ?array {
        $requestedTier = $this->normalizeTier((string) ($options['tier'] ?? self::TIER_HIGH));
        $tierTarget = $this->resolveTierTarget($requestedTier);

        $apiKey = '';
        $model = '';
        $baseUrl = '';
        $resolvedTier = $requestedTier;

        if ($tierTarget !== null && $tierTarget['provider'] === 'gemini') {
            $apiKey = $tierTarget['api_key'];
            $model = $tierTarget['model'];
            $baseUrl = $tierTarget['base_url'];
            $resolvedTier = $tierTarget['tier'];
        } elseif ($this->hasGeminiKey()) {
            $apiKey = trim((string) config('services.ai.gemini.api_key'));
            $model = trim((string) config('services.ai.gemini.model', 'gemini-2.5-flash')) ?: 'gemini-2.5-flash';
            $baseUrl = rtrim((string) config('services.ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        } else {
            return null;
        }

        $cleanMime = strtolower(trim(explode(';', $mimeType)[0])) ?: 'image/jpeg';
        $startedAt = microtime(true);

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->timeout($timeout)
                ->post("{$baseUrl}/models/{$model}:generateContent", [
                    'systemInstruction' => [
                        'parts' => [['text' => $systemPrompt]],
                    ],
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            ['text' => $userPrompt],
                            [
                                'inlineData' => [
                                    'mimeType' => $cleanMime,
                                    'data' => base64_encode($bytes),
                                ],
                            ],
                        ],
                    ]],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'responseMimeType' => 'application/json',
                        'maxOutputTokens' => 1500,
                    ],
                ]);

            if ($response->failed()) {
                return null;
            }

            $text = (string) ($response->json('candidates.0.content.parts.0.text') ?? '');
            $decoded = $this->decodeJsonPayload($text);
            $usage = [
                'prompt_tokens' => (int) ($response->json('usageMetadata.promptTokenCount') ?? 0),
                'completion_tokens' => (int) ($response->json('usageMetadata.candidatesTokenCount') ?? 0),
            ];
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
            $this->lastCallMeta = [
                'tier' => $resolvedTier,
                'provider' => 'gemini',
                'model' => $model,
                'latency_ms' => $latencyMs,
                'usage' => $usage,
            ];

            return [
                'data' => $decoded,
                'provider' => 'gemini',
                'model' => $model,
                'tier' => $resolvedTier,
                'usage' => $usage,
                'latency_ms' => $latencyMs,
            ];
        } catch (Throwable $e) {
            Log::warning('TynBook multimodal AI extraction failed.', [
                'error' => SecurityHelpers::redactSecrets($e->getMessage(), [$apiKey]),
            ]);

            return null;
        }
    }

    /**
     * Transcribe audio bytes (e.g. .ogg voice note or browser audio upload) to plain text.
     */
    public function transcribeAudio(string $audioBytes, string $mimeType, ?string $vocabularyHint = null): string
    {
        $provider = $this->configuredProvider();
        if ($provider === 'local') {
            throw new RuntimeException('Voice transcription requires a configured DeepSeek, Gemini, or OpenAI API key.');
        }

        $cleanMime = strtolower(trim(explode(';', $mimeType)[0])) ?: 'audio/ogg';
        $hint = trim((string) ($vocabularyHint ?? ''));

        if ($provider === 'deepseek') {
            $isDeepSeekAsrFormat = in_array($cleanMime, ['audio/ogg', 'application/ogg', 'audio/opus', 'audio/wav', 'audio/x-wav'], true);
            if ($isDeepSeekAsrFormat) {
                return $this->transcribeWithDeepSeekAsr($audioBytes, $cleanMime);
            }

            if ($this->hasGeminiKey()) {
                return $this->transcribeWithGemini($audioBytes, $cleanMime, $hint);
            }

            if ($this->hasOpenAiKey()) {
                return $this->transcribeWithOpenAi($audioBytes, $cleanMime, $hint);
            }

            throw new RuntimeException('DeepSeek ASR accepts Ogg Opus or WAV audio. Send a WhatsApp voice note or configure a Gemini/OpenAI fallback key for browser recordings.');
        }

        if ($provider === 'gemini') {
            return $this->transcribeWithGemini($audioBytes, $cleanMime, $hint);
        }

        if ($provider === 'openai') {
            return $this->transcribeWithOpenAi($audioBytes, $cleanMime, $hint);
        }

        if ($this->hasGeminiKey()) {
            return $this->transcribeWithGemini($audioBytes, $cleanMime, $hint);
        }

        if ($this->hasOpenAiKey()) {
            return $this->transcribeWithOpenAi($audioBytes, $cleanMime, $hint);
        }

        throw new RuntimeException('Voice transcription requires a DeepSeek, Gemini, or OpenAI API key.');
    }

    private function transcribeWithDeepSeekAsr(string $audioBytes, string $cleanMime): string
    {
        $apiKey = trim((string) config('services.ai.deepseek.api_key'));
        $baseUrl = rtrim((string) config('services.ai.deepseek.base_url', 'https://api.deepseek.com/v1'), '/');
        $ext = in_array($cleanMime, ['audio/wav', 'audio/x-wav'], true) ? 'wav' : 'ogg';

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(35)
            ->attach('file', $audioBytes, "voice.{$ext}")
            ->post("{$baseUrl}/tools/asr");

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException('DeepSeek ASR error ('.$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = trim((string) ($response->json('text') ?? ''));
        if ($text === '') {
            throw new RuntimeException('Audio transcription returned an empty transcript.');
        }

        return $text;
    }

    private function transcribeWithGemini(string $audioBytes, string $cleanMime, string $hint): string
    {
        $apiKey = trim((string) config('services.ai.gemini.api_key'));
        $model = trim((string) config('services.ai.gemini.model', 'gemini-2.5-flash')) ?: 'gemini-2.5-flash';
        $baseUrl = rtrim((string) config('services.ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');

        $instruction = 'Transcribe this spoken business message accurately into plain text. '
            .($hint !== '' ? "Vocabulary context: {$hint} " : '')
            .'Return ONLY the exact transcript text without commentary.';

        $response = Http::acceptJson()
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->timeout(35)
            ->post("{$baseUrl}/models/{$model}:generateContent", [
                'contents' => [[
                    'role' => 'user',
                    'parts' => [
                        ['text' => $instruction],
                        [
                            'inlineData' => [
                                'mimeType' => $cleanMime,
                                'data' => base64_encode($audioBytes),
                            ],
                        ],
                    ],
                ]],
            ]);

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException('Gemini transcription error ('.$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = trim((string) ($response->json('candidates.0.content.parts.0.text') ?? ''));
        if ($text === '') {
            throw new RuntimeException('Audio transcription returned an empty transcript.');
        }

        return $text;
    }

    private function transcribeWithOpenAi(string $audioBytes, string $cleanMime, string $hint): string
    {
        $apiKey = trim((string) config('services.ai.openai.api_key'));
        $baseUrl = rtrim((string) config('services.ai.openai.base_url', 'https://api.openai.com/v1'), '/');
        $ext = match ($cleanMime) {
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/mp4', 'audio/m4a' => 'm4a',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/webm' => 'webm',
            default => 'ogg',
        };

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(35)
            ->attach('file', $audioBytes, "voice.{$ext}")
            ->post("{$baseUrl}/audio/transcriptions", array_filter([
                'model' => trim((string) config('services.ai.openai.whisper_model', 'whisper-1')) ?: 'whisper-1',
                'prompt' => $hint !== '' ? $hint : null,
            ]));

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException('OpenAI transcription error ('.$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = trim((string) ($response->json('text') ?? ''));
        if ($text === '') {
            throw new RuntimeException('Audio transcription returned an empty transcript.');
        }

        return $text;
    }

    /**
     * Request a structured JSON object from the configured LLM tier/provider with automatic escalation fallback.
     * Outbound-only: no tools, no callbacks, no API/database credentials ever leave TynBook.
     *
     * @param  array<string, mixed>  $options
     * @return array{data: array<string, mixed>, provider: string, model: string, tier: string, usage: array{prompt_tokens: int, completion_tokens: int}, latency_ms: int}|null
     */
    public function generateJson(string $systemPrompt, string $userPrompt, array $options = []): ?array
    {
        $requestedTier = $this->normalizeTier((string) ($options['tier'] ?? self::TIER_LOW));
        $escalate = (bool) ($options['escalate'] ?? true);
        $targets = $this->buildAttemptTargets($requestedTier, $escalate);

        if ($targets === []) {
            return null;
        }

        $timeout = max(5, min(60, (int) ($options['timeout'] ?? config('services.ai.timeout', 20))));
        $temperature = (float) ($options['temperature'] ?? 0.1);

        foreach ($targets as $target) {
            $startedAt = microtime(true);
            try {
                $result = $this->dispatchJsonTarget($target, $systemPrompt, $userPrompt, $timeout, $temperature);
                if ($result === null) {
                    continue;
                }

                $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
                $usage = $result['usage'];
                $meta = [
                    'tier' => $target['tier'],
                    'provider' => $target['provider'],
                    'model' => $result['model'],
                    'latency_ms' => $latencyMs,
                    'usage' => $usage,
                ];
                $this->lastCallMeta = $meta;

                return [
                    'data' => $result['data'],
                    'provider' => $target['provider'],
                    'model' => $result['model'],
                    'tier' => $target['tier'],
                    'usage' => $usage,
                    'latency_ms' => $latencyMs,
                ];
            } catch (Throwable $e) {
                $safeErr = SecurityHelpers::redactSecrets($e->getMessage(), $this->allConfiguredSecrets());
                Log::warning('TynBook AI tier call failed; checking next escalation target.', [
                    'tier' => $target['tier'],
                    'provider' => $target['provider'],
                    'model' => $target['model'],
                    'error' => Str::limit($safeErr, 300),
                ]);
            }
        }

        return null;
    }

    /**
     * @param  array{tier: string, provider: string, model: string, api_key: string, base_url: string}  $target
     * @return array{data: array<string, mixed>, model: string, usage: array{prompt_tokens: int, completion_tokens: int}}|null
     */
    private function dispatchJsonTarget(
        array $target,
        string $systemPrompt,
        string $userPrompt,
        int $timeout,
        float $temperature,
    ): ?array {
        if ($target['provider'] === 'gemini') {
            return $this->callGemini(
                apiKey: $target['api_key'],
                model: $target['model'],
                baseUrl: $target['base_url'],
                systemPrompt: $systemPrompt,
                userPrompt: $userPrompt,
                timeout: $timeout,
                temperature: $temperature,
            );
        }

        if ($target['provider'] === 'anthropic') {
            return $this->callAnthropicJson(
                apiKey: $target['api_key'],
                model: $target['model'],
                baseUrl: $target['base_url'],
                systemPrompt: $systemPrompt,
                userPrompt: $userPrompt,
                timeout: $timeout,
                temperature: $temperature,
            );
        }

        if (in_array($target['provider'], self::OPENAI_COMPATIBLE_PROVIDERS, true)) {
            return $this->callOpenAiCompatibleJson(
                providerLabel: ucfirst($target['provider']),
                apiKey: $target['api_key'],
                model: $target['model'],
                baseUrl: $target['base_url'],
                systemPrompt: $systemPrompt,
                userPrompt: $userPrompt,
                timeout: $timeout,
                temperature: $temperature,
            );
        }

        return null;
    }

    /**
     * @return array{data: array<string, mixed>, model: string, usage: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function callGemini(
        string $apiKey,
        string $model,
        string $baseUrl,
        string $systemPrompt,
        string $userPrompt,
        int $timeout,
        float $temperature,
    ): array {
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
                    'maxOutputTokens' => 1200,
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
            'usage' => [
                'prompt_tokens' => (int) ($response->json('usageMetadata.promptTokenCount') ?? 0),
                'completion_tokens' => (int) ($response->json('usageMetadata.candidatesTokenCount') ?? 0),
            ],
        ];
    }

    /**
     * @return array{data: array<string, mixed>, model: string, usage: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function callAnthropicJson(
        string $apiKey,
        string $model,
        string $baseUrl,
        string $systemPrompt,
        string $userPrompt,
        int $timeout,
        float $temperature,
    ): array {
        $response = Http::acceptJson()
            ->withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
            ])
            ->timeout($timeout)
            ->post("{$baseUrl}/messages", [
                'model' => $model,
                'max_tokens' => 1200,
                'temperature' => $temperature,
                'system' => $systemPrompt."\n\nRespond with ONLY a valid raw JSON object.",
                'messages' => [
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException('Anthropic error ('.$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = (string) ($response->json('content.0.text') ?? '');
        $decoded = $this->decodeJsonPayload($text);

        return [
            'data' => $decoded,
            'model' => $model,
            'usage' => [
                'prompt_tokens' => (int) ($response->json('usage.input_tokens') ?? 0),
                'completion_tokens' => (int) ($response->json('usage.output_tokens') ?? 0),
            ],
        ];
    }

    /**
     * @return array{data: array<string, mixed>, model: string, usage: array{prompt_tokens: int, completion_tokens: int}}
     */
    private function callOpenAiCompatibleJson(
        string $providerLabel,
        string $apiKey,
        string $model,
        string $baseUrl,
        string $systemPrompt,
        string $userPrompt,
        int $timeout,
        float $temperature,
    ): array {
        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout($timeout)
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'temperature' => $temperature,
                'max_tokens' => 1200,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        if ($response->failed()) {
            $err = (string) ($response->json('error.message') ?? $response->body());
            throw new RuntimeException("{$providerLabel} error (".$response->status().'): '.str_replace($apiKey, '[REDACTED]', $err));
        }

        $text = (string) ($response->json('choices.0.message.content') ?? '');
        $decoded = $this->decodeJsonPayload($text);

        return [
            'data' => $decoded,
            'model' => $model,
            'usage' => [
                'prompt_tokens' => (int) ($response->json('usage.prompt_tokens') ?? 0),
                'completion_tokens' => (int) ($response->json('usage.completion_tokens') ?? 0),
            ],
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

    private function normalizeTier(string $tier): string
    {
        return match (strtolower(trim($tier))) {
            self::TIER_FREE => self::TIER_FREE,
            self::TIER_HIGH => self::TIER_HIGH,
            default => self::TIER_LOW,
        };
    }

    /**
     * @return list<array{tier: string, provider: string, model: string, api_key: string, base_url: string}>
     */
    private function buildAttemptTargets(string $requestedTier, bool $escalate): array
    {
        $order = match ($requestedTier) {
            self::TIER_FREE => $escalate ? [self::TIER_FREE, self::TIER_LOW] : [self::TIER_FREE],
            self::TIER_HIGH => $escalate ? [self::TIER_HIGH, self::TIER_LOW] : [self::TIER_HIGH],
            default => $escalate ? [self::TIER_LOW, self::TIER_HIGH] : [self::TIER_LOW],
        };

        $targets = [];
        $seen = [];

        foreach ($order as $tier) {
            $target = $this->resolveTierTarget($tier);
            if ($target === null) {
                continue;
            }
            $fp = $this->targetFingerprint($target);
            if (! isset($seen[$fp])) {
                $seen[$fp] = true;
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * @return array{tier: string, provider: string, model: string, api_key: string, base_url: string}|null
     */
    private function resolveExplicitTierTarget(string $tier): ?array
    {
        $cfg = config("services.ai.tiers.{$tier}", []);
        if (! is_array($cfg)) {
            return null;
        }

        $provider = strtolower(trim((string) ($cfg['provider'] ?? '')));
        if ($provider === '' || $provider === 'local') {
            return null;
        }

        $apiKey = trim((string) ($cfg['api_key'] ?? ''));
        if ($apiKey === '') {
            $apiKey = trim((string) config("services.ai.{$provider}.api_key", ''));
        }
        if ($apiKey === '') {
            return null;
        }

        $model = trim((string) ($cfg['model'] ?? ''));
        if ($model === '') {
            $model = $this->defaultModelForProvider($provider);
        }

        $baseUrl = rtrim(trim((string) ($cfg['base_url'] ?? '')), '/');
        if ($baseUrl === '') {
            $baseUrl = $this->defaultBaseUrlForProvider($provider);
        }

        return [
            'tier' => $tier,
            'provider' => $provider,
            'model' => $model,
            'api_key' => $apiKey,
            'base_url' => $baseUrl,
        ];
    }

    /**
     * @return array{tier: string, provider: string, model: string, api_key: string, base_url: string}|null
     */
    private function resolveTierTarget(string $tier): ?array
    {
        $explicit = $this->resolveExplicitTierTarget($tier);
        if ($explicit !== null) {
            return $explicit;
        }

        $provider = $this->configuredProvider();
        if ($provider === 'local') {
            return null;
        }

        $apiKey = trim((string) config("services.ai.{$provider}.api_key", ''));
        if ($apiKey === '') {
            return null;
        }

        return [
            'tier' => $tier,
            'provider' => $provider,
            'model' => $this->defaultModelForProvider($provider),
            'api_key' => $apiKey,
            'base_url' => $this->defaultBaseUrlForProvider($provider),
        ];
    }

    private function defaultModelForProvider(string $provider): string
    {
        return match ($provider) {
            'gemini' => trim((string) config('services.ai.gemini.model', 'gemini-2.5-flash')) ?: 'gemini-2.5-flash',
            'deepseek' => trim((string) config('services.ai.deepseek.model', 'deepseek-chat')) ?: 'deepseek-chat',
            'openai' => trim((string) config('services.ai.openai.model', 'gpt-4o-mini')) ?: 'gpt-4o-mini',
            'anthropic' => trim((string) config('services.ai.anthropic.model', 'claude-sonnet-4-6')) ?: 'claude-sonnet-4-6',
            'groq' => trim((string) config('services.ai.groq.model', 'llama-3.1-8b-instant')) ?: 'llama-3.1-8b-instant',
            'openrouter' => trim((string) config('services.ai.openrouter.model', 'meta-llama/llama-3.3-70b-instruct:free')) ?: 'meta-llama/llama-3.3-70b-instruct:free',
            default => trim((string) config("services.ai.{$provider}.model", '')) ?: 'gpt-4o-mini',
        };
    }

    private function defaultBaseUrlForProvider(string $provider): string
    {
        return match ($provider) {
            'gemini' => rtrim((string) config('services.ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/'),
            'deepseek' => rtrim((string) config('services.ai.deepseek.base_url', 'https://api.deepseek.com/v1'), '/'),
            'openai' => rtrim((string) config('services.ai.openai.base_url', 'https://api.openai.com/v1'), '/'),
            'anthropic' => rtrim((string) config('services.ai.anthropic.base_url', 'https://api.anthropic.com/v1'), '/'),
            'groq' => rtrim((string) config('services.ai.groq.base_url', 'https://api.groq.com/openai/v1'), '/'),
            'openrouter' => rtrim((string) config('services.ai.openrouter.base_url', 'https://openrouter.ai/api/v1'), '/'),
            default => rtrim((string) config("services.ai.{$provider}.base_url", ''), '/'),
        };
    }

    /**
     * @param  array{tier: string, provider: string, model: string, api_key: string, base_url: string}  $target
     */
    private function targetFingerprint(array $target): string
    {
        return "{$target['provider']}|{$target['model']}|{$target['base_url']}";
    }

    /**
     * @return list<string>
     */
    private function allConfiguredSecrets(): array
    {
        return array_values(array_filter([
            (string) config('services.ai.gemini.api_key', ''),
            (string) config('services.ai.deepseek.api_key', ''),
            (string) config('services.ai.openai.api_key', ''),
            (string) config('services.ai.anthropic.api_key', ''),
            (string) config('services.ai.groq.api_key', ''),
            (string) config('services.ai.openrouter.api_key', ''),
            (string) config('services.ai.tiers.free.api_key', ''),
            (string) config('services.ai.tiers.low.api_key', ''),
            (string) config('services.ai.tiers.high.api_key', ''),
        ], fn (string $k): bool => trim($k) !== ''));
    }

    private function providerHasKey(string $provider): bool
    {
        if ($provider === '' || $provider === 'local') {
            return false;
        }

        return trim((string) config("services.ai.{$provider}.api_key", '')) !== '';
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
